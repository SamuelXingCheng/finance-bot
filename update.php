<?php
// 一次更新所有帳戶的餘額（例如每月底做一次）
require_once __DIR__ . '/src/bootstrap.php';

$uid = require_login();
$assetService = new AssetService();
$accounts = $assetService->getAccounts($uid);
// 依類型順序（現金、股票、債券、加密貨幣、其他、負債）排列
$order = array_flip(array_keys(ACCOUNT_TYPES));
usort($accounts, fn($x, $y) => [($order[$x['type']] ?? 4), -$x['twd_value']] <=> [($order[$y['type']] ?? 4), -$y['twd_value']]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $date = (string)($_POST['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    $names = $_POST['name'] ?? [];
    $balances = $_POST['balance'] ?? [];
    $byName = [];
    foreach ($accounts as $a) $byName[$a['name'] . '|' . $a['currency_unit']] = $a;
    $saved = 0;
    foreach ($names as $i => $n) {
        $a = $byName[$n] ?? null;
        if (!$a) continue;
        $v = $balances[$i] ?? '';
        if ($v === '' || !is_numeric($v)) continue;           // 空白 = 不更新
        if ($a['holding']) {
            // 持股帳戶填的是股數：改股數後用目前股價重算市值
            if ((float)$v === (float)$a['quantity'] && empty($_POST['all'])) continue;
            if ((float)$v <= 0) continue;
            $price = $a['price'] ?? ($a['quantity'] > 0 ? (float)$a['balance'] / $a['quantity'] : 0);
            if ($assetService->upsertAccountBalance($uid, $a['name'], (float)$v * $price, $a['type'], $a['currency_unit'], $date)) {
                $assetService->setHolding($uid, $a['name'], $a['currency_unit'], $a['symbol'], (float)$v, $a['cost_basis']);
                $saved++;
            }
            continue;
        }
        if ((float)$v === (float)$a['balance'] && empty($_POST['all'])) continue; // 沒變動就跳過
        if ($assetService->upsertAccountBalance($uid, $a['name'], (float)$v, $a['type'], $a['currency_unit'], $date)) $saved++;
    }
    flash("已更新 {$saved} 個帳戶");
    redirect('index.php');
}

page_header('一次更新｜資產管理'); ?>
    <a class="back" href="index.php">‹ 回總覽</a>
    <form class="card" method="post">
      <?= csrf_field() ?>
      <div class="card-head"><h3>一次更新所有帳戶</h3></div>
      <label>快照日期<input class="input" type="date" name="date" value="<?= h(date('Y-m-d')) ?>" required></label>
      <p class="muted small">只會儲存數字有變動的帳戶。股票帳戶填的是股數，市值會用最新股價自動算。帳戶餘額沒變但也想記一筆，請勾選下方選項。</p>
      <div class="bulk">
        <?php foreach ($accounts as $i => $a): ?>
        <label class="bulk-row">
          <span class="bulk-name"><?= h($a['name']) ?> <span class="tag"><?= h($a['holding'] ? $a['symbol'] . ' 股數' : $a['currency_unit']) ?></span></span>
          <input type="hidden" name="name[<?= $i ?>]" value="<?= h($a['name'] . '|' . $a['currency_unit']) ?>">
          <input class="input" type="number" step="any" inputmode="decimal" name="balance[<?= $i ?>]" value="<?= h($a['holding'] ? $a['quantity'] : (float)$a['balance']) ?>">
        </label>
        <?php endforeach; ?>
      </div>
      <label class="check"><input type="checkbox" name="all" value="1"> 沒變動的帳戶也記一筆快照</label>
      <button class="btn btn-primary btn-block">全部儲存</button>
    </form>
<?php page_footer();
