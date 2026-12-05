<?php
// 產生 .env 用的 APP_PASSWORD_HASH
// 用法：php scripts/hash_password.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

fwrite(STDOUT, '請輸入登入密碼: ');
system('stty -echo 2>/dev/null');
$password = trim((string)fgets(STDIN));
system('stty echo 2>/dev/null');
fwrite(STDOUT, PHP_EOL);

if (strlen($password) < 8) {
    fwrite(STDERR, "密碼至少 8 個字元。\n");
    exit(1);
}
echo 'APP_PASSWORD_HASH=' . password_hash($password, PASSWORD_DEFAULT) . PHP_EOL;
echo 'APP_SECRET=' . bin2hex(random_bytes(32)) . PHP_EOL;
