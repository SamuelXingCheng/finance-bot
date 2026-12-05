<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/GeminiService.php';

$uid = require_login();
$assetService = new AssetService();

// ---- AI 整理（POST 後導回）----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ai') {
    check_csrf();
    $gemini = new GeminiService();
    $_SESSION['ai_text'] = $gemini->isConfigured()
        ? $gemini->analyzePortfolio($assetService->getNetWorthSummary($uid))
        : $gemini->configProblem();
    redirect('index.php#ai');
}

// ---- AI 說明淨值為什麼變動（POST 後導回）----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ai_change') {
    check_csrf();
    $why = in_array($_POST['why'] ?? '', ['1m', '6m', '1y'], true) ? $_POST['why'] : '6m';
    $gemini = new GeminiService();
    if (!$gemini->isConfigured()) {
        $text = $gemini->configProblem();
    } else {
        $b = $assetService->getChangeBreakdown($uid, $assetService->getAccounts($uid), $why);
        $text = $b['ok'] ? $gemini->analyzeChange($b, CHANGE_LABELS[$why], ACCOUNT_TYPES) : $b['reason'];
    }
    $_SESSION['ai_change'][$why] = $text;
    redirect('index.php?why=' . $why . '#why');
}

// ---- 讀資料 ----
// 1 月／6 月／1 年、類型／幣別都一次算好，切換時只在瀏覽器裡換，不重新載入頁面。
$t0 = microtime(true);
$range = in_array($_GET['range'] ?? '', ['1m', '6m', '1y'], true) ? $_GET['range'] : '1y';
$alloc = ($_GET['alloc'] ?? '') === 'currency' ? 'currency' : 'type';
$accounts = $assetService->getAccounts($uid);
$daily = $accounts ? $assetService->getAssetHistory($uid, '1y', true) : ['labels' => [], 'data' => []];

// 每日資料切成三種範圍：1 月顯示每天；6 月、1 年只取每月 1 號、15 號和頭尾
$series = [];
$dn = count($daily['labels']);
foreach (['1m' => '-1 month', '6m' => '-6 months', '1y' => '-1 year'] as $key => $mod) {
    $start = date('Y-m-d', strtotime($mod));
    $l = []; $d = [];
    foreach ($daily['labels'] as $i => $date) {
        if ($date < $start) continue;
        $keep = $key === '1m' || !$l || $i === $dn - 1 || in_array(substr($date, 8, 2), ['01', '15'], true);
        if ($keep) { $l[] = $date; $d[] = $daily['data'][$i]; }
    }
    $series[$key] = ['labels' => $l, 'data' => $d];
}
$hasTrend = max(array_map(fn($x) => count($x['labels']), $series)) >= 2;

// ---- 計算 ----
$assets = 0.0; $liabilities = 0.0;
foreach ($accounts as $a) {
    if ($a['type'] === 'Liability') $liabilities += $a['twd_value']; else $assets += $a['twd_value'];
}
$net = $assets - $liabilities;

// 淨值變動來源（三種期間都先算好，切換時只在瀏覽器裡換）
$why = in_array($_GET['why'] ?? '', ['1m', '6m', '1y'], true) ? $_GET['why'] : '6m';
$changes = [];
foreach (['1m', '6m', '1y'] as $k) $changes[$k] = $assetService->getChangeBreakdown($uid, $accounts, $k);
$aiChange = $_SESSION['ai_change'] ?? [];

function signed_twd(float $x): string { return ($x >= 0 ? '+' : '−') . 'NT$ ' . number_format(abs(round($x))); }
function signed_cls(float $x): string { return $x > 0 ? 'up' : ($x < 0 ? 'down' : 'muted'); }

// 與約 30 天前比較（用每日資料，找 30 天前或之前最近的一天）
$change = null;
if ($dn >= 2) {
    $target = date('Y-m-d', strtotime('-30 days'));
    $idx = 0;
    for ($i = 0; $i < $dn - 1; $i++) if ($daily['labels'][$i] <= $target) $idx = $i;
    $change = ['date' => $daily['labels'][$idx], 'diff' => $net - $daily['data'][$idx]];
}

