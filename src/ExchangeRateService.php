<?php
// src/ExchangeRateService.php
// 所有幣別先換成 USD，再用 USD/TWD 換成台幣（主幣別維持 TWD）。
//
// 為了讓每個頁面都很快：
//  - 匯率存在資料庫 exchange_rates 表（法幣 12 小時、加密貨幣 10 分鐘內不重抓）
//  - 過期才連外部網站：法幣 open.er-api.com 一次、加密貨幣 CoinGecko 一次（全部幣種一起查）
//  - 外部網站連不上時，最多只等 3 秒，並且 10 分鐘內不再重試，期間改用舊匯率或備用匯率
require_once __DIR__ . '/Database.php';

class ExchangeRateService {

    public const COIN_ID_MAP = [
        'BTC' => 'bitcoin', 'ETH' => 'ethereum', 'ADA' => 'cardano', 'USDT' => 'tether',
        'USDC' => 'usd-coin', 'XMR' => 'monero', 'SOL' => 'solana', 'BNB' => 'binancecoin',
    ];

    public const FIAT_CURRENCIES = ['TWD', 'USD', 'JPY', 'CNY', 'EUR', 'GBP', 'HKD', 'AUD', 'CAD', 'SGD', 'KRW'];

    // 靜態備用匯率（1 單位 = 多少 USD）
    private const RATES_TO_USD = [
        'TWD' => 1 / 32.0, 'JPY' => 1 / 150.0, 'KRW' => 1 / 1400.0,
        'EUR' => 1.08, 'GBP' => 1.25, 'CAD' => 0.74, 'AUD' => 0.65,
        'CNY' => 0.14, 'HKD' => 0.128, 'SGD' => 0.74,
        'BTC' => 100000.0, 'ETH' => 3000.0, 'ADA' => 0.5, 'USDT' => 1.0, 'USDC' => 1.0,
    ];

    private const FIAT_TTL = 43200;     // 12 小時
    private const CRYPTO_TTL = 600;     // 10 分鐘
    private const RETRY_AFTER = 600;    // 查詢失敗後 10 分鐘內不再重試

    private static ?array $db = null;   // code => ['rate' => float, 'age' => seconds]
    private static array $memo = [];
    private static bool $fiatChecked = false;
    private static bool $cryptoChecked = false;

    public function getRateToUSD(string $fromCurrency): float {
        $c = strtoupper(trim($fromCurrency));
        if ($c === 'USD') return 1.0;
        if (isset(self::$memo[$c])) return self::$memo[$c];

        $isCrypto = isset(self::COIN_ID_MAP[$c]);
        if ($isCrypto) $this->refreshCryptoIfNeeded(); else $this->refreshFiatIfNeeded();

        $rows = $this->load();
        if (isset($rows[$c]) && $rows[$c]['rate'] > 0) {
            $rate = $rows[$c]['rate'];
        } elseif (isset(self::RATES_TO_USD[$c])) {
            $rate = self::RATES_TO_USD[$c];
        } else {
            error_log("ExchangeRateService: Rate for {$c} not found. Counting as 0.");
            $rate = 0.0; // 未知幣別不計入，避免把 1 單位當 1 美元
        }
        return self::$memo[$c] = $rate;
    }

    public function getUsdTwdRate(): float {
        $twdToUsd = $this->getRateToUSD('TWD');
        return $twdToUsd > 0 ? 1.0 / $twdToUsd : 32.0;
    }

    public function isFiat(string $currency): bool {
        return in_array(strtoupper($currency), self::FIAT_CURRENCIES, true);
    }

    // ---- 資料庫快取 ----

    private function pdo(): ?PDO {
        try { return Database::getInstance()->getConnection(); } catch (Throwable $e) { return null; }
    }

