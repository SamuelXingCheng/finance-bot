<?php
// cashflow.php — 現金流與資產速度：每月收入 − 支出，加上持股預估增值，推估淨值走勢
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/SpendingService.php';
require_once __DIR__ . '/src/Cashflow.php';
require_once __DIR__ . '/src/CashflowSettings.php';

$uid = require_login();
$assetService = new AssetService();
$svc = new SpendingService();
$sheet = $svc->isConfigured() ? $svc->get() : ['rows' => [], 'fixed' => [], 'rates' => [], 'error' => null];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save_oneoff') {
        $ok = CashflowSettings::save($uid, CashflowSettings::sanitize($_POST));
        flash($ok ? '已儲存一次性支出的規則' : '儲存失敗', $ok ? 'ok' : 'error');
    } elseif ($action === 'mark_tx') {
        $mode = (string)($_POST['mode'] ?? '');
        $ok = CashflowSettings::mark($uid, (string)($_POST['tx'] ?? ''), $mode === 'clear' ? null : $mode);
        if (!empty($_POST['ajax'])) { header('Content-Type: application/json'); echo json_encode(['ok' => $ok]); exit; }
        if (!$ok) flash('標記失敗', 'error');
        redirect('cashflow.php#c-one-card');
    } elseif ($action === 'reset_oneoff') {
        CashflowSettings::reset($uid);
        flash('已還原預設規則');
    }
    redirect('cashflow.php#c-one-card');
}

$cf = (new Cashflow(new ExchangeRateService()))->build($assetService->getAccounts($uid), $assetService->getLoanTerms($uid), $sheet, null, CashflowSettings::load($uid), CashflowSettings::marks($uid));
$rules = $cf['spend']['rules'];
$rs = $rules['settings'];

page_header('現金流｜資產管理'); ?>
<?php if (!$svc->isConfigured()): ?>
    <div class="flash error">還沒連上記帳表，收入和支出會是空的。照 README「記帳表連線」的步驟設定。</div>
<?php elseif ($sheet['error']): ?>
    <div class="flash error"><?= h($sheet['error']) ?></div>
