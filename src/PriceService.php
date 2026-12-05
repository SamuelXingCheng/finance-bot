<?php
// src/PriceService.php
// 股票／ETF 股價（Yahoo Finance 公開報價）。
//  - 代號：台股填 2330、0050（自動試 .TW 再試 .TWO）；日股填 7203（自動加 .T）；美股填 AAPL、VOO
//  - 股價存在 stock_prices 表（自動建立），4 小時內不重抓；抓失敗 30 分鐘內不重試，期間沿用上次價格
//  - 多檔一起抓（平行連線），每檔最多等 4 秒
require_once __DIR__ . '/Database.php';

class PriceService {
    private const TTL = 14400;
    private const RETRY_AFTER = 1800;

    private static array $memo = [];
    private ?PDO $pdo = null;

    /** 把使用者輸入的代號換成要查的代號清單（依序嘗試） */
    public static function candidates(string $symbol, string $currency): array {
        $s = strtoupper(trim($symbol));
        if ($s === '') return [];
        if (strpos($s, '.') !== false || !preg_match('/^\d/', $s)) return [$s];
        if ($currency === 'TWD') return [$s . '.TW', $s . '.TWO'];
        if ($currency === 'JPY') return [$s . '.T'];
        if ($currency === 'HKD') return [str_pad($s, 4, '0', STR_PAD_LEFT) . '.HK'];
        return [$s];
    }

    /**
     * 取得多檔股價。$items: [[symbol, currency], ...]；$force=true 時不管快取，一律重抓（排程用）
     * 回傳 "SYMBOL|CUR" => ['price' => float, 'currency' => string, 'updated_at' => string, 'resolved' => string]
     */
    public function getPrices(array $items, bool $force = false): array {
        $pdo = $this->db();
        $want = [];
        foreach ($items as [$sym, $cur]) {
            $key = strtoupper(trim($sym)) . '|' . strtoupper($cur);
            if ($sym === '' || (!$force && isset(self::$memo[$key]))) continue;
            $want[$key] = self::candidates($sym, strtoupper($cur));
        }
        if ($want && $pdo) {
            $rows = $this->load(array_merge(...array_values($want)));
            $toFetch = [];
            foreach ($want as $key => $cands) {
                $fresh = null; $stale = null; $recentlyTried = false;
                foreach ($cands as $c) {
                    $r = $rows[$c] ?? null;
                    if (!$r) continue;
                    if ($r['price'] > 0) {
                        $stale = $stale ?? $r + ['resolved' => $c];
                        if ($r['age'] !== null && $r['age'] < self::TTL) { $fresh = $r + ['resolved' => $c]; break; }
                    }
                    // 最近一次嘗試是失敗的（嘗試時間比成功時間新），30 分鐘內不再試
                    if ($r['tried_age'] !== null && $r['tried_age'] < self::RETRY_AFTER && ($r['age'] === null || $r['tried_age'] < $r['age'])) $recentlyTried = true;
                }
                if ($fresh && !$force) { self::$memo[$key] = $fresh; continue; }
                if ($stale) self::$memo[$key] = $stale;
                if (!$recentlyTried || $force) $toFetch[$key] = $stale ? [$stale['resolved']] : $cands;
            }
            if ($toFetch) $this->fetchAndStore($toFetch);
        }
        $out = [];
        foreach ($items as [$sym, $cur]) {
            $key = strtoupper(trim($sym)) . '|' . strtoupper($cur);
            if (isset(self::$memo[$key])) $out[$key] = self::$memo[$key];
        }
        return $out;
    }

    public function getPrice(string $symbol, string $currency): ?array {
        $key = strtoupper(trim($symbol)) . '|' . strtoupper($currency);
        return $this->getPrices([[$symbol, $currency]])[$key] ?? null;
    }

