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

    if ($action === 'delete_snapshots' && $account) {
        $n = $assetService->deleteSnapshots($uid, $account['name'], $account['currency_unit'], (array)($_POST['dates'] ?? []));
        flash($n ? "已刪除 {$n} 筆快照" : '沒有選取任何快照', $n ? 'ok' : 'error');
        redirect('account.php?' . http_build_query(['name' => $account['name'], 'cur' => $account['currency_unit']]));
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
    $useShares = !empty($_POST['use_shares']) && in_array($type, HOLDING_TYPES, true);
    $symbol = strtoupper(trim((string)($_POST['symbol'] ?? '')));
    $qty = $_POST['quantity'] ?? '';
    $cost = trim((string)($_POST['cost_basis'] ?? ''));
    $loanRate = trim((string)($_POST['loan_rate'] ?? ''));
    $loanPay = trim((string)($_POST['loan_payment'] ?? ''));

    if ($saveName === '') $error = '請填帳戶名稱';
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $error = '日期格式不對';
    elseif (!preg_match('/^[A-Z0-9]{2,10}$/', $currency)) $error = '幣別代碼不對';
    elseif ($useShares && !preg_match('/^[A-Z0-9.\-^=]{1,20}$/', $symbol)) $error = '請填股票代號，例如 2330、0050、AAPL';
    elseif ($useShares && (!is_numeric($qty) || (float)$qty <= 0)) $error = '股數要是大於 0 的數字';
    elseif ($useShares && $cost !== '' && !is_numeric($cost)) $error = '成本要是數字';
    elseif ($type === 'Liability' && $loanRate !== '' && (!is_numeric($loanRate) || (float)$loanRate < 0 || (float)$loanRate > 100)) $error = '年利率要是 0～100 的數字';
    elseif ($type === 'Liability' && $loanPay !== '' && (!is_numeric($loanPay) || (float)$loanPay < 0)) $error = '每月還款要是數字';

    if (!$error && $useShares) {
        // 用最新股價算市值；抓不到股價時才用手填的市值
        $p = (new PriceService())->getPrice($symbol, $currency);
        if ($p) {
            $balance = (float)$qty * $assetService->convertPrice(new ExchangeRateService(), $p['price'], $p['currency'], $currency);
        } elseif (!is_numeric($balance) || $balance === '') {
            $error = "暫時抓不到 {$symbol} 的股價。請確認代號，或先在「市值」欄手動填一次。";
        }
    }
    if (!$error && !$useShares && !is_numeric($balance)) $error = '餘額要是數字';

    if (!$error) {
        if ($assetService->upsertAccountBalance($uid, $saveName, (float)$balance, $type, $currency, $date)) {
            $useShares
                ? $assetService->setHolding($uid, $saveName, $currency, $symbol, (float)$qty, $cost === '' ? 0 : (float)$cost)
                : $assetService->setHolding($uid, $saveName, $currency, '', 0, 0);
            if ($type === 'Liability' && ($loanRate !== '' || $loanPay !== '')) {
                $assetService->setLoanTerms($uid, $saveName, $currency, $loanRate === '' ? 0 : (float)$loanRate, $loanPay === '' ? 0 : (float)$loanPay);
            } else {
                $assetService->setLoanTerms($uid, $saveName, $currency, null, null);
            }
            flash("已儲存「{$saveName}」");
            redirect('index.php');
        } else $error = '儲存失敗';
    }
}