// 配置（類型、幣別兩種都先算好）
$assetRows = array_filter($accounts, fn($a) => $a['type'] !== 'Liability');
$byType = [];
foreach (ACCOUNT_TYPES as $key => $name) {
    if ($key === 'Liability') continue;
    $v = array_sum(array_map(fn($a) => $a['twd_value'], array_filter($assetRows, fn($a) => (isset(ACCOUNT_TYPES[$a['type']]) ? $a['type'] : 'Investment') === $key)));
    $byType[] = ['name' => $name, 'cls' => 's-' . $key, 'value' => $v];
}
$by = [];
foreach ($assetRows as $a) $by[$a['currency_unit']] = ($by[$a['currency_unit']] ?? 0) + $a['twd_value'];
arsort($by);
$byCur = []; $i = 0; $other = 0;
foreach ($by as $cur => $v) {
    if (++$i <= 4) $byCur[] = ['name' => $cur, 'cls' => 's-c' . $i, 'value' => $v];
    else $other += $v;
}
if ($other > 0) $byCur[] = ['name' => '其他', 'cls' => 's-c5', 'value' => $other];
$allocSets = [];
foreach (['type' => $byType, 'currency' => $byCur] as $k => $items) {
    $items = array_values(array_filter($items, fn($x) => $x['value'] > 0));
    $allocSets[$k] = ['items' => $items, 'total' => array_sum(array_column($items, 'value')) ?: 1];
}

// 分組
$groups = [];
foreach (ACCOUNT_TYPES as $key => $name) {
    $items = array_values(array_filter($accounts, fn($a) => (isset(ACCOUNT_TYPES[$a['type']]) ? $a['type'] : 'Investment') === $key));
    if (!$items) continue;
    usort($items, fn($x, $y) => $y['twd_value'] <=> $x['twd_value']);
    $groups[] = ['key' => $key, 'name' => $name, 'items' => $items, 'total' => array_sum(array_column($items, 'twd_value'))];
}
$staleCount = count(array_filter($accounts, fn($a) => (days_since($a['last_updated_at']) ?? 999) > STALE_DAYS));
$aiText = $_SESSION['ai_text'] ?? '';

function qs(array $over): string {
    return 'index.php?' . http_build_query(array_merge(['range' => $_GET['range'] ?? '1y', 'alloc' => $_GET['alloc'] ?? 'type'], $over));
}

page_header('資產管理');

if (!$accounts): ?>
    <section class="card empty">
      <h2>還沒有帳戶</h2>
      <p class="muted">新增第一個帳戶後，就會看到淨值和資產配置。</p>
      <a class="btn btn-primary" href="account.php">＋ 新增帳戶</a>
    </section>
