<?php
// src/ExchangeRateService.php
// 所有幣別先換成 USD，再用 USD/TWD 換成台幣（主幣別維持 TWD）。
// 法幣匯率：open.er-api.com（免金鑰），快取 12 小時；失敗時用下方靜態匯率。
// 加密貨幣：CoinGecko，快取 10 分鐘。

class ExchangeRateService {

    public const COIN_ID_MAP = [
        'BTC' => 'bitcoin', 'ETH' => 'ethereum', 'ADA' => 'cardano', 'USDT' => 'tether',
        'USDC' => 'usd-coin', 'XMR' => 'monero', 'SOL' => 'solana', 'BNB' => 'binancecoin',
    ];

    public const FIAT_CURRENCIES = ['TWD', 'USD', 'JPY', 'CNY', 'EUR', 'GBP', 'HKD', 'AUD', 'CAD', 'SGD', 'KRW'];

    // 靜態 fallback（1 單位 = 多少 USD）
    private const RATES_TO_USD = [
        'TWD' => 1 / 32.0, 'JPY' => 1 / 150.0, 'KRW' => 1 / 1400.0,
        'EUR' => 1.08, 'GBP' => 1.25, 'CAD' => 0.74, 'AUD' => 0.65,
        'CNY' => 0.14, 'HKD' => 0.128, 'SGD' => 0.74,
        'BTC' => 100000.0, 'ETH' => 3000.0, 'ADA' => 0.5, 'USDT' => 1.0, 'USDC' => 1.0,
    ];

    private const FIAT_CACHE_TTL = 43200;   // 12 小時
    private const CRYPTO_CACHE_TTL = 600;   // 10 分鐘

    private static ?array $fiatUsdTable = null; // 1 USD = X 幣
    private static array $memo = [];

    public function getRateToUSD(string $fromCurrency): float {
        $currency = strtoupper(trim($fromCurrency));
        if ($currency === 'USD') return 1.0;
        if (isset(self::$memo[$currency])) return self::$memo[$currency];

        $rate = null;
        if (isset(self::COIN_ID_MAP[$currency])) {
            $rate = $this->fetchCryptoUsd($currency);
        } else {
            $table = $this->getFiatTable();
            if (isset($table[$currency]) && $table[$currency] > 0) {
                $rate = 1.0 / (float)$table[$currency];
            }
        }

        if ($rate === null) {
            if (isset(self::RATES_TO_USD[$currency])) {
                $rate = self::RATES_TO_USD[$currency];
            } else {
                error_log("ExchangeRateService: Rate for {$currency} not found. Counting as 0.");
                $rate = 0.0; // 未知幣別不計入，避免把 1 單位當 1 美元
            }
        }

        return self::$memo[$currency] = $rate;
    }

    public function getUsdTwdRate(): float {
        $twdToUsd = $this->getRateToUSD('TWD');
        return $twdToUsd > 0 ? 1.0 / $twdToUsd : 32.0;
    }

    public function isFiat(string $currency): bool {
        return in_array(strtoupper($currency), self::FIAT_CURRENCIES, true);
    }

    // ---- 內部 ----

    private function getFiatTable(): array {
        if (self::$fiatUsdTable !== null) return self::$fiatUsdTable;

        $cached = $this->readCache('fiat_usd', self::FIAT_CACHE_TTL);
        if ($cached !== null) return self::$fiatUsdTable = $cached;

        $data = $this->httpGetJson('https://open.er-api.com/v6/latest/USD');
        if (($data['result'] ?? '') === 'success' && is_array($data['rates'] ?? null)) {
            $this->writeCache('fiat_usd', $data['rates']);
            return self::$fiatUsdTable = $data['rates'];
        }

        error_log('ExchangeRateService: fiat rate API failed, using static fallback.');
        return self::$fiatUsdTable = [];
    }

    private function fetchCryptoUsd(string $symbol): ?float {
        $key = 'crypto_' . $symbol;
        $cached = $this->readCache($key, self::CRYPTO_CACHE_TTL);
        if ($cached !== null) return (float)$cached['usd'];

        $coinId = self::COIN_ID_MAP[$symbol];
        $url = "https://api.coingecko.com/api/v3/simple/price?ids={$coinId}&vs_currencies=usd";
        $headers = [];
        $apiKey = getenv('COINGECKO_API_KEY');
        if ($apiKey) $headers[] = 'x-cg-demo-api-key: ' . $apiKey;

        $data = $this->httpGetJson($url, $headers);
        if (isset($data[$coinId]['usd'])) {
            $usd = (float)$data[$coinId]['usd'];
            $this->writeCache($key, ['usd' => $usd]);
            return $usd;
        }
        error_log("ExchangeRateService: CoinGecko failed for {$symbol}, using static fallback.");
        return null;
    }

    private function httpGetJson(string $url, array $headers = []): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : null;
    }

    private function cachePath(string $key): string {
        return sys_get_temp_dir() . '/finance_rate_' . preg_replace('/[^a-z0-9_]/i', '', $key) . '.json';
    }

    private function readCache(string $key, int $ttl): ?array {
        $path = $this->cachePath($key);
        if (!is_file($path) || (time() - filemtime($path)) > $ttl) return null;
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private function writeCache(string $key, array $data): void {
        @file_put_contents($this->cachePath($key), json_encode($data), LOCK_EX);
    }
}
