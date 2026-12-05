<?php
// scripts/daily_update.php
// 排程用：每天重抓股價，重算股票類帳戶的市值，市值有變動就記一筆當天快照。
// 現金、房產等不會自己變動的帳戶不動（淨值趨勢會沿用最後一筆餘額）。
//
// 用法：php scripts/daily_update.php [-v]
//   沒有問題時什麼都不印；有帳戶抓不到最新股價時印出訊息並以 1 結束（cPanel 會把輸出寄到信箱）。
//   -v 會列出每個持股的結果。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/AssetService.php';

$verbose = in_array('-v', $argv ?? [], true);
$uid = (int)OWNER_USER_ID;

try {
    $svc = new AssetService();
    $before = [];
    foreach ($svc->getAccounts($uid) as $a) $before[$a['name'] . '|' . $a['currency_unit']] = (float)$a['balance'];
    $accounts = $svc->getAccounts($uid, true);   // true = 不管快取，強制重抓股價
} catch (Throwable $e) {
    fwrite(STDERR, '更新失敗：' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$problems = 0; $holdings = 0; $changed = 0;
foreach ($accounts as $a) {
    if (!$a['holding']) continue;
    $holdings++;
    $key = $a['name'] . '|' . $a['currency_unit'];
    // 沒有股價，或股價已經超過 26 小時沒更新成功（重抓失敗、沿用舊價）都算有問題
    $priceTime = !empty($a['price_updated_at']) ? strtotime($a['price_updated_at']) : 0;
    if ($a['price'] === null || $priceTime < time() - 26 * 3600) {
        $problems++;
        fwrite(STDERR, "抓不到最新股價：{$a['name']}（{$a['symbol']}），沿用舊市值 " . number_format((float)$a['balance']) . " {$a['currency_unit']}" . PHP_EOL);
        continue;
    }
    $isChanged = abs((float)$a['balance'] - ($before[$key] ?? 0)) >= 0.5;
    if ($isChanged) $changed++;
    if ($verbose) {
        printf("%s（%s）：%s 股 × %s = %s %s%s\n", $a['name'], $a['symbol'], rtrim(rtrim(number_format($a['quantity'], 4), '0'), '.'),
            number_format($a['price'], 2), number_format((float)$a['balance']), $a['currency_unit'], $isChanged ? '（已更新）' : '');
    }
}
if ($verbose) echo "持股 {$holdings} 檔，市值有變動 {$changed} 檔，抓不到股價 {$problems} 檔。\n";
exit($problems ? 1 : 0);