<?php page_footer(); exit; endif; ?>

    <section class="card hero">
      <div class="hero-label">淨值</div>
      <div class="hero-value"><?= twd($net) ?></div>
      <?php if ($change): ?>
      <div class="hero-change <?= $change['diff'] >= 0 ? 'up' : 'down' ?>">
        <?= $change['diff'] >= 0 ? '▲' : '▼' ?> <?= twd(abs($change['diff'])) ?>
        <span class="muted">與 <?= h($change['date']) ?> 相比</span>
      </div>
      <?php endif; ?>
      <div class="hero-sub">
        <div><span class="muted">總資產</span><strong><?= twd($assets) ?></strong></div>
        <div><span class="muted">總負債</span><strong><?= twd($liabilities) ?></strong></div>
      </div>
      <?php if ($staleCount): ?>
      <p class="stale-note">有 <?= $staleCount ?> 個帳戶超過 <?= STALE_DAYS ?> 天沒更新，淨值可能不準。<br><a href="update.php">一次更新 ›</a></p>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-head">
        <h3>淨值趨勢</h3>
        <nav class="seg">
          <?php foreach (['1m' => '1 月', '6m' => '6 月', '1y' => '1 年'] as $k => $label): ?>
          <a href="<?= h(qs(['range' => $k])) ?>" data-range="<?= $k ?>" class="<?= $range === $k ? 'active' : '' ?>"><?= $label ?></a>
          <?php endforeach; ?>
        </nav>
      </div>
      <?php if ($hasTrend): ?>
      <div class="chart-box"><canvas id="trend" role="img" aria-label="淨值趨勢折線圖"></canvas></div>
      <?php else: ?>
      <p class="muted small">快照累積到兩筆以上才會畫出趨勢。</p>
      <?php endif; ?>
    </section>

    <section class="card" id="why">
      <div class="card-head">
        <h3>變動原因</h3>
        <nav class="seg">
          <?php foreach (CHANGE_LABELS as $k => $label): ?>
          <a href="index.php?why=<?= $k ?>#why" data-why="<?= $k ?>" class="<?= $why === $k ? 'active' : '' ?>"><?= ['1m' => '1 月', '6m' => '6 月', '1y' => '1 年'][$k] ?></a>
          <?php endforeach; ?>
        </nav>
      </div>
      <?php foreach ($changes as $k => $b): ?>
      <div class="why-set" data-why-set="<?= $k ?>"<?= $why === $k ? '' : ' hidden' ?>>
        <?php if (!$b['ok']): ?>
        <p class="muted small"><?= h($b['reason']) ?></p>
        <?php else: ?>
        <div class="why-total">
          <span class="muted"><?= h($b['start_date']) ?> → 今天</span>
          <strong class="<?= signed_cls($b['net_change']) ?>"><?= signed_twd($b['net_change']) ?></strong>
        </div>
        <?php if ($b['shortened']): ?>
        <p class="muted small">歷史資料從 <?= h($b['first_date']) ?> 才開始，所以比較區間比「<?= h(CHANGE_LABELS[$k]) ?>」短。</p>
        <?php endif; ?>
        <?php $maxDelta = max(1.0, ...array_values(array_map(fn($v) => abs($v['delta']), $b['by_type']))); ?>
        <div class="dv" role="list" aria-label="各類型對淨值的影響">
          <?php foreach ($b['by_type'] as $t => $v): if (abs($v['delta']) < 1) continue;
            $pct = round(abs($v['delta']) / $maxDelta * 50, 1);
            $tip = (ACCOUNT_TYPES[$t] ?? $t) . '：' . twd($v['start']) . ' → ' . twd($v['end']) . '（' . signed_twd($v['delta']) . '）'; ?>
          <div class="dv-row" role="listitem" title="<?= h($tip) ?>" tabindex="0" aria-label="<?= h($tip) ?>">
            <div class="dv-name"><span class="swatch s-<?= h($t) ?>"></span><?= h(ACCOUNT_TYPES[$t] ?? $t) ?>
              <div class="muted small dv-range"><?= twd($v['start']) ?> → <?= twd($v['end']) ?></div></div>
            <div class="dv-track"><span class="dv-bar <?= $v['delta'] > 0 ? 'pos' : 'neg' ?>" style="width: <?= $pct ?>%"></span></div>
            <strong class="dv-val <?= signed_cls($v['delta']) ?>"><?= signed_twd($v['delta']) ?></strong>
          </div>
          <?php endforeach; ?>
        </div>
        <?php if ($b['movers']): ?>
        <div class="why-sub">變動最大的帳戶</div>
        <ul class="why-list">
          <?php foreach ($b['movers'] as $m): ?>
          <li>
            <span class="why-name"><?= h($m['name']) ?><?= $m['is_new'] ? ' <span class="tag">新增</span>' : '' ?></span>
            <strong class="<?= signed_cls($m['delta']) ?>"><?= signed_twd($m['delta']) ?></strong>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <p class="muted small">負債減少會讓淨值上升。股票用市值計算，無法分辨是股價漲跌還是買賣股數；匯率本身的變動不計入。</p>
        <?php if (!empty($aiChange[$k])): ?>
        <p class="ai-text why-ai"><?= h($aiChange[$k]) ?></p>
        <?php endif; ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="ai_change"><input type="hidden" name="why" value="<?= $k ?>">
          <button class="btn btn-ghost btn-sm" onclick="this.textContent='分析中…'"><?= !empty($aiChange[$k]) ? '重新用 AI 說明' : '用 AI 說明原因' ?></button>
        </form>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </section>

    <section class="card">
      <div class="card-head">
        <h3>資產配置</h3>
        <nav class="seg">
          <a href="<?= h(qs(['alloc' => 'type'])) ?>" data-alloc="type" class="<?= $alloc === 'type' ? 'active' : '' ?>">類型</a>
          <a href="<?= h(qs(['alloc' => 'currency'])) ?>" data-alloc="currency" class="<?= $alloc === 'currency' ? 'active' : '' ?>">幣別</a>
        </nav>
      </div>
      <?php foreach ($allocSets as $setKey => $set): ?>
      <div class="alloc-set" data-alloc-set="<?= $setKey ?>"<?= $alloc === $setKey ? '' : ' hidden' ?>>
        <div class="stack">
          <?php foreach ($set['items'] as $it): ?>
          <div class="stack-seg <?= h($it['cls']) ?>" style="flex-grow: <?= round($it['value']) ?>" title="<?= h($it['name'] . '：' . twd($it['value'])) ?>"></div>
          <?php endforeach; ?>
        </div>
        <ul class="legend">
          <?php foreach ($set['items'] as $it): ?>
          <li>
            <span class="swatch <?= h($it['cls']) ?>"></span>
            <span><?= h($it['name']) ?></span>
            <span class="legend-pct"><?= number_format($it['value'] / $set['total'] * 100, 1) ?>%</span>
            <span class="legend-val"><?= twd($it['value']) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </section>

    <section class="card">
      <div class="card-head">
        <h3>帳戶</h3>
        <div class="btn-row">
          <a class="btn btn-ghost btn-sm" href="update.php">一次更新</a>
          <a class="btn btn-primary btn-sm" href="account.php">＋ 新增</a>
        </div>
      </div>
      <?php foreach ($groups as $g): ?>
      <div class="group">
        <div class="group-head">
          <span><span class="swatch s-<?= h($g['key']) ?>"></span><?= h($g['name']) ?></span>
          <span class="muted"><?= twd($g['total']) ?></span>
        </div>
        <?php foreach ($g['items'] as $a):
          $d = days_since($a['last_updated_at']);
          $stale = ($d ?? 999) > STALE_DAYS; ?>
        <a class="acct" href="account.php?<?= h(http_build_query(['name' => $a['name'], 'cur' => $a['currency_unit']])) ?>">
          <div class="acct-main">
            <div class="acct-name"><?= h($a['name']) ?></div>
            <div class="acct-meta">
              <span class="tag"><?= h($a['currency_unit']) ?></span>
              <?php if ($a['holding']): ?><span class="muted"><?= h($a['symbol']) ?> · <?= rtrim(rtrim(number_format($a['quantity'], 4), '0'), '.') ?> 股</span><?php endif; ?>
              <span class="<?= $stale ? 'stale' : 'muted' ?>"><?= $d === null ? '未更新' : ($d <= 0 ? '今天更新' : $d . ' 天前更新') ?></span>
            </div>
          </div>
          <div class="acct-amt">
            <div class="acct-orig <?= $a['type'] === 'Liability' ? 'neg' : '' ?>"><?= $a['type'] === 'Liability' ? '−' : '' ?><?= amount($a['balance'], $a['currency_unit']) ?></div>
            <?php if ($a['currency_unit'] !== 'TWD'): ?><div class="muted small">≈ <?= twd($a['twd_value']) ?></div><?php endif; ?>
          </div>
          <span class="chev" aria-hidden="true">›</span>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </section>

    <section class="card" id="ai">
      <div class="card-head">
        <h3>AI 資產整理</h3>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="ai">
          <button class="btn btn-ghost btn-sm" onclick="this.textContent='分析中…'"><?= $aiText ? '重新產生' : '產生' ?></button>
        </form>
      </div>
      <?php if ($aiText): ?>
      <p class="ai-text"><?= h($aiText) ?></p>
      <?php else: ?>
      <p class="muted small">根據目前的資產負債產生一段整理，需要在 .env 設定 GEMINI_API_KEY。</p>
      <?php endif; ?>
    </section>