    /** 每個 key 依序試候選代號，第一個成功的寫入資料庫 */
    private function fetchAndStore(array $toFetch): void {
        $pending = $toFetch;
        $now = date('Y-m-d H:i:s');
        for ($round = 0; $pending && $round < 3; $round++) {
            $batch = [];
            foreach ($pending as $key => $cands) if ($cands) $batch[$key] = array_shift($pending[$key]);
            if (!$batch) break;
            $results = $this->httpMulti($batch);
            foreach ($batch as $key => $sym) {
                $r = $results[$key] ?? null;
                if ($r) {
                    $this->store($sym, $r['price'], $r['currency']);
                    self::$memo[$key] = ['price' => $r['price'], 'currency' => $r['currency'], 'updated_at' => $now, 'age' => 0, 'tried_age' => 0, 'resolved' => $sym];
                    unset($pending[$key]);
                } else {
                    $this->markTried($sym);
                    if (!$pending[$key]) { unset($pending[$key]); error_log("PriceService: no price for {$key}"); }
                }
            }
        }
    }

    private function httpMulti(array $batch): array {
        $base = getenv('PRICE_API_BASE') ?: 'https://query1.finance.yahoo.com';
        $mh = curl_multi_init();
        $handles = [];
        foreach ($batch as $key => $sym) {
            $ch = curl_init($base . '/v8/finance/chart/' . rawurlencode($sym) . '?range=1d&interval=1d');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; finance-page/1.0)',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.5);
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $key => $ch) {
            $data = json_decode((string)curl_multi_getcontent($ch), true);
            $meta = $data['chart']['result'][0]['meta'] ?? null;
            $price = (float)($meta['regularMarketPrice'] ?? 0);
            $cur = strtoupper((string)($meta['currency'] ?? ''));
            if ($price > 0 && $cur !== '') {
                if (($meta['currency'] ?? '') === 'GBp') { $price /= 100; $cur = 'GBP'; } // 倫敦報價單位是便士
                $out[$key] = ['price' => $price, 'currency' => $cur];
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    // ---- 資料庫 ----

    private function load(array $symbols): array {
        $symbols = array_values(array_unique($symbols));
        if (!$symbols) return [];
        try {
            $in = implode(',', array_fill(0, count($symbols), '?'));
            $st = $this->pdo->prepare("SELECT symbol, price, currency, updated_at,
                    TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age, TIMESTAMPDIFF(SECOND, tried_at, NOW()) AS tried_age
                    FROM stock_prices WHERE symbol IN ($in)");
            $st->execute($symbols);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[$r['symbol']] = [
                    'price' => (float)$r['price'], 'currency' => $r['currency'], 'updated_at' => $r['updated_at'],
                    'age' => $r['age'] === null ? null : (int)$r['age'],
                    'tried_age' => $r['tried_age'] === null ? null : (int)$r['tried_age'],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('PriceService: ' . $e->getMessage());
            return [];
        }
    }

    private function store(string $sym, float $price, string $cur): void {
        try {
            $this->pdo->prepare("INSERT INTO stock_prices (symbol, price, currency, updated_at, tried_at) VALUES (?, ?, ?, NOW(), NOW())
                                 ON DUPLICATE KEY UPDATE price = VALUES(price), currency = VALUES(currency), updated_at = NOW(), tried_at = NOW()")
                ->execute([$sym, $price, $cur]);
        } catch (Throwable $e) { error_log('PriceService: ' . $e->getMessage()); }
    }

    private function markTried(string $sym): void {
        try {
            $this->pdo->prepare("INSERT INTO stock_prices (symbol, price, currency, tried_at) VALUES (?, 0, '', NOW())
                                 ON DUPLICATE KEY UPDATE tried_at = NOW()")->execute([$sym]);
        } catch (Throwable $e) { error_log('PriceService: ' . $e->getMessage()); }
    }

    private function db(): ?PDO {
        if ($this->pdo) return $this->pdo;
        try {
            $pdo = Database::getInstance()->getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS stock_prices (
                symbol VARCHAR(32) NOT NULL PRIMARY KEY,
                price DECIMAL(20,6) NOT NULL DEFAULT 0,
                currency VARCHAR(10) NOT NULL DEFAULT '',
                updated_at DATETIME NULL,
                tried_at DATETIME NULL
            ) DEFAULT CHARSET=utf8mb4");
            return $this->pdo = $pdo;
        } catch (Throwable $e) {
            error_log('PriceService: ' . $e->getMessage());
            return null;
        }
    }
}
