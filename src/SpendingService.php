<?php
// src/SpendingService.php
// 從 Google 試算表（Apps Script 網頁應用程式，見 scripts/sheets_export.gs）讀消費明細。
//
// 為了讓頁面快：
//  - 資料存在資料庫 sheet_cache 表，1 小時內不重抓（表不存在會自動建立）
//  - 過期時先顯示舊資料，主機支援的話在頁面送出後才更新；沒有舊資料才當場抓
//  - 抓失敗時保留舊資料，10 分鐘內不再重試
require_once __DIR__ . '/Database.php';

class SpendingService {
    private const KEY = 'transactions';
    private const TTL = 3600;
    private const RETRY_AFTER = 600;

    private ?PDO $pdo = null;

    public function isConfigured(): bool {
        return defined('SHEETS_URL') && SHEETS_URL !== '' && defined('SHEETS_TOKEN') && SHEETS_TOKEN !== '';
    }

    /**
     * @return array{rows: array, items: array, fixed: array, rates: array, fetched_at: ?string, age: ?int, error: ?string}
     */
    public function get(bool $force = false): array {
        $cache = $this->readCache();
        $error = null;

        $stale = !$cache || $cache['age'] === null || $cache['age'] >= self::TTL;
        $recentlyTried = $cache && $cache['tried_age'] !== null && $cache['tried_age'] < self::RETRY_AFTER;

        if ($force || ($stale && !$recentlyTried)) {
            if (!$force && $cache && $cache['body'] !== '' && function_exists('fastcgi_finish_request')) {
                // 先用舊資料回應，頁面送出後再更新
                register_shutdown_function(function () { fastcgi_finish_request(); $this->refresh(); });
            } else {
                $error = $this->refresh();
                $cache = $this->readCache();
            }
        }

        $data = $cache ? json_decode($cache['body'], true) : null;
        return [
            'rows' => is_array($data['rows'] ?? null) ? $data['rows'] : [],
            'items' => is_array($data['items'] ?? null) ? $data['items'] : [],
            'fixed' => is_array($data['fixed'] ?? null) ? $data['fixed'] : [],
            'rates' => is_array($data['rates'] ?? null) ? $data['rates'] : [],
            'fetched_at' => $cache['fetched_at'] ?? null,
            'age' => $cache['age'] ?? null,
            'error' => $error,
        ];
    }

    /** 抓一次並寫入快取；成功回傳 null，失敗回傳錯誤訊息 */
    public function refresh(): ?string {
        try { return $this->doRefresh(); }
        catch (Throwable $e) { error_log('SpendingService: ' . $e->getMessage()); return '更新失敗，請稍後再試。'; }
    }

