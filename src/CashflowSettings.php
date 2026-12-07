<?php
// src/CashflowSettings.php
// 現金流頁「一次性大額支出」的分類規則，存在資料庫（cashflow_settings 表，自動建立），換裝置也一樣。
// 沒有存過設定時用預設值；存過之後清單以存的為準。
//
//   big_tx        單筆超過這個金額（日圓）就列在「待確認」讓你決定；不會自動算一次性；0＝不列出
//   proj_months   有填專案、而且專案橫跨的月份數少於這個數字，算一次性；0＝不用這條規則
//   cats          整個分類一律算一次性
//   subs          指定的「分類／子分類」一律算一次性
//   exempt        指定的「分類／子分類」不套用「單筆大額」規則（房租、水電、稅這種固定的大筆）
//   proj          個別專案強制指定：專案名稱 => one（一次性）｜daily（日常）；沒列的照 proj_months 判斷
require_once __DIR__ . '/Database.php';

class CashflowSettings {
    public const DEFAULT_BIG = 50000;
    public const DEFAULT_PROJ_MONTHS = 3;

    /** 預設值；$pairs 是記帳表裡出現過的「分類／子分類」 */
    public static function defaults(array $pairs): array {
        $subs = []; $exempt = [];
        foreach ($pairs as $p) {
            [$cat, $sub] = array_pad(explode('／', $p, 2), 2, '');
            if ($sub === '旅行') $subs[] = $p;
            if ($sub === '房租' || $sub === '水電瓦斯' || $cat === '稅金與規費') $exempt[] = $p;
        }
        return [
            'big_tx' => self::DEFAULT_BIG, 'proj_months' => self::DEFAULT_PROJ_MONTHS,
            'cats' => ['返台相關'], 'subs' => $subs, 'exempt' => $exempt, 'proj' => [],
        ];
    }

    /** 把表單送來的資料整理成設定；不合格的值丟掉 */
    public static function sanitize(array $post): array {
        $list = function ($v): array {
            $out = [];
            foreach ((array)$v as $x) {
                $x = trim((string)$x);
                if ($x !== '' && mb_strlen($x) <= 80) $out[$x] = true;
                if (count($out) >= 300) break;
            }
            return array_keys($out);
        };
        $proj = [];
        foreach ((array)($post['proj'] ?? []) as $name => $mode) {
            $name = trim((string)$name);
            if ($name !== '' && mb_strlen($name) <= 80 && in_array($mode, ['one', 'daily'], true)) $proj[$name] = $mode;
        }
        return [
            'big_tx' => max(0, min(100000000, (int)($post['big_tx'] ?? self::DEFAULT_BIG))),
            'proj_months' => max(0, min(36, (int)($post['proj_months'] ?? self::DEFAULT_PROJ_MONTHS))),
            'cats' => $list($post['cats'] ?? []), 'subs' => $list($post['subs'] ?? []),
            'exempt' => $list($post['exempt'] ?? []), 'proj' => $proj,
        ];
    }

    /** 存過的設定；沒存過回傳 null */
    public static function load(int $userId): ?array {
        try {
            $pdo = self::pdo();
            $st = $pdo->prepare("SELECT body FROM cashflow_settings WHERE user_id = ?");
            $st->execute([$userId]);
            $body = $st->fetchColumn();
            $d = $body ? json_decode($body, true) : null;
            if (!is_array($d)) return null;
            return self::sanitize($d);
        } catch (Throwable $e) {
            error_log('CashflowSettings: ' . $e->getMessage());
            return null;
        }
    }

    public static function save(int $userId, array $settings): bool {
        try {
            return self::pdo()->prepare("INSERT INTO cashflow_settings (user_id, body) VALUES (?, ?)
                                         ON DUPLICATE KEY UPDATE body = VALUES(body)")
                ->execute([$userId, json_encode($settings, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) {
            error_log('CashflowSettings: ' . $e->getMessage());
            return false;
        }
    }

    public static function reset(int $userId): bool {
        try {
            return self::pdo()->prepare("DELETE FROM cashflow_settings WHERE user_id = ?")->execute([$userId]);
        } catch (Throwable $e) {
            error_log('CashflowSettings: ' . $e->getMessage());
            return false;
        }
    }

    /** 逐筆標記：交易 ID => one（一次性）｜daily（日常）。標記優先於所有規則 */
    public static function marks(int $userId): array {
        try {
            $st = self::pdo()->prepare("SELECT tx_id, mode FROM cashflow_marks WHERE user_id = ?");
            $st->execute([$userId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['tx_id']] = $r['mode'];
            return $out;
        } catch (Throwable $e) {
            error_log('CashflowSettings: ' . $e->getMessage());
            return [];
        }
    }

    /** $mode 為 null 代表取消標記 */
    public static function mark(int $userId, string $txId, ?string $mode): bool {
        $txId = trim($txId);
        if ($txId === '' || strlen($txId) > 40 || ($mode !== null && !in_array($mode, ['one', 'daily'], true))) return false;
        try {
            $pdo = self::pdo();
            if ($mode === null) return $pdo->prepare("DELETE FROM cashflow_marks WHERE user_id = ? AND tx_id = ?")->execute([$userId, $txId]);
            return $pdo->prepare("INSERT INTO cashflow_marks (user_id, tx_id, mode) VALUES (?, ?, ?)
                                  ON DUPLICATE KEY UPDATE mode = VALUES(mode)")->execute([$userId, $txId, $mode]);
        } catch (Throwable $e) {
            error_log('CashflowSettings: ' . $e->getMessage());
            return false;
        }
    }

    private static function pdo(): PDO {
        static $pdo = null;
        if ($pdo) return $pdo;
        $pdo = Database::getInstance()->getConnection();
        $pdo->exec("CREATE TABLE IF NOT EXISTS cashflow_settings (
            user_id INT NOT NULL PRIMARY KEY,
            body TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS cashflow_marks (
            user_id INT NOT NULL,
            tx_id VARCHAR(40) NOT NULL,
            mode VARCHAR(8) NOT NULL,
            PRIMARY KEY (user_id, tx_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $pdo;
    }
}