    private function load(): array {
        if (self::$db !== null) return self::$db;
        self::$db = [];
        if ($pdo = $this->pdo()) {
            try {
                $q = $pdo->query("SELECT currency_code, rate_to_usd, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age FROM exchange_rates");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    self::$db[strtoupper($r['currency_code'])] = ['rate' => (float)$r['rate_to_usd'], 'age' => (int)$r['age']];
                }
            } catch (Throwable $e) {
                error_log('ExchangeRateService: cannot read exchange_rates: ' . $e->getMessage());
            }
        }
        return self::$db;
    }

    private function save(array $rates): void {
        if (!$rates || !($pdo = $this->pdo())) return;
        try {
            $st = $pdo->prepare("INSERT INTO exchange_rates (currency_code, rate_to_usd, updated_at) VALUES (?, ?, NOW())
                                 ON DUPLICATE KEY UPDATE rate_to_usd = VALUES(rate_to_usd), updated_at = NOW()");
            foreach ($rates as $code => $rate) $st->execute([$code, $rate]);
            foreach ($rates as $code => $rate) self::$db[$code] = ['rate' => (float)$rate, 'age' => 0];
        } catch (Throwable $e) {
            error_log('ExchangeRateService: cannot write exchange_rates: ' . $e->getMessage());
        }
    }

    /** 記下「剛剛試過了」，失敗時 10 分鐘內不再重試 */
    private function markTried(string $marker): void {
        $this->save([$marker => 1.0]);
    }

    private function isFresh(array $codes, int $ttl, string $marker): bool {
        $rows = $this->load();
        if (isset($rows[$marker]) && $rows[$marker]['age'] < self::RETRY_AFTER) return true; // 剛試過
        foreach ($codes as $c) {
            if (!isset($rows[$c]) || $rows[$c]['age'] >= $ttl) return false;
        }
        return true;
    }

    // ---- 法幣 ----

    private function refreshFiatIfNeeded(): void {
        if (self::$fiatChecked) return;
        self::$fiatChecked = true;
        if ($this->isFresh(array_diff(self::FIAT_CURRENCIES, ['USD']), self::FIAT_TTL, '_TRYFIAT')) return;

        $this->markTried('_TRYFIAT');
        $data = $this->httpGetJson('https://open.er-api.com/v6/latest/USD');
        if (($data['result'] ?? '') !== 'success' || !is_array($data['rates'] ?? null)) {
            error_log('ExchangeRateService: fiat rate API failed, using stored/static rates.');
            return;
        }
        $out = [];
        foreach (self::FIAT_CURRENCIES as $c) {
            if ($c !== 'USD' && !empty($data['rates'][$c]) && $data['rates'][$c] > 0) $out[$c] = 1.0 / (float)$data['rates'][$c];
        }
        $this->save($out);
        self::$memo = [];
    }

    // ---- 加密貨幣（一次查全部） ----

    private function refreshCryptoIfNeeded(): void {
        if (self::$cryptoChecked) return;
        self::$cryptoChecked = true;
        if ($this->isFresh(array_keys(self::COIN_ID_MAP), self::CRYPTO_TTL, '_TRYCRYPT')) return;

        $this->markTried('_TRYCRYPT');
        $url = 'https://api.coingecko.com/api/v3/simple/price?vs_currencies=usd&ids=' . implode(',', self::COIN_ID_MAP);
        $headers = [];
        if ($apiKey = getenv('COINGECKO_API_KEY')) $headers[] = 'x-cg-demo-api-key: ' . $apiKey;
        $data = $this->httpGetJson($url, $headers);
        $out = [];
        foreach (self::COIN_ID_MAP as $sym => $id) {
            if (isset($data[$id]['usd'])) $out[$sym] = (float)$data[$id]['usd'];
        }
        if (!$out) { error_log('ExchangeRateService: CoinGecko failed, using stored/static rates.'); return; }
        $this->save($out);
        self::$memo = [];
    }

    private function httpGetJson(string $url, array $headers = []): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : null;
    }
}
