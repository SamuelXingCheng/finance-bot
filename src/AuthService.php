<?php
// src/AuthService.php
// 個人使用的單一帳號登入：密碼雜湊放在 .env，登入狀態存在 PHP session。
require_once __DIR__ . '/../config.php';

class AuthService {

    public static function startSession(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $lifetime = (int)SESSION_DAYS * 86400;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        session_name('finance_sid');
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public function checkPassword(string $password): bool {
        return password_verify($password, APP_PASSWORD_HASH);
    }

    public function login(): void {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)OWNER_USER_ID;
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }

    public function logout(): void {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public function userId(): ?int {
        $uid = $_SESSION['uid'] ?? null;
        return ($uid !== null && (int)$uid === (int)OWNER_USER_ID) ? (int)$uid : null;
    }
}
