<?php
// src/YieldService.php
// 持股的「過去一年配息」與「過去股價年增率」，給現金流頁推估用（Yahoo Finance 公開資料）。
//  - 一次抓最近 10 年月線＋配息事件：/v8/finance/chart/{代號}?range=10y&interval=1mo&events=div
//  - 配息：最近 365 天內每股配息加總（報價幣別、稅前）
//  - 年增率：用股價（已調整分割、不含配息）算年化成長率，避免和配息重複計算；資料不到 3 年就不算
//  - 結果存在 stock_yields 表（自動建立），7 天內不重抓；抓失敗 6 小時內不重試
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PriceService.php';

class YieldService {
    private const TTL = 604800;
    private const RETRY_AFTER = 21600;
    private const MIN_YEARS = 3;

    private ?PDO $pdo = null;

    /**
     * $items: [[symbol, currency], ...]
     * 回傳 "SYMBOL|CUR" => ['div_ttm' => 每股配息, 'div_n' => 次數, 'cagr' => ?float, 'years' => float, 'currency' => 報價幣別, 'resolved' => 代號, 'updated_at' => string]
     */
    public function get(array $items): array {
        $pdo = $this->db();
        if (!$pdo || !$items) return [];
        $want = [];
        foreach ($items as [$sym, $cur]) {
            $key = strtoupper(trim($sym)) . '|' . strtoupper($cur);
            if (trim($sym) !== '') $want[$key] = PriceService::candidates($sym, strtoupper($cur));
        }
        $rows = $this->load(array_merge(...array_values($want)));
        $out = []; $toFetch = [];
        foreach ($want as $key => $cands) {
            $hit = null; $tried = false;
            foreach ($cands as $c) {
                $r = $rows[$c] ?? null;
                if (!$r) continue;
                if ($r['ok']) { $hit = $r + ['resolved' => $c]; break; }
                if ($r['tried_age'] !== null && $r['tried_age'] < self::RETRY_AFTER) $tried = true;
            }
            if ($hit) $out[$key] = $hit;
            if ($hit && $hit['age'] !== null && $hit['age'] < self::TTL) continue;
            if (!$hit && $tried) continue;
            $toFetch[$key] = $hit ? [$hit['resolved']] : $cands;
        }
        if ($toFetch) {
            foreach ($this->fetch($toFetch) as $key => $r) $out[$key] = $r;
        }
        return $out;
    }

