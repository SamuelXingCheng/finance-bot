<?php
// 一次性：把舊「加密貨幣」頁的交易流水（crypto_transactions）換算成目前持倉，
// 寫成一般帳戶（type = Crypto，帳戶名「加密貨幣 BTC」等），快照日期為今天。
// 用法：php scripts/migrate_crypto_to_accounts.php          （只列出，不寫入）
//       php scripts/migrate_crypto_to_accounts.php --apply  （寫入）
// crypto_transactions 表不會被修改或刪除。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AssetService.php';

$apply = in_array('--apply', $argv, true);
$userId = (int)OWNER_USER_ID;
$pdo = Database::getInstance()->getConnection();

$stmt = $pdo->prepare('SELECT type, base_currency, quote_currency, quantity, total, fee
                       FROM crypto_transactions WHERE user_id = ? ORDER BY transaction_date ASC, id ASC');
$stmt->execute([$userId]);

$holdings = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tx) {
    $sym = strtoupper($tx['base_currency'] ?? '');
    $quote = strtoupper($tx['quote_currency'] ?? 'USDT');
    $qty = (float)$tx['quantity'];
    $total = (float)$tx['total'];
    $fee = (float)$tx['fee'];
    if ($sym !== '') $holdings[$sym] = $holdings[$sym] ?? 0.0;
    if ($quote === 'USDT') $holdings['USDT'] = $holdings['USDT'] ?? 0.0;

    switch ($tx['type']) {
        case 'deposit':
        case 'earn':
        case 'adjustment':
            if ($sym !== '') $holdings[$sym] += $qty;
            break;
        case 'withdraw':
            if ($sym !== '') $holdings[$sym] -= $qty;
            break;
        case 'buy':
            if ($sym !== '') $holdings[$sym] += $qty;
            if ($quote === 'USDT') $holdings['USDT'] -= $total;
            break;
        case 'sell':
            if ($sym !== '') $holdings[$sym] -= $qty;
            if ($quote === 'USDT') $holdings['USDT'] += ($total - $fee);
            break;
    }
}

$assetService = new AssetService();
$today = date('Y-m-d');
foreach ($holdings as $sym => $bal) {
    if (abs($bal) < 1e-8) continue;
    $name = "加密貨幣 {$sym}";
    printf("%-20s %s %s\n", $name, rtrim(rtrim(number_format($bal, 8, '.', ''), '0'), '.'), $sym);
    if ($apply) {
        $assetService->upsertAccountBalance($userId, $name, $bal, 'Crypto', $sym, $today);
    }
}
echo $apply ? "已寫入。\n" : "（試算，未寫入。確認後加 --apply）\n";
