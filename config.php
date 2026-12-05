<?php
/**
 * config.php
 * 從 .env 載入設定，定義為全域常數。範例見 .env.example。
 */

function loadEnv($path = __DIR__ . '/.env') {
    if (!file_exists($path)) {
        error_log("FATAL: The .env file not found at: {$path}");
        http_response_code(500);
        die("Configuration failed. .env file missing.");
    }

    foreach (file($path) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) {
            continue;
        }

        list($name, $value) = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value, " \n\r\t\v\x00\"'");

        if (!defined($name)) {
            define($name, $value);
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
    }
}

loadEnv();

// 必要設定
$required = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'APP_PASSWORD_HASH', 'APP_SECRET', 'OWNER_USER_ID'];
$missing = array_filter($required, fn($k) => !defined($k) || constant($k) === '');
if ($missing) {
    error_log('FATAL: Missing required .env keys: ' . implode(', ', $missing));
    http_response_code(500);
    die('Configuration error. Missing required environment variables.');
}

// 選用設定的預設值
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');
if (!defined('GEMINI_MODEL')) define('GEMINI_MODEL', 'gemini-2.5-flash');
if (!defined('APP_ORIGIN')) define('APP_ORIGIN', '');           // 前端網址，用於 CORS；同網域部署可留空
if (!defined('SESSION_DAYS')) define('SESSION_DAYS', '30');     // 登入有效天數