    private function doRefresh(): ?string {
        $pdo = $this->db();
        if (!$pdo) return '無法連線資料庫';
        $pdo->prepare("INSERT INTO sheet_cache (name, body, tried_at) VALUES (?, '', NOW())
                       ON DUPLICATE KEY UPDATE tried_at = NOW()")->execute([self::KEY]);

        $url = SHEETS_URL . (strpos(SHEETS_URL, '?') === false ? '?' : '&') . 'token=' . rawurlencode(SHEETS_TOKEN);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,   // Apps Script 會轉址到 googleusercontent.com
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($data)) {
            error_log("SpendingService: bad response (HTTP {$status})");
            return '讀不到記帳表（HTTP ' . $status . '），請確認 SHEETS_URL 和部署設定。';
        }
        if (empty($data['ok'])) {
            $e = (string)($data['error'] ?? 'unknown');
            error_log('SpendingService: sheet error: ' . $e);
            return $e === 'unauthorized' ? '記帳表拒絕存取：SHEETS_TOKEN 和 Apps Script 的 FINBOT_TOKEN 不一致。' : '記帳表回傳錯誤：' . $e;
        }

        $rows = [];
        foreach ((array)($data['rows'] ?? []) as $r) {
            if (!is_array($r) || count($r) < 9 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$r[1])) continue;
            $rows[] = [(string)$r[0], (string)$r[1], (string)$r[2], (string)$r[3], (string)$r[4],
                       (string)$r[5], (string)$r[6], (string)$r[7], (int)$r[8], trim((string)($r[9] ?? ''))];
        }
        // 品項明細（選用）：[交易ID, 品項名稱, 子分類, 實付金額, 折扣, 牌價, 外稅分攤]
        $items = [];
        foreach ((array)($data['items'] ?? []) as $it) {
            if (!is_array($it) || count($it) < 4 || (string)$it[0] === '' || (string)$it[1] === '') continue;
            $items[] = [(string)$it[0], (string)$it[1], (string)$it[2], (int)$it[3], (string)($it[4] ?? ''), (int)($it[5] ?? 0), (int)($it[6] ?? 0), (string)($it[7] ?? '')];
        }
        // 固定收支（選用）：[項目, 收支, 分類, 子分類, 頻率, 金額, 幣別, 供應商／方案, 契約代碼, 開始月, 結束月, 確定度]
        $fixed = [];
        foreach ((array)($data['fixed'] ?? []) as $f) {
            if (!is_array($f) || count($f) < 7) continue;
            $fixed[] = [(string)$f[0], (string)$f[1], (string)$f[2], (string)$f[3], (string)$f[4], (float)$f[5], (string)$f[6],
                        (string)($f[7] ?? ''), (string)($f[8] ?? ''),
                        preg_match('/^\d{4}-\d{2}$/', (string)($f[9] ?? '')) ? (string)$f[9] : '',
                        preg_match('/^\d{4}-\d{2}$/', (string)($f[10] ?? '')) ? (string)$f[10] : '',
                        trim((string)($f[11] ?? ''))];
        }
        // 匯率（選用）：[月份, 幣別, 1 JPY 兌該幣]
        $rates = [];
        foreach ((array)($data['rates'] ?? []) as $x) {
            if (!is_array($x) || count($x) < 3 || !preg_match('/^\d{4}-\d{2}$/', (string)$x[0]) || (float)$x[2] <= 0) continue;
            $rates[] = [(string)$x[0], (string)$x[1], (float)$x[2]];
        }
        $pdo->prepare("UPDATE sheet_cache SET body = ?, fetched_at = NOW() WHERE name = ?")
            ->execute([json_encode(['rows' => $rows, 'items' => $items, 'fixed' => $fixed, 'rates' => $rates], JSON_UNESCAPED_UNICODE), self::KEY]);
        return null;
    }

    private function readCache(): ?array {
        $pdo = $this->db();
        if (!$pdo) return null;
        try {
        $st = $pdo->prepare("SELECT body, fetched_at,
                                    TIMESTAMPDIFF(SECOND, fetched_at, NOW()) AS age,
                                    TIMESTAMPDIFF(SECOND, tried_at, NOW()) AS tried_age
                             FROM sheet_cache WHERE name = ?");
        $st->execute([self::KEY]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return [
            'body' => (string)$r['body'],
            'fetched_at' => $r['fetched_at'],
            'age' => $r['age'] === null ? null : (int)$r['age'],
            'tried_age' => $r['tried_age'] === null ? null : (int)$r['tried_age'],
        ];
        } catch (Throwable $e) {
            error_log('SpendingService: ' . $e->getMessage());
            return null;
        }
    }

    private function db(): ?PDO {
        if ($this->pdo) return $this->pdo;
        try {
            $pdo = Database::getInstance()->getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS sheet_cache (
                name VARCHAR(32) NOT NULL PRIMARY KEY,
                body MEDIUMTEXT NOT NULL,
                fetched_at DATETIME NULL,
                tried_at DATETIME NULL
            ) DEFAULT CHARSET=utf8mb4");
            return $this->pdo = $pdo;
        } catch (Throwable $e) {
            error_log('SpendingService: ' . $e->getMessage());
            return null;
        }
    }
}
