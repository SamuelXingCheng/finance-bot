<?php
// 新增帳戶／更新單一帳戶餘額／歷史快照／刪除
require_once __DIR__ . '/src/bootstrap.php';

$uid = require_login();
$assetService = new AssetService();
$name = trim((string)($_GET['name'] ?? ''));
$cur = strtoupper(trim((string)($_GET['cur'] ?? '')));

$account = null;
if ($name !== '') {
    foreach ($assetService->getAccounts($uid) as $a) {
        if ($a['name'] === $name && ($cur === '' || $a['currency_unit'] === $cur)) { $account = $a; break; }
    }
    if (!$account) { flash('找不到這個帳戶', 'error'); redirect('index.php'); }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? 'save';

    if ($action === 'delete_account' && $account) {
        $assetService->deleteAccount($uid, $account['name'], $account['currency_unit']);
        flash("已刪除「{$account['name']}」");
        redirect('index.php');
    }

    if ($action === 'delete_snapshot' && $account) {
        $assetService->deleteSnapshot($uid, $account['name'], $account['currency_unit'], (string)($_POST['snapshot_date'] ?? ''));
        flash('已刪除該日快照');
        redirect('account.php?' . http_build_query(['name' => $account['name'], 'cur' => $account['currency_unit']]));
    }

    // 儲存
    $saveName = $account ? $account['name'] : trim((string)($_POST['name'] ?? ''));
    $type = $_POST['type'] ?? 'Cash';
    // 既有帳戶不能改幣別（資料表以名稱＋幣別識別帳戶）
    $currency = $account ? $account['currency_unit'] : strtoupper(trim((string)($_POST['currency'] ?? 'TWD')));
    $balance = $_POST['balance'] ?? '';
    $date = (string)($_POST['date'] ?? date('Y-m-d'));

    if ($saveName === '') $error = '請填帳戶名稱';
    elseif (!is_numeric($balance)) $error = '餘額要是數字';
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $error = '日期格式不對';
    elseif (!preg_match('/^[A-Z0-9]{2,10}$/', $currency)) $error = '幣別代碼不對';
    elseif ($assetService->upsertAccountBalance($uid, $saveName, (float)$balance, $type, $currency, $date)) {
        flash("已儲存「{$saveName}」");
        redirect('index.php');
    } else $error = '儲存失敗';
}

$isNew = !$account;
$form = [
    'name' => $_POST['name'] ?? ($account['name'] ?? ''),
    'type' => $_POST['type'] ?? ($account['type'] ?? 'Cash'),
    'currency' => $_POST['currency'] ?? ($account['currency_unit'] ?? 'TWD'),
    'balance' => $_POST['balance'] ?? ($account ? (float)$account['balance'] : ''),
    'date' => $_POST['date'] ?? date('Y-m-d'),
];
$snapshots = $account ? $assetService->getAccountSnapshots($uid, $account['name'], $account['currency_unit']) : [];
$currencies = CURRENCIES;
if (!isset($currencies[$form['currency']])) $currencies[$form['currency']] = $form['currency'];

page_header(($isNew ? '新增帳戶' : $account['name']) . '｜資產管理'); ?>
    <a class="back" href="index.php">‹ 回總覽</a>

    <form class="card" method="post">
      <?= csrf_field() ?>
      <div class="card-head"><h3><?= $isNew ? '新增帳戶' : '更新餘額' ?></h3></div>
      <label>帳戶名稱
        <input class="input" name="name" value="<?= h($form['name']) ?>" <?= $isNew ? 'required autofocus' : 'disabled' ?> placeholder="例如：三井住友、元大台股">
      </label>
      <div class="row">
        <label>類型
          <select class="input" name="type" id="type">
            <?php foreach (ACCOUNT_TYPES as $k => $v): ?>
            <option value="<?= h($k) ?>" <?= $form['type'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>幣別
          <select class="input" name="currency" id="currency" <?= $isNew ? '' : 'disabled' ?>>
            <?php foreach ($currencies as $k => $v): ?>
            <option value="<?= h($k) ?>" <?= $form['currency'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <div class="row">
        <label>餘額<input class="input" name="balance" type="number" step="any" inputmode="decimal" value="<?= h($form['balance']) ?>" required <?= $isNew ? '' : 'autofocus' ?>></label>
        <label>日期<input class="input" name="date" type="date" value="<?= h($form['date']) ?>" required></label>
      </div>
      <p class="muted small">負債請填正數，系統會自動扣除。同一天重複儲存會覆蓋當天的快照。</p>
      <?php if ($error): ?><p class="error-text"><?= h($error) ?></p><?php endif; ?>
      <button class="btn btn-primary btn-block">儲存</button>
    </form>

<?php if (!$isNew): ?>
    <section class="card">
      <div class="card-head"><h3>歷史快照</h3></div>
      <?php if (!$snapshots): ?>
      <p class="muted small">沒有歷史快照。</p>
      <?php else: ?>
      <ul class="hist-list">
        <?php foreach ($snapshots as $s): ?>
        <li>
          <span><?= h($s['snapshot_date']) ?></span>
          <strong><?= amount($s['balance'], $s['currency_unit']) ?> <?= h($s['currency_unit']) ?></strong>
          <form method="post" onsubmit="return confirm('刪除 <?= h($s['snapshot_date']) ?> 的快照？')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete_snapshot">
            <input type="hidden" name="snapshot_date" value="<?= h($s['snapshot_date']) ?>">
            <button class="btn-link danger">刪除</button>
          </form>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>

    <form method="post" class="danger-zone" onsubmit="return confirm('確定刪除「<?= h($account['name']) ?>」？')">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete_account">
      <button class="btn btn-danger-ghost">刪除這個帳戶</button>
    </form>
<?php endif; ?>

<?php if ($isNew): ?>
  <script>
  // 新增帳戶時，選了加密貨幣就自動把類型改成「加密貨幣」
  document.getElementById('currency').addEventListener('change', function () {
    var fiat = <?= json_encode(ExchangeRateService::FIAT_CURRENCIES) ?>;
    if (fiat.indexOf(this.value) === -1) document.getElementById('type').value = 'Crypto';
  });
  </script>
<?php endif;
page_footer();