    private function fetch(array $toFetch): array {
        $base = getenv('PRICE_API_BASE') ?: 'https://query1.finance.yahoo.com';
        $done = [];
        for ($round = 0; $toFetch && $round < 3; $round++) {
            $batch = [];
            foreach ($toFetch as $key => $cands) if ($cands) $batch[$key] = array_shift($toFetch[$key]);
            if (!$batch) break;
            $mh = curl_multi_init(); $hs = [];
            foreach ($batch as $key => $sym) {
                $ch = curl_init($base . '/v8/finance/chart/' . rawurlencode($sym) . '?range=10y&interval=1mo&events=div');
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6,
                                        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; finance-page/1.0)']);
                curl_multi_add_handle($mh, $ch); $hs[$key] = $ch;
            }
            do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 0.5); } while ($running && $st === CURLM_OK);
            foreach ($hs as $key => $ch) {
                $r = self::parse(json_decode((string)curl_multi_getcontent($ch), true));
                curl_multi_remove_handle($mh, $ch); curl_close($ch);
                $sym = $batch[$key];
                if ($r) {
                    $this->store($sym, $r);
                    $done[$key] = $r + ['resolved' => $sym, 'updated_at' => date('Y-m-d H:i:s'), 'age' => 0];
                    unset($toFetch[$key]);
                } else {
                    $this->markTried($sym);
                    if (!$toFetch[$key]) unset($toFetch[$key]);
                }
            }
            curl_multi_close($mh);
        }
        return $done;
    }

    /** Yahoo 回應 → 配息與年增率；格式不對回傳 null */
    public static function parse($data, ?int $now = null): ?array {
        $res = $data['chart']['result'][0] ?? null;
        $cur = strtoupper((string)($res['meta']['currency'] ?? ''));
        if (!$res || $cur === '') return null;
        $scale = ($res['meta']['currency'] ?? '') === 'GBp' ? 0.01 : 1;
        if ($scale !== 1) $cur = 'GBP';
        $now = $now ?? time();

        $divTtm = 0.0; $divN = 0;
        foreach ((array)($res['events']['dividends'] ?? []) as $d) {
            $t = (int)($d['date'] ?? 0);
            if ($t >= $now - 365 * 86400 && $t <= $now) { $divTtm += (float)($d['amount'] ?? 0) * $scale; $divN++; }
        }

        $ts = (array)($res['timestamp'] ?? []);
        $close = (array)($res['indicators']['quote'][0]['close'] ?? []);
        $pts = [];
        foreach ($ts as $i => $t) if (isset($close[$i]) && $close[$i] > 0) $pts[] = [(int)$t, (float)$close[$i]];
        $cagr = null; $years = 0.0;
        if (count($pts) >= 2) {
            [$t0, $p0] = $pts[0]; [$t1, $p1] = $pts[count($pts) - 1];
            $years = ($t1 - $t0) / (365.25 * 86400);
            if ($years >= self::MIN_YEARS) $cagr = ($p1 / $p0) ** (1 / $years) - 1;
        }
        return ['div_ttm' => $divTtm, 'div_n' => $divN, 'cagr' => $cagr, 'years' => round($years, 1), 'currency' => $cur];
    }

    // ---- 資料庫 ----

    private function load(array $symbols): array {
        $symbols = array_values(array_unique($symbols));
        if (!$symbols) return [];
        try {
            $in = implode(',', array_fill(0, count($symbols), '?'));
            $st = $this->pdo->prepare("SELECT symbol, div_ttm, div_n, cagr, years, currency, updated_at,
                    TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age, TIMESTAMPDIFF(SECOND, tried_at, NOW()) AS tried_age
                    FROM stock_yields WHERE symbol IN ($in)");
            $st->execute($symbols);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[$r['symbol']] = [
                    'ok' => $r['updated_at'] !== null && $r['currency'] !== '',
                    'div_ttm' => (float)$r['div_ttm'], 'div_n' => (int)$r['div_n'],
                    'cagr' => $r['cagr'] === null ? null : (float)$r['cagr'], 'years' => (float)$r['years'],
                    'currency' => $r['currency'], 'updated_at' => $r['updated_at'],
                    'age' => $r['age'] === null ? null : (int)$r['age'],
                    'tried_age' => $r['tried_age'] === null ? null : (int)$r['tried_age'],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('YieldService: ' . $e->getMessage());
            return [];
        }
    }

    private function store(string $sym, array $r): void {
        try {
            $this->pdo->prepare("INSERT INTO stock_yields (symbol, div_ttm, div_n, cagr, years, currency, updated_at, tried_at)
                                 VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                                 ON DUPLICATE KEY UPDATE div_ttm = VALUES(div_ttm), div_n = VALUES(div_n), cagr = VALUES(cagr),
                                   years = VALUES(years), currency = VALUES(currency), updated_at = NOW(), tried_at = NOW()")
                ->execute([$sym, $r['div_ttm'], $r['div_n'], $r['cagr'], $r['years'], $r['currency']]);
        } catch (Throwable $e) { error_log('YieldService: ' . $e->getMessage()); }
    }

    private function markTried(string $sym): void {
        try {
            $this->pdo->prepare("INSERT INTO stock_yields (symbol, currency, tried_at) VALUES (?, '', NOW())
                                 ON DUPLICATE KEY UPDATE tried_at = NOW()")->execute([$sym]);
        } catch (Throwable $e) { error_log('YieldService: ' . $e->getMessage()); }
    }

    private function db(): ?PDO {
        if ($this->pdo) return $this->pdo;
        try {
            $pdo = Database::getInstance()->getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS stock_yields (
                symbol VARCHAR(32) NOT NULL PRIMARY KEY,
                div_ttm DECIMAL(20,6) NOT NULL DEFAULT 0,
                div_n INT NOT NULL DEFAULT 0,
                cagr DECIMAL(10,6) NULL,
                years DECIMAL(5,1) NOT NULL DEFAULT 0,
                currency VARCHAR(10) NOT NULL DEFAULT '',
                updated_at DATETIME NULL,
                tried_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            return $this->pdo = $pdo;
        } catch (Throwable $e) {
            error_log('YieldService: ' . $e->getMessage());
            return null;
        }
    }
}