<?php endif; ?>

    <section class="card hero">
      <div class="card-head cf-head">
        <div class="hero-label">每月淨值變化 <span class="muted small">（現在的收入 − 支出，不含增值）</span></div>
        <div class="seg" id="c-cur" role="group" aria-label="顯示幣別"><button type="button" data-c="JPY" class="active">日圓</button><button type="button" data-c="TWD">台幣</button></div>
      </div>
      <div class="hero-value" id="c-flow">—</div>
      <div class="muted small" id="c-speed"></div>
      <div class="hero-sub cf-sub">
        <div><span class="muted">每月收入</span><strong id="c-in">—</strong></div>
        <div><span class="muted">每月支出（含一次性預留）</span><strong id="c-out">—</strong></div>
        <div><span class="muted">預估增值／月</span><strong id="c-growth">—</strong></div>
      </div>
    </section>

    <section class="card">
      <div class="card-head"><h3>淨值推估</h3><span class="muted small" id="c-proj-note"></span></div>
      <div class="cf-controls">
        <div class="seg" id="c-horizon" role="group" aria-label="推估期間">
          <button type="button" data-h="12">1 年</button><button type="button" data-h="36" class="active">3 年</button><button type="button" data-h="60">5 年</button><button type="button" data-h="120">10 年</button>
        </div>
        <label class="cf-rate">假設年增率
          <input class="input" type="number" step="0.5" id="c-rate" placeholder="各檔歷史" inputmode="decimal"> %
        </label>
      </div>
      <div class="cf-legend">
        <span><i class="ln ln-a"></i>不含增值（只算收入 − 支出）</span>
        <span><i class="ln ln-b"></i>含預估增值</span>
      </div>
      <div class="chart-box"><canvas id="c-chart" role="img" aria-label="未來淨值推估折線圖"></canvas></div>
      <div class="hero-sub" id="c-end"></div>
      <p class="muted small ov-foot">每個月：收入（依開始月／結束月）＋配息 − 支出 − 貸款利息。貸款本金會讓現金變少、負債也變少，所以不影響淨值。增值只算持股市值，留空用各檔過去股價的年增率（不含配息，避免重複算），也可以填一個數字統一假設。過去的漲幅不代表未來。</p>
    </section>

    <section class="card">
      <div class="card-head"><h3>收入</h3><span class="muted small">記帳表「固定收支」收支＝收入，配息由持股自動算</span></div>
      <ul class="cf-list" id="c-income"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>支出</h3><span class="muted small" id="c-spend-note"></span></div>
      <ul class="cf-list" id="c-spend"></ul>
    </section>

    <section class="card" id="c-one-card">
      <div class="card-head"><h3>一次性大額支出</h3><span class="muted small" id="c-one-note"></span></div>
      <label class="cf-reserve">每月預留（<span id="c-one-cur">日圓</span>）
        <input class="input" type="number" step="1000" min="0" id="c-one-in" inputmode="numeric">
        <button type="button" class="btn btn-ghost btn-sm" id="c-one-reset">用實際平均</button>
      </label>
      <p class="muted small" id="c-one-help"></p>
      <div id="c-cand-box" class="cf-cand" hidden>
        <h4 id="c-cand-title">待確認的大額支出</h4>
        <p class="muted small" id="c-cand-help"></p>
        <ul class="cf-list" id="c-cand"></ul>
      </div>
      <details class="cf-details" id="c-pick">
        <summary id="c-pick-sum">逐筆挑選</summary>
        <p class="muted small">最近幾個完整月份的每一筆交易（不含保費），每一筆都可以單獨標成一次性或日常，不限金額和分類。標記馬上生效，優先於下面的規則。</p>
        <div class="cf-filter">
          <input class="input" type="search" id="c-q" placeholder="搜尋店家、品項、分類" autocomplete="off">
          <select class="input" id="c-f-cat" aria-label="分類"><option value="">全部分類</option></select>
          <select class="input" id="c-f-state" aria-label="狀態">
            <option value="">全部</option><option value="one">一次性</option><option value="cand">待確認</option><option value="marked">我標記的</option>
          </select>
          <select class="input" id="c-f-sort" aria-label="排序"><option value="amt">金額大到小</option><option value="date">日期新到舊</option></select>
        </div>
        <ul class="cf-list" id="c-tx-list"></ul>
        <button type="button" class="btn btn-ghost btn-sm" id="c-more" hidden>顯示更多</button>
      </details>
      <details class="cf-details" id="c-rules">
        <summary>分類規則設定<?= $rules['is_default'] ? '（目前是預設）' : '（已自訂）' ?></summary>
        <form method="post" class="cf-rules">
          <?= csrf_field() ?><input type="hidden" name="action" value="save_oneoff">
          <p class="muted small">符合「專案」或「分類」規則的交易，算一次性，不放進日常支出的平均。單筆大額只會列在上面的「待確認」，由你逐筆決定。只看最近 <?= count($cf['spend']['months']) ?> 個完整月份。</p>
          <div class="row">
            <label>單筆超過（日圓）就列出來讓我確認
              <input class="input" type="number" name="big_tx" min="0" step="1000" inputmode="numeric" value="<?= h($rs['big_tx']) ?>">
              <span class="muted small">只是列出來，不會自動算一次性；填 0 就不列</span>
            </label>
            <label>專案橫跨不到幾個月算一次性
              <input class="input" type="number" name="proj_months" min="0" max="36" inputmode="numeric" value="<?= h($rs['proj_months']) ?>">
              <span class="muted small">填 0 代表不用這條</span>
            </label>
          </div>

          <h4>專案</h4>
<?php if ($rules['projects']): ?>
          <div class="ov-scroll"><table class="ov-table cf-rtable">
            <thead><tr><th class="sticky">專案</th><th class="num">橫跨</th><th class="num">總額</th><th>算成</th></tr></thead>
            <tbody>
<?php foreach ($rules['projects'] as $pj): ?>
              <tr>
                <td class="sticky"><?= h($pj['name']) ?></td>
                <td class="num"><?= (int)$pj['months'] ?> 個月</td>
                <td class="num cf-amt" data-jpy="<?= (int)$pj['total_jpy'] ?>"></td>
                <td><select class="input" name="proj[<?= h($pj['name']) ?>]">
                  <option value="">自動（<?= $pj['auto'] === 'one' ? '一次性' : '日常' ?>）</option>
                  <option value="one" <?= $pj['override'] === 'one' ? 'selected' : '' ?>>一次性</option>
                  <option value="daily" <?= $pj['override'] === 'daily' ? 'selected' : '' ?>>日常</option>
                </select></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table></div>
<?php else: ?>
          <p class="muted small">記帳表還沒有填「專案」。</p>
