<?php
// src/AuthService.php
// 個人使用的單一帳號登入：密碼雜湊放在 .env，登入後發一個 HMAC 簽章的 token。
require_once __DIR__ . '/../config.php';

class AuthService {

    public function checkPassword(string $password): bool {
        return password_verify($password, APP_PASSWORD_HASH);
    }

    public function issueToken(): string {
        $payload = json_encode([
            'uid' => (int)OWNER_USER_ID,
            'exp' => time() + (int)SESSION_DAYS * 86400,
        ]);
        $body = $this->b64($payload);
        return $body . '.' . $this->sign($body);
    }

    /**
     * 驗證 token，成功回傳 user id，失敗回傳 null
     */
    public function verifyToken(string $token): ?int {
        $parts = explode('.', $token);
        if (count($parts) !== 2) return null;
        [$body, $sig] = $parts;

        if (!hash_equals($this->sign($body), $sig)) return null;

        $data = json_decode($this->unb64($body), true);
        if (!is_array($data) || ($data['exp'] ?? 0) < time()) return null;
        if ((int)($data['uid'] ?? 0) !== (int)OWNER_USER_ID) return null;

        return (int)$data['uid'];
    }

    private function sign(string $body): string {
        return $this->b64(hash_hmac('sha256', $body, APP_SECRET, true));
    }

    private function b64(string $raw): string {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function unb64(string $s): string {
        return (string)base64_decode(strtr($s, '-_', '+/'));
    }
}