$isNew = !$account;
$terms = $account ? ($assetService->getLoanTerms($uid)[$account['name'] . '|' . $account['currency_unit']] ?? null) : null;
$form = [
    'name' => $_POST['name'] ?? ($account['name'] ?? ''),
    'type' => $_POST['type'] ?? ($account['type'] ?? 'Cash'),
    'currency' => $_POST['currency'] ?? ($account['currency_unit'] ?? 'TWD'),
    'balance' => $_POST['balance'] ?? ($account ? (float)$account['balance'] : ''),
    'date' => $_POST['date'] ?? date('Y-m-d'),
    'use_shares' => $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['use_shares']) : ($account ? $account['holding'] : true),
    'symbol' => $_POST['symbol'] ?? ($account['symbol'] ?? ''),
    'quantity' => $_POST['quantity'] ?? (($account['quantity'] ?? 0) > 0 ? (float)$account['quantity'] : ''),
    'cost_basis' => $_POST['cost_basis'] ?? (($account['cost_basis'] ?? 0) > 0 ? (float)$account['cost_basis'] : ''),
    'loan_rate' => $_POST['loan_rate'] ?? ($terms ? $terms['rate'] + 0 : ''),
    'loan_payment' => $_POST['loan_payment'] ?? ($terms && $terms['payment'] > 0 ? $terms['payment'] + 0 : ''),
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
      <div id="shares-box" class="shares-box">
        <label class="check"><input type="checkbox" name="use_shares" value="1" id="use-shares" <?= $form['use_shares'] ? 'checked' : '' ?>> 用股數計算（自動抓股價）</label>
        <div class="row shares-only">
          <label>代號<input class="input" name="symbol" id="symbol" value="<?= h($form['symbol']) ?>" placeholder="2330、0050、AAPL" autocapitalize="characters" autocomplete="off"></label>
          <label>股數<input class="input" name="quantity" type="number" step="any" min="0" inputmode="decimal" value="<?= h($form['quantity']) ?>"></label>
        </div>
        <label class="shares-only">成本總額（選填，用來算損益）<input class="input" name="cost_basis" type="number" step="any" min="0" inputmode="decimal" value="<?= h($form['cost_basis']) ?>"></label>
        <p class="muted small shares-only">台股填數字代號、幣別選台幣；日股填 7203 並選日圓；美股填 AAPL 並選美元。</p>
        <?php if ($account && $account['holding']): ?>
        <div class="holding-now shares-only">
          <?php if ($account['price'] !== null):
            $mv = (float)$account['balance']; $pl = $account['cost_basis'] > 0 ? $mv - $account['cost_basis'] : null; ?>
          <div><span class="muted">目前股價</span><strong><?= number_format($account['price'], 2) ?> <?= h($account['currency_unit']) ?></strong></div>
          <div><span class="muted">市值</span><strong><?= amount($mv, $account['currency_unit']) ?></strong></div>
          <?php if ($pl !== null): ?>
          <div><span class="muted">未實現損益</span><strong class="<?= $pl >= 0 ? 'pos' : 'neg' ?>"><?= $pl >= 0 ? '+' : '−' ?><?= amount(abs($pl), $account['currency_unit']) ?>（<?= number_format($pl / $account['cost_basis'] * 100, 1) ?>%）</strong></div>
          <?php endif; ?>
          <?php else: ?>
          <p class="muted small">暫時抓不到股價，先沿用上次的市值。</p>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
      <div id="loan-box" class="shares-box">
        <div class="row">
          <label>年利率（%，選填）<input class="input" name="loan_rate" type="number" step="any" min="0" max="100" inputmode="decimal" value="<?= h($form['loan_rate']) ?>" placeholder="例如 3.88"></label>
          <label>每月還款（選填）<input class="input" name="loan_payment" type="number" step="any" min="0" inputmode="decimal" value="<?= h($form['loan_payment']) ?>" placeholder="只繳利息就留空"></label>
        </div>
        <p class="muted small">現金流頁用這兩格算每月利息和本金。每月還款留空代表只繳利息（例如股票質押）。</p>
      </div>
      <div class="row">
        <label><span id="balance-label">餘額</span><input class="input" name="balance" id="balance" type="number" step="any" inputmode="decimal" value="<?= h($form['balance']) ?>" <?= $isNew ? '' : 'autofocus' ?>></label>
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
      <form method="post" id="snap-form" onsubmit="return confirm('刪除選取的 ' + document.querySelectorAll('.snap-cb:checked').length + ' 筆快照？')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_snapshots">
        <div class="snap-tools">
          <label class="check"><input type="checkbox" id="snap-all"> 全選</label>
          <span class="muted small">按住 Shift 可一次勾一段</span>
          <button class="btn btn-danger-ghost btn-sm" id="snap-del" disabled>刪除選取</button>
        </div>
        <ul class="hist-list">
          <?php foreach ($snapshots as $s): ?>
          <li>
            <label class="snap-row">
              <input type="checkbox" class="snap-cb" name="dates[]" value="<?= h($s['snapshot_date']) ?>">
              <span><?= h($s['snapshot_date']) ?></span>
            </label>
            <strong><?= amount($s['balance'], $s['currency_unit']) ?> <?= h($s['currency_unit']) ?></strong>
          </li>
          <?php endforeach; ?>
        </ul>
      </form>
      <script>
      (function () {
        var cbs = Array.prototype.slice.call(document.querySelectorAll('.snap-cb')), all = document.getElementById('snap-all'),
            btn = document.getElementById('snap-del'), last = null;
        function sync() {
          var n = cbs.filter(function (c) { return c.checked; }).length;
          btn.disabled = !n; btn.textContent = n ? '刪除選取（' + n + '）' : '刪除選取';
          all.checked = n === cbs.length; all.indeterminate = n > 0 && n < cbs.length;
        }
        cbs.forEach(function (c, i) {
          c.addEventListener('click', function (e) {
            if (e.shiftKey && last !== null) {
              var a = Math.min(last, i), b = Math.max(last, i);
              for (var k = a; k <= b; k++) cbs[k].checked = c.checked;
            }
            last = i; sync();
          });
        });
        all.addEventListener('change', function () { cbs.forEach(function (c) { c.checked = all.checked; }); sync(); });
      })();
      </script>
      <?php endif; ?>
    </section>

    <form method="post" class="danger-zone" onsubmit="return confirm('確定刪除「<?= h($account['name']) ?>」？')">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete_account">
      <button class="btn btn-danger-ghost">刪除這個帳戶</button>
    </form>
<?php endif; ?>

  <script>
  (function () {
    var HOLD = <?= json_encode(HOLDING_TYPES) ?>;
    var type = document.getElementById('type'), box = document.getElementById('shares-box'),
        use = document.getElementById('use-shares'), bal = document.getElementById('balance'), lbl = document.getElementById('balance-label');
    function sync() {
      var canShares = HOLD.indexOf(type.value) !== -1, on = canShares && use.checked;
      box.hidden = !canShares;
      document.getElementById('loan-box').hidden = type.value !== 'Liability';
      box.querySelectorAll('.shares-only').forEach(function (e) { e.hidden = !on; });
      lbl.textContent = on ? '市值（抓不到股價時才需要填）' : '餘額';
      bal.required = !on;
    }
    type.addEventListener('change', sync); use.addEventListener('change', sync); sync();
<?php if ($isNew): ?>
    // 新增帳戶時，選了加密貨幣就自動把類型改成「加密貨幣」
    document.getElementById('currency').addEventListener('change', function () {
      var fiat = <?= json_encode(ExchangeRateService::FIAT_CURRENCIES) ?>;
      if (fiat.indexOf(this.value) === -1) { type.value = 'Crypto'; sync(); }
    });
<?php endif; ?>
  })();
  </script>
<?php page_footer();