<p class="muted small gen-time">頁面產生 <?= number_format(microtime(true) - $t0, 2) ?> 秒</p>
  <script>
  // 切換按鈕：只換畫面，不重新載入；網址同步更新，重新整理後維持同一個選擇
  (function () {
    function setParam(k, val) {
      try { var u = new URL(location.href); u.searchParams.set(k, val); history.replaceState(null, '', u); } catch (e) {}
    }
    function activate(a) {
      a.parentNode.querySelectorAll('a').forEach(function (x) { x.classList.toggle('active', x === a); });
    }
    document.querySelectorAll('[data-alloc]').forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        activate(a);
        document.querySelectorAll('[data-alloc-set]').forEach(function (s) { s.hidden = s.dataset.allocSet !== a.dataset.alloc; });
        setParam('alloc', a.dataset.alloc);
      });
    });
    document.querySelectorAll('[data-why]').forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        activate(a);
        document.querySelectorAll('[data-why-set]').forEach(function (s) { s.hidden = s.dataset.whySet !== a.dataset.why; });
        setParam('why', a.dataset.why);
      });
    });
    document.querySelectorAll('[data-range]').forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        activate(a);
        if (window.setTrendRange) window.setTrendRange(a.dataset.range);
        setParam('range', a.dataset.range);
      });
    });
  })();
  </script>
