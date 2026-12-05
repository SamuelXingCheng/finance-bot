<?php
// 一次性：把舊「加密貨幣」頁的持倉（crypto_holdings）寫成一般帳戶（type = Crypto，帳戶名「加密貨幣 BTC」等）。
// 已經有同幣別的 Crypto 帳戶就跳過，不會重複建立。
// 用法：php scripts/migrate_crypto_to_accounts.php          （只列出，不寫入）
//       php scripts/migrate_crypto_to_accounts.php --apply  （寫入）
// crypto_holdings、crypto_transactions 不會被修改或刪除。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AssetService.php';

$apply = in_array('--apply', $argv, true);
$userId = (int)OWNER_USER_ID;
$pdo = Database::getInstance()->getConnection();

$stmt = $pdo->prepare('SELECT UPPER(currency) AS cur, quantity FROM crypto_holdings WHERE user_id = ? AND quantity <> 0 ORDER BY currency');
$stmt->execute([$userId]);
$holdings = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT UPPER(currency_unit) FROM accounts WHERE user_id = ? AND type = 'Crypto'");
$stmt->execute([$userId]);
$existing = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));

if (!$holdings) { echo "crypto_holdings 沒有持倉資料。\n"; exit; }

$assetService = new AssetService();
$today = date('Y-m-d');
foreach ($holdings as $h) {
    $sym = $h['cur'];
    $qty = (float)$h['quantity'];
    $name = "加密貨幣 {$sym}";
    $qtyText = rtrim(rtrim(number_format($qty, 8, '.', ''), '0'), '.');
    if (isset($existing[$sym])) {
        printf("%-20s %s %s（已有 %s 帳戶，跳過）\n", $name, $qtyText, $sym, $sym);
        continue;
    }
    printf("%-20s %s %s\n", $name, $qtyText, $sym);
    if ($apply) $assetService->upsertAccountBalance($userId, $name, $qty, 'Crypto', $sym, $today);
}
echo $apply ? "已寫入。\n" : "（試算，未寫入。確認後加 --apply）\n";