<?php endif; ?>

          <h4>分類</h4>
          <p class="muted small"><b>一次性</b>＝這個分類或子分類一律算一次性。<b>不列待確認</b>＝金額再大也不提醒你確認（例如房租）。</p>
          <div class="ov-scroll"><table class="ov-table cf-rtable">
            <thead><tr><th class="sticky">分類／子分類</th><th class="num">近期金額</th><th class="ctr">一次性</th><th class="ctr">不列待確認</th></tr></thead>
            <tbody>
<?php $lastCat = null; foreach ($rules['pairs'] as $pr):
  if ($pr['cat'] !== $lastCat): $lastCat = $pr['cat']; ?>
              <tr class="cat-row">
                <td class="sticky"><?= h($pr['cat']) ?></td><td></td>
                <td class="ctr"><input type="checkbox" name="cats[]" value="<?= h($pr['cat']) ?>" <?= in_array($pr['cat'], $rs['cats'], true) ? 'checked' : '' ?> aria-label="<?= h($pr['cat']) ?> 整個分類算一次性"></td>
                <td></td>
              </tr>
<?php endif; ?>
              <tr class="sub-row">
                <td class="sticky"><span class="sub-name"><?= h($pr['sub']) ?></span></td>
                <td class="num cf-amt" data-jpy="<?= (int)$pr['jpy'] ?>"></td>
                <td class="ctr"><input type="checkbox" name="subs[]" value="<?= h($pr['key']) ?>" <?= in_array($pr['key'], $rs['subs'], true) ? 'checked' : '' ?> aria-label="<?= h($pr['key']) ?> 算一次性"></td>
                <td class="ctr"><input type="checkbox" name="exempt[]" value="<?= h($pr['key']) ?>" <?= in_array($pr['key'], $rs['exempt'], true) ? 'checked' : '' ?> aria-label="<?= h($pr['key']) ?> 不列入待確認"></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table></div>
          <div class="cf-actions">
            <button class="btn btn-primary btn-sm">儲存規則</button>
            <button class="btn btn-ghost btn-sm" form="c-rules-reset" onclick="return confirm('還原成預設規則？')">還原預設</button>
          </div>
        </form>
        <form method="post" id="c-rules-reset"><?= csrf_field() ?><input type="hidden" name="action" value="reset_oneoff"></form>
      </details>
    </section>

    <section class="card">
      <div class="card-head"><h3>持股</h3><span class="muted small">配息＝過去 12 個月每股配息 × 股數（稅前）</span></div>
      <div class="ov-scroll"><table class="ov-table" id="c-hold"></table></div>
      <p class="muted small ov-foot" id="c-hold-note"></p>
    </section>

    <section class="card" id="c-loan-card">
      <div class="card-head"><h3>負債</h3><span class="muted small">在帳戶頁設定年利率和每月還款</span></div>
      <ul class="cf-list" id="c-loan"></ul>
    </section>

    <section class="card" id="c-warn-card" hidden>
      <div class="card-head"><h3>注意</h3></div>
      <ul class="cf-warn" id="c-warn"></ul>
    </section>

  <script src="assets/vendor/chart.umd.min.js"></script>
  <script>
  (function () {
    var D = <?= json_encode($cf, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var $ = function (id) { return document.getElementById(id); };
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; };
    // 所有金額內部都是日圓；顯示時才換成選的幣別（1 TWD = D.twd_jpy 日圓）
    var showCur = 'JPY';
    try { if (localStorage.getItem('cf-cur') === 'TWD' && D.twd_jpy > 0) showCur = 'TWD'; } catch (e) {}
    var conv = function (x) { return showCur === 'TWD' ? x / D.twd_jpy : x; };
    var sym = function () { return showCur === 'TWD' ? 'NT$' : '¥'; };
    var yen = function (x) { return sym() + Math.round(conv(x)).toLocaleString('ja-JP'); };
    var signed = function (x) { return (x >= 0 ? '+' : '−') + yen(Math.abs(x)); };
    var man = function (x) { var c = conv(x); return (c < 0 ? '−' : '') + sym() + (Math.abs(c) / 10000).toLocaleString('ja-JP', { maximumFractionDigits: Math.abs(c) >= 1e6 ? 0 : 1 }) + ' 萬'; };
    var num = function (x, cur) { return Math.round(x).toLocaleString('ja-JP') + ' ' + cur; };
    var ym = function (m) { return m.slice(0, 4) + '/' + (+m.slice(5)); };
    var addMonth = function (m, k) { var y = +m.slice(0, 4), mo = +m.slice(5) - 1 + k; y += Math.floor(mo / 12); mo = ((mo % 12) + 12) % 12; return y + '-' + String(mo + 1).padStart(2, '0'); };
    var active = function (i, m) { return (!i.start || i.start <= m) && (!i.end || i.end >= m); };

    var divMonthly = D.holdings.reduce(function (s, h) { return s + (h.div_annual_jpy || 0) / 12; }, 0);
    var living = D.spend.living_jpy || 0, prem = D.spend.premium_jpy || 0;
    var oneAvg = D.spend.oneoff_avg_jpy || 0, reserve = oneAvg;   // 一次性大額支出每月預留（日圓）
    try { var rs = localStorage.getItem('cf-oneoff'); if (rs !== null && rs !== '' && !isNaN(+rs)) reserve = Math.max(0, +rs); } catch (e) {}
    var sheetLoans = D.sheet_loans.reduce(function (s, l) { return s + l.monthly_jpy; }, 0);
    var custom = null, horizon = 36;
    try { var saved = localStorage.getItem('cf-rate'); if (saved !== null && saved !== '') { custom = +saved; $('c-rate').value = saved; } } catch (e) {}

    // ---- 逐月推估 ----
    function project(H) {
      var loans = D.loans.filter(function (l) { return l.has_terms; }).map(function (l) {
        return { bal: l.balance_jpy, r: l.rate / 100 / 12, pay: l.interest_only ? null : l.payment_jpy };
      });
      var hv = D.holdings.map(function (h) { return { v: h.value_jpy, g: custom !== null ? custom / 100 : (h.cagr || 0) }; });
      if (custom !== null) D.unpriced.forEach(function (u) { hv.push({ v: u.value_jpy, g: custom / 100 }); });
      var a = D.net_worth_jpy, b = D.net_worth_jpy, out = { labels: ['現在'], a: [a], b: [b], months: [] };
      for (var k = 1; k <= H; k++) {
        var m = addMonth(D.month, k);
        var inc = divMonthly;
        D.incomes.forEach(function (i) { if (active(i, m)) inc += i.monthly_jpy; });
        var interest = 0, cash = 0;
        loans.forEach(function (l) {
          if (l.bal <= 0) return;
          var it = l.bal * l.r, pay = l.pay === null ? it : Math.min(l.pay, l.bal + it);
          interest += it; cash += pay; l.bal -= (pay - it);
        });
        var flow = inc - living - prem - reserve - interest - sheetLoans, growth = 0;
        hv.forEach(function (h) { var g = h.v * (Math.pow(1 + h.g, 1 / 12) - 1); h.v += g; growth += g; });
        a += flow; b += flow + growth;
        out.labels.push(ym(m)); out.a.push(a); out.b.push(b);
        out.months.push({ m: m, inc: inc, flow: flow, growth: growth, cash: inc - living - prem - reserve - cash - sheetLoans });
      }
      return out;
    }

    // ---- 現在每月 ----
    var incNow = divMonthly;
    D.incomes.forEach(function (i) { if (i.active) incNow += i.monthly_jpy; });
    var interestNow = D.loans.reduce(function (s, l) { return s + (l.interest_jpy || 0); }, 0);
    var principalNow = D.loans.reduce(function (s, l) { return s + (l.has_terms && !l.interest_only ? Math.max(0, l.payment_jpy - l.interest_jpy) : 0); }, 0);
    var outNow, flowNow;

    var css = getComputedStyle(document.documentElement);
    var v = function (n) { return css.getPropertyValue(n).trim(); };
    var chart = new Chart($('c-chart'), {
      type: 'line',
      data: { labels: [], datasets: [] },
      options: {
        responsive: true, maintainAspectRatio: false, animation: { duration: 200 },
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return c.dataset.label + '  ' + man(c.raw); } } } },
        scales: {
          x: { grid: { display: false }, ticks: { color: v('--text-secondary'), maxTicksLimit: 7, autoSkip: true } },
          y: { grid: { color: v('--grid') }, border: { display: false },
               ticks: { color: v('--text-secondary'), maxTicksLimit: 5, callback: function (x) { return man(x); } } }
        }
      }
    });

    function render() {
      outNow = living + prem + reserve + interestNow + sheetLoans;
      flowNow = incNow - outNow;
      var p = project(horizon), last = p.months.length - 1;
      var growthNow = p.months.length ? p.months[0].growth : 0;
      $('c-flow').textContent = signed(flowNow);
      $('c-flow').className = 'hero-value ' + (flowNow >= 0 ? 'cf-up' : 'cf-down');
      $('c-in').textContent = yen(incNow);
      $('c-out').textContent = yen(outNow);
      $('c-growth').textContent = signed(growthNow);
      var y1 = p.months.slice(0, 12), avg = y1.reduce(function (s, x) { return s + x.flow; }, 0) / (y1.length || 1);
      var avgG = y1.reduce(function (s, x) { return s + x.flow + x.growth; }, 0) / (y1.length || 1);
      var speed = [];
      if (flowNow < 0 && D.liquid_jpy > 0) speed.push('照現在的速度，可動用資產 ' + man(D.liquid_jpy) + ' 約可撐 ' + Math.floor(D.liquid_jpy / -flowNow) + ' 個月（不含增值）');
      else if (flowNow >= 0) speed.push('照現在的速度，一年約增加 ' + man(flowNow * 12) + '（不含增值）');
      speed.push('未來 12 個月平均每月 ' + signed(avg) + '，含增值 ' + signed(avgG));
      $('c-speed').textContent = speed.join('。') + '。';

      chart.data.labels = p.labels;
      chart.data.datasets = [
        { label: '不含增值', data: p.a, borderColor: v('--text-secondary'), borderWidth: 2, pointRadius: 0, pointHitRadius: 8, tension: 0 },
        { label: '含預估增值', data: p.b, borderColor: v('--accent'), borderWidth: 2, pointRadius: 0, pointHitRadius: 8, tension: 0 }
      ];
      chart.update();
      var endA = p.a[p.a.length - 1], endB = p.b[p.b.length - 1];
      $('c-end').innerHTML = '<div><span class="muted">現在淨值</span><strong>' + man(D.net_worth_jpy) + '</strong></div>' +
        '<div><span class="muted">' + p.labels[p.labels.length - 1] + ' 不含增值</span><strong>' + man(endA) + '</strong></div>' +
        '<div><span class="muted">含預估增值</span><strong>' + man(endB) + '</strong></div>';
      $('c-proj-note').textContent = custom !== null ? '增值假設每年 ' + custom + '%' : '增值用各檔歷史年增率';
    }

    // ---- 逐筆挑選 ----
    var TX = D.spend.txs, reserveCustom = false, shownMax = 40;
    try { var rc = localStorage.getItem('cf-oneoff'); reserveCustom = rc !== null && rc !== '' && !isNaN(+rc); } catch (e) {}
    var eff = function (t) { return t.mark === 'one' ? true : (t.mark === 'daily' ? false : t.rule !== null); };
    var isCand = function (t) { return D.spend.big_tx > 0 && !eff(t) && !t.mark && !t.exempt && t.amount_jpy >= D.spend.big_tx; };
    function recompute() {
      var n = D.spend.months.length; if (!n) return;
      var one = 0, daily = 0;
      TX.forEach(function (t) { if (eff(t)) one += t.amount_jpy; else daily += t.amount_jpy; });
      oneAvg = one / n; living = daily / n;
      if (!reserveCustom) reserve = oneAvg;
    }
    function rowHtml(t) {
      var one = eff(t);
      var badge = one ? '<span class="tag tag-warn">一次性' + (t.mark === 'one' ? '・你標記' : '・' + esc(t.rule || '')) + '</span>' : (t.mark === 'daily' ? '<span class="tag">日常・你標記</span>' : '');
      var items = t.items.length ? '品項：' + t.items.join('、') : (t.sum || '');
      var btn = function (mode, label) { return '<button type="button" class="btn btn-ghost btn-sm" data-tx="' + esc(t.id) + '" data-mode="' + mode + '">' + label + '</button>'; };
      var btns = t.id ? (one ? btn('daily', '改算日常') : btn('one', '算一次性')) + (t.mark ? btn('clear', '取消標記') : '') : '';
      return '<li class="cf-row cf-tx"><div class="cf-name"><div class="cf-store">' + esc(t.store || '—') + ' ' + badge + '</div>' +
        '<div class="muted small">' + esc(t.date) + '・' + esc(t.cat) + (t.proj ? '・專案：' + esc(t.proj) : '') + '</div>' +
        (items ? '<div class="muted small cf-items">' + esc(items) + '</div>' : '') +
        (btns ? '<div class="cf-mark">' + btns + '</div>' : '') + '</div><strong>' + yen(t.amount_jpy) + '</strong></li>';
    }
    function renderTx() {
      // 待確認：超過門檻、規則沒有歸為一次性、也還沒標記過的
      var cd = TX.filter(isCand), cdSum = cd.reduce(function (s, t) { return s + t.amount_jpy; }, 0);
      $('c-cand-box').hidden = !cd.length;
      if (cd.length) {
        $('c-cand-title').textContent = '待確認的大額支出（' + cd.length + ' 筆，共 ' + yen(cdSum) + '）';
        $('c-cand-help').textContent = '單筆超過 ' + yen(D.spend.big_tx) + '，目前算在日常支出裡。是一次性的（例如家電、年費）按「算一次性」，會移到上面的預留；確定是日常的按「算日常」，之後不再提醒。';
        $('c-cand').innerHTML = cd.slice(0, 30).map(function (t) {
          var items = t.items.length ? '品項：' + t.items.join('、') : (t.sum || '');
          var btn = function (mode, label) { return '<button type="button" class="btn btn-ghost btn-sm" data-tx="' + esc(t.id) + '" data-mode="' + mode + '">' + label + '</button>'; };
          return '<li class="cf-row cf-tx"><div class="cf-name"><div class="cf-store">' + esc(t.store || '—') + '</div><div class="muted small">' + esc(t.date) + '・' + esc(t.cat) + (t.proj ? '・專案：' + esc(t.proj) : '') + '</div>' +
            (items ? '<div class="muted small cf-items">' + esc(items) + '</div>' : '') + '<div class="cf-mark">' + btn('one', '算一次性') + btn('daily', '算日常') + '</div></div><strong>' + yen(t.amount_jpy) + '</strong></li>';
        }).join('') + (cd.length > 30 ? '<li class="muted small">還有 ' + (cd.length - 30) + ' 筆，到下面的「逐筆挑選」看。</li>' : '');
      }
      // 逐筆挑選
      var q = $('c-q').value.trim().toLowerCase(), fc = $('c-f-cat').value, fs = $('c-f-state').value, so = $('c-f-sort').value;
      var list = TX.filter(function (t) {
        if (fc && t.cat !== fc) return false;
        if (fs === 'one' && !eff(t)) return false;
        if (fs === 'cand' && !isCand(t)) return false;
        if (fs === 'marked' && !t.mark) return false;
        if (q && (t.store + ' ' + t.sum + ' ' + t.items.join(' ') + ' ' + t.cat + ' ' + t.proj + ' ' + t.date).toLowerCase().indexOf(q) < 0) return false;
        return true;
      });
      if (so === 'date') list = list.slice().sort(function (a, b) { return a.date < b.date ? 1 : a.date > b.date ? -1 : b.amount_jpy - a.amount_jpy; });
      var nOne = TX.filter(eff).length;
      $('c-pick-sum').textContent = '逐筆挑選（共 ' + TX.length + ' 筆，其中 ' + nOne + ' 筆算一次性）';
      $('c-tx-list').innerHTML = list.slice(0, shownMax).map(rowHtml).join('') || '<li class="muted small">沒有符合的交易。</li>';
      $('c-more').hidden = list.length <= shownMax;
      $('c-more').textContent = '顯示更多（還有 ' + (list.length - shownMax) + ' 筆）';
    }
    function setMark(id, mode) {
      var t = TX.filter(function (x) { return x.id === id; })[0]; if (!t) return;
      var prev = t.mark; t.mark = mode === 'clear' ? null : mode;
      recompute(); render(); renderLists();
      var fd = new FormData();
      fd.append('csrf', CSRF); fd.append('action', 'mark_tx'); fd.append('tx', id); fd.append('mode', mode); fd.append('ajax', '1');
      fetch('cashflow.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (!j.ok) throw new Error('fail'); })
        .catch(function () { t.mark = prev; recompute(); render(); renderLists(); alert('標記失敗，請重新整理頁面再試一次。'); });
    }

    function renderLists() {
    // ---- 一次性大額支出 ----
    $('c-one-cur').textContent = showCur === 'TWD' ? '台幣' : '日圓';
    $('c-one-in').value = Math.round(conv(reserve));
    $('c-one-note').textContent = '最近 ' + D.spend.months.length + ' 個月實際平均每月 ' + yen(oneAvg);
    $('c-one-help').textContent = '短期的高消費不放進日常支出，免得把每月的支出推高；但它們是真的會花掉的錢，所以另外預留。填 0 代表不預留，看純日常的現金流。哪些算一次性，可以在下面逐筆挑選，或用「分類規則設定」整批調整。';
    document.querySelectorAll('.cf-amt').forEach(function (e) { e.textContent = yen(+e.dataset.jpy); });
    renderTx();

    // ---- 收入清單 ----
    var incHtml = D.incomes.map(function (i) {
      var when = i.start && !i.active ? ym(i.start) + ' 起' : (i.end ? '到 ' + ym(i.end) : '');
      return '<li class="cf-row' + (i.active ? '' : ' cf-later') + '"><div class="cf-name">' + esc(i.name) +
        (i.estimate ? ' <span class="tag tag-warn">預估</span>' : '') + (when ? ' <span class="tag">' + esc(when) + '</span>' : '') +
        '<div class="muted small">' + esc(num(i.amount, i.cur)) + '／' + esc(i.freq) + '</div></div><strong>' + yen(i.monthly_jpy) + '</strong></li>';
    });
    if (divMonthly > 0) {
      var nDiv = D.holdings.filter(function (h) { return h.div_annual_jpy > 0; }).length;
      incHtml.push('<li class="cf-row"><div class="cf-name">配息 <span class="tag tag-warn">預估</span><div class="muted small">' + nDiv + ' 檔持股，過去 12 個月 ' + yen(divMonthly * 12) + '</div></div><strong>' + yen(divMonthly) + '</strong></li>');
    }
    incHtml.push('<li class="cf-row cf-total"><div class="cf-name">現在每月合計<div class="muted small">灰色的還沒開始，不算在現在，但推估圖會在開始月算進去</div></div><strong>' + yen(incNow) + '</strong></li>');
    $('c-income').innerHTML = D.incomes.length || divMonthly ? incHtml.join('') : '<li class="muted small">固定收支表還沒有收入列。</li>';

    // ---- 支出清單 ----
    var sp = [];
    var ms = D.spend.months.map(ym).join('、');
    sp.push('<li class="cf-row"><div class="cf-name">生活支出<div class="muted small">記帳表 ' + esc(ms || '—') + ' 平均（不含保費和一次性大額支出）</div></div><strong>' + (D.spend.living_jpy === null ? '—' : yen(living)) + '</strong></li>');
    sp.push('<li class="cf-row"><div class="cf-name">保費<div class="muted small">' + (D.spend.premium_from_sheet ? '固定收支表年保費 ÷ 12' : '交易表壽險扣款平均') + '</div></div><strong>' + yen(prem) + '</strong></li>');
    sp.push('<li class="cf-row"><div class="cf-name">一次性大額支出預留<div class="muted small">' + (Math.round(reserve) === Math.round(oneAvg) ? '最近 ' + D.spend.months.length + ' 個月的實際平均，' : '你設定的金額，') + '依下方規則歸類，明細在卡片裡</div></div><strong>' + yen(reserve) + '</strong></li>');
    if (D.use_terms) sp.push('<li class="cf-row"><div class="cf-name">貸款利息<div class="muted small">負債餘額 × 年利率 ÷ 12</div></div><strong>' + yen(interestNow) + '</strong></li>');
    D.sheet_loans.forEach(function (l) { sp.push('<li class="cf-row"><div class="cf-name">' + esc(l.name) + '<div class="muted small">固定收支表，整筆當支出</div></div><strong>' + yen(l.monthly_jpy) + '</strong></li>'); });
    sp.push('<li class="cf-row cf-total"><div class="cf-name">每月合計</div><strong>' + yen(outNow) + '</strong></li>');
    if (principalNow > 0) sp.push('<li class="cf-row cf-later"><div class="cf-name">另外還本金<div class="muted small">現金流出，但負債同樣減少，不影響淨值</div></div><strong>' + yen(principalNow) + '</strong></li>');
    $('c-spend').innerHTML = sp.join('');
    $('c-spend-note').textContent = '最近 ' + D.spend.months.length + ' 個完整月份';

    // ---- 持股 ----
    var pct = function (x) { return x === null || x === undefined ? '—' : (x * 100).toFixed(1) + '%'; };
    if (D.holdings.length) {
      $('c-hold').innerHTML = '<thead><tr><th class="sticky">帳戶</th><th class="num">市值</th><th class="num">年配息</th><th class="num">殖利率</th><th class="num">年增率</th></tr></thead><tbody>' +
        D.holdings.map(function (h) {
          return '<tr><td class="sticky">' + esc(h.name) + ' <span class="muted small">' + esc(h.symbol) + '</span></td><td class="num">' + yen(h.value_jpy) + '</td>' +
            '<td class="num">' + (h.div_annual_jpy === null ? '<span class="muted">' + (h.fetched ? '—' : '抓不到') + '</span>' : yen(h.div_annual_jpy)) + '</td>' +
            '<td class="num">' + pct(h.yield) + '</td>' +
            '<td class="num">' + (h.cagr === null || h.cagr === undefined ? '<span class="muted">' + (h.fetched ? '不足 3 年' : '抓不到') + '</span>' : pct(h.cagr) + '<div class="muted small">過去 ' + h.years + ' 年</div>') + '</td></tr>';
        }).join('') + '</tbody>';
    } else {
      $('c-hold').innerHTML = '<tbody><tr><td class="muted small">還沒有用代號＋股數記錄的帳戶。</td></tr></tbody>';
    }
    var hn = ['匯率 1 TWD ≈ ¥' + D.twd_jpy.toFixed(2) + '。資料每 7 天更新一次。'];
    if (D.unpriced.length) hn.push('這些投資帳戶沒有代號，不算配息，增值只在你填了假設年增率時才算：' + D.unpriced.map(function (u) { return u.name; }).join('、') + '。');
    $('c-hold-note').textContent = hn.join(' ');

    // ---- 負債 ----
    if (D.loans.length) {
      $('c-loan').innerHTML = D.loans.map(function (l) {
        var info = l.has_terms ? '年利率 ' + l.rate + '%，' + (l.interest_only ? '只繳利息' : '每月還 ' + num(l.payment, l.cur)) : '還沒設利率';
        var href = 'account.php?name=' + encodeURIComponent(l.name) + '&cur=' + encodeURIComponent(l.cur);
        return '<li class="cf-row"><div class="cf-name"><a href="' + href + '">' + esc(l.name) + '</a>' + (l.has_terms ? '' : ' <span class="tag tag-warn">未設定</span>') +
          '<div class="muted small">餘額 ' + esc(num(l.balance, l.cur)) + '，' + esc(info) + '</div></div><strong>' + (l.interest_jpy === null ? '—' : '利息 ' + yen(l.interest_jpy)) + '</strong></li>';
      }).join('');
    } else { $('c-loan-card').hidden = true; }

    if (D.warnings.length) { $('c-warn-card').hidden = false; $('c-warn').innerHTML = D.warnings.map(function (w) { return '<li>' + esc(w) + '</li>'; }).join(''); }
    }

    // ---- 控制 ----
    $('c-horizon').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      horizon = +b.dataset.h;
      this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
      render();
    });
    $('c-rate').addEventListener('input', function () {
      custom = this.value === '' || isNaN(+this.value) ? null : +this.value;
      try { localStorage.setItem('cf-rate', this.value); } catch (e) {}
      render();
    });
    $('c-cur').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      showCur = b.dataset.c === 'TWD' && D.twd_jpy > 0 ? 'TWD' : 'JPY';
      try { localStorage.setItem('cf-cur', showCur); } catch (er) {}
      syncCur(); render(); renderLists();
    });
    $('c-one-card').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-tx]'); if (b) setMark(b.dataset.tx, b.dataset.mode);
    });
    ['c-q', 'c-f-cat', 'c-f-state', 'c-f-sort'].forEach(function (id) {
      $(id).addEventListener(id === 'c-q' ? 'input' : 'change', function () { shownMax = 40; renderTx(); });
    });
    $('c-more').addEventListener('click', function () { shownMax += 40; renderTx(); });
    var cats = {}; TX.forEach(function (t) { cats[t.cat] = 1; });
    Object.keys(cats).sort().forEach(function (c) { var o = document.createElement('option'); o.value = c; o.textContent = c; $('c-f-cat').appendChild(o); });
    $('c-one-in').addEventListener('input', function () {
      var v = this.value === '' ? 0 : +this.value;
      if (isNaN(v) || v < 0) return;
      reserveCustom = true;
      reserve = showCur === 'TWD' ? v * D.twd_jpy : v;
      try { localStorage.setItem('cf-oneoff', String(reserve)); } catch (e) {}
      render();
      // 只更新支出清單，不重畫輸入框（避免打字時游標跳掉）
      var keep = $('c-one-in').value; renderLists(); $('c-one-in').value = keep;
    });
    $('c-one-reset').addEventListener('click', function () {
      reserveCustom = false;
      reserve = oneAvg;
      try { localStorage.removeItem('cf-oneoff'); } catch (e) {}
      render(); renderLists();
    });
    function syncCur() { $('c-cur').querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x.dataset.c === showCur); }); }
    syncCur(); render(); renderLists();
  })();
  </script>
<?php page_footer();