<?php if ($hasTrend): ?>
  <script src="assets/vendor/chart.umd.min.js"></script>
  <script>
  (function () {
    var series = <?= json_encode($series) ?>;
    var cur = series[<?= json_encode($range) ?>];
    var css = getComputedStyle(document.documentElement);
    var v = function (n) { return css.getPropertyValue(n).trim(); };
    var fmt = function (x) { return 'NT$ ' + Math.round(x).toLocaleString('zh-TW'); };
    var chart = new Chart(document.getElementById('trend'), {
      type: 'line',
      data: { labels: cur.labels, datasets: [{ data: cur.data, borderColor: v('--series-Cash'), borderWidth: 2, pointRadius: 0, pointHoverRadius: 5,
        pointHoverBackgroundColor: v('--series-Cash'), pointHoverBorderColor: v('--surface'), pointHoverBorderWidth: 2, tension: 0.25 }] },
      options: {
        responsive: true, maintainAspectRatio: false, animation: { duration: 250 },
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { display: false }, tooltip: { displayColors: false, callbacks: { label: function (c) { return fmt(c.raw); } } } },
        scales: {
          x: { grid: { display: false }, ticks: { color: v('--text-secondary'), maxTicksLimit: 5, maxRotation: 0 } },
          y: { grid: { color: v('--grid') }, border: { display: false },
               ticks: { color: v('--text-secondary'), maxTicksLimit: 5, callback: function (x) { return x >= 10000 ? Math.round(x / 10000).toLocaleString('zh-TW') + ' 萬' : x; } } }
        }
      }
    });
    window.setTrendRange = function (k) {
      var s = series[k]; if (!s) return;
      chart.data.labels = s.labels; chart.data.datasets[0].data = s.data; chart.update();
    };
  })();
  </script>
<?php endif;
page_footer();
