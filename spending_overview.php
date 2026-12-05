<?php
// spending_overview.php — 消費總覽：跨月份統計、和日本 4 人家庭比較、AI 問答
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/SpendingService.php';
require_once __DIR__ . '/src/SpendingStats.php';
require_once __DIR__ . '/src/GeminiService.php';

$uid = require_login();
$svc = new SpendingService();
$t0 = microtime(true);
$data = $svc->isConfigured() ? $svc->get() : ['rows' => [], 'items' => [], 'age' => null, 'error' => null];
$stats = new SpendingStats($data['rows'], $data['items'], null, $data['fixed'], $data['rates']);
$payload = $data['rows'] ? [
    'modes' => ['n' => $stats->build(false), 'd' => $stats->build(true), 'p' => $stats->build(false, true), 'dp' => $stats->build(true, true)],
    'projects' => $stats->projects(),
    'premiums' => $stats->premiums(),
] : null;
$hh = $stats->household();
$aiReady = (new GeminiService())->isConfigured();
$chat = $_SESSION['spend_chat'] ?? [];

const OV_COLORS = [
    '餐飲' => '#338ced', '生活用品' => '#e76624', '住房' => '#00a888', '交通' => '#d28e05',
    '醫療保險' => '#e24d8b', '治裝' => '#0aac23', '通訊與訂閱' => '#9887ef', '學業與研究' => '#b0a46b',
    '社交與娛樂' => '#4cb8c4', '稅金與規費' => '#c96bd6', '其他' => '#8f8a82',
];

page_header('消費總覽'); ?>
    <nav class="subtabs"><a href="spending_overview.php" class="active">總覽</a><a href="spending.php">每月</a></nav>
<?php if (!$svc->isConfigured()): ?>
    <section class="card empty"><h2>還沒連上記帳表</h2><p class="muted">照 README「記帳表連線」的步驟設定後就會出現。</p></section>
<?php page_footer(); exit; endif;
if ($data['error']): ?>
    <div class="flash error"><?= h($data['error']) ?></div>
<?php endif;
if (!$payload): ?>
    <section class="card empty"><h2>還沒有資料</h2><p class="muted">記帳表裡沒有計入統計的交易。</p></section>
<?php page_footer(); exit; endif; ?>

    <section class="card hero">
      <div class="hero-label" id="o-label">每月平均支出</div>
      <div class="hero-value" id="o-mean">—</div>
      <div class="muted small" id="o-basis"></div>
      <div class="hero-sub">
        <div><span class="muted">中位數</span><strong id="o-median">—</strong></div>
        <div><span class="muted">標準差</span><strong id="o-sd">—</strong></div>
        <div><span class="muted">最高／最低月</span><strong id="o-range">—</strong></div>
      </div>
      <label class="toggle"><input type="checkbox" id="daily"> 只看日常開銷 <span class="muted small">（不含房租、機票、旅行、保費）</span></label>
      <label class="toggle"><input type="checkbox" id="noproj"> 不含專案支出 <span class="muted small">（把記帳表「專案」欄有填的交易分出去）</span></label>
    </section>

    <section class="card">
      <div class="card-head"><h3>每月總額</h3><span class="muted small">虛線是完整月份的平均</span></div>
      <div class="chart-box"><canvas id="o-chart" role="img" aria-label="每月總支出長條圖與平均線"></canvas></div>
    </section>

    <section class="card">
      <div class="card-head"><h3>各分類逐月</h3><span class="muted small">點分類看子分類</span></div>
      <div class="ov-scroll"><table class="ov-table" id="o-table"></table></div>
      <p class="muted small ov-foot">平均、中位數、標準差只用完整月份計算。<span class="cell-hi">紅字</span>＝比平常高（超過平均＋半個標準差），<span class="cell-lo">綠字</span>＝比平常低。波動＝標準差÷平均，越大代表每月差越多。</p>
    </section>

    <section class="card">
      <div class="card-head"><h3>專案</h3><span class="muted small">記帳表「專案」欄，不受上面開關影響</span></div>
      <ul class="proj-list" id="o-proj"></ul>
      <p class="muted small ov-foot">專案是另一種標籤，不改變分類：專案裡的支出仍然算在上面的分類和總額裡，只是可以單獨看。要新增專案，在記帳表「交易」分頁最右邊的「專案」欄填名稱，同一個專案用同一個名字，再按「更新記帳表資料」。</p>
    </section>

    <section class="card" id="prem-card">
      <div class="card-head"><h3>保費</h3><span class="muted small">記帳表「固定收支」的年保費</span></div>
      <div class="hero-sub" id="o-prem-sum"></div>
      <ul class="rank" id="o-prem"></ul>
      <p class="muted small ov-foot" id="o-prem-note"></p>
    </section>

    <section class="card">
      <div class="card-head"><h3>和日本 4 人家庭比</h3><span class="muted small">家計調查 <?= SpendingStats::SURVEY_YEAR ?> 年平均</span></div>
      <div class="hero-sub" id="o-cmp-sum"></div>
      <ul class="cmp-list" id="o-cmp"></ul>
      <ul class="legend cmp-legend"><li><span class="swatch" style="background:var(--accent)"></span><span>我們（完整月份平均）</span></li><li><span class="swatch" style="background:#8f8a82"></span><span>日本 4 人家庭平均</span></li></ul>
      <div class="muted small ov-foot">
        <p>比較基準：總務省統計局「家計調查」家計收支編，二人以上世帶中世帶人數 4 人的家庭，<?= SpendingStats::SURVEY_YEAR ?> 年每月平均（全國）。我們家是大人 <?= (int)$hh['adults'] ?> 人、小孩 <?= (int)$hh['kids'] ?> 人<?= $hh['ages'] ? '（' . h(implode('、', $hh['ages'])) . '）' : '' ?>。</p>
        <p>要注意：家計調查只公布平均數，沒有各項的中位數。「居住」平均很低，是因為大多數家庭住自有房屋、不付房租（房貸不算消費支出）。調查裡的小孩年齡不一，教育費多半來自學齡兒童。保費和稅在家計調查不算消費支出，所以這裡也不列入（每月約 <span id="o-excl">—</span>）。我們只有幾個月的資料，季節性支出可能還沒出現。</p>
        <p><a href="https://www.stat.go.jp/data/kakei/" target="_blank" rel="noopener">家計調查（總務省統計局）</a></p>
      </div>
    </section>

    <section class="card" id="ai">
      <div class="card-head"><h3>問 AI</h3><button class="btn btn-ghost btn-sm" id="ai-refresh" type="button">更新記帳表資料</button></div>
      <?php if (!$aiReady): ?>
      <p class="muted small">要用 AI，請在 .env 設定 GEMINI_API_KEY。</p>
      <?php endif; ?>
      <div class="chips" id="ai-chips">
        <button type="button" class="chip">這幾個月哪一類花最多？有變多嗎？</button>
        <button type="button" class="chip">跟日本 4 人家庭比，哪裡特別高或特別低？</button>
        <button type="button" class="chip">有哪些地方可以省？</button>
        <button type="button" class="chip">育兒每月大概花多少？</button>
      </div>
      <div class="chat" id="ai-log">
        <?php foreach ($chat as $t): ?>
        <div class="msg <?= $t['role'] === 'model' ? 'bot' : 'me' ?>" data-md="<?= $t['role'] === 'model' ? '1' : '' ?>"><?= h($t['text']) ?></div>
        <?php endforeach; ?>
      </div>
      <form id="ai-form" class="ai-form">
        <textarea id="ai-q" class="input" rows="2" maxlength="1000" placeholder="例如：11 月為什麼比 10 月多？" aria-label="問題"<?= $aiReady ? '' : ' disabled' ?>></textarea>
        <div class="ai-actions">
          <button type="button" class="btn-link" id="ai-clear"<?= $chat ? '' : ' hidden' ?>>清除對話</button>
          <button class="btn btn-primary btn-sm" id="ai-send"<?= $aiReady ? '' : ' disabled' ?>>送出</button>
        </div>
      </form>
      <p class="muted small">AI 只看到程式算好的統計（每月、分類、店家、品項前幾名），不會看到卡號。AI 不能改記帳表；在記帳表改完後按「更新記帳表資料」，再問就是新的數字。回答僅供參考。</p>
    </section>

    <section class="sync-note muted small">
      <?php $age = $data['age']; ?>
      記帳表資料<?= $age === null ? '尚未更新' : ($age < 60 ? '剛剛更新' : ($age < 3600 ? floor($age / 60) . ' 分鐘前更新' : ($age < 86400 ? floor($age / 3600) . ' 小時前更新' : floor($age / 86400) . ' 天前更新'))) ?>
      <div>頁面產生 <?= number_format(microtime(true) - $t0, 2) ?> 秒</div>
    </section>

  <script src="assets/vendor/chart.umd.min.js"></script>
  <script>
  (function () {
    var D = <?= json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var COLORS = <?= json_encode(OV_COLORS, JSON_UNESCAPED_UNICODE) ?>;
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var color = function (c) { return COLORS[c] || '#8f8a82'; };
    var yen = function (x) { return '¥' + Math.round(x).toLocaleString('ja-JP'); };
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; };
    var $ = function (id) { return document.getElementById(id); };
    var mLabel = function (m) { return +m.slice(5) + '月'; };
    var params = new URLSearchParams(location.search);
    var flags = { d: params.get('d') === '1', p: params.get('p') === '1' };
    var modeKey = function () { return (flags.d ? 'd' : '') + (flags.p ? 'p' : '') || 'n'; };
    var openProj = {};
    var openCat = {};

    var css = getComputedStyle(document.documentElement);
    var v = function (n) { return css.getPropertyValue(n).trim(); };
    var chart = new Chart($('o-chart'), {
      type: 'bar',
      data: { labels: [], datasets: [] },
      options: {
        responsive: true, maintainAspectRatio: false, animation: { duration: 200 },
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return c.dataset.label + '  ' + yen(c.raw); } } } },
        scales: {
          x: { grid: { display: false }, ticks: { color: v('--text-secondary') } },
          y: { grid: { color: v('--grid') }, border: { display: false }, beginAtZero: true,
               ticks: { color: v('--text-secondary'), maxTicksLimit: 5, callback: function (x) { return x >= 10000 ? (x / 10000) + ' 萬' : x; } } }
        }
      }
    });

    function spark(vals) {
      var w = 64, h = 20, mx = Math.max.apply(null, vals), mn = Math.min.apply(null, vals.concat([0]));
      if (vals.length < 2 || mx === mn) return '';
      var pts = vals.map(function (x, i) { return (i / (vals.length - 1) * (w - 4) + 2).toFixed(1) + ',' + (h - 2 - (x - mn) / (mx - mn) * (h - 4)).toFixed(1); });
      return '<svg class="spark" viewBox="0 0 ' + w + ' ' + h + '" width="' + w + '" height="' + h + '" aria-hidden="true"><polyline points="' + pts.join(' ') + '" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>';
    }

    function cell(x, st, isFull) {
      var cls = '';
      if (isFull && st.n > 1 && st.sd > 0) { if (x > st.mean + st.sd / 2) cls = 'cell-hi'; else if (x < st.mean - st.sd / 2) cls = 'cell-lo'; }
      if (!isFull) cls = 'cell-part';
      return '<td class="num ' + cls + '">' + (x ? yen(x) : '<span class="muted">—</span>') + '</td>';
    }

    function render() {
      var d = D.modes[modeKey()], st = d.total.stat, full = d.full;
      $('o-label').textContent = (flags.d ? '每月平均日常開銷' : '每月平均支出') + (flags.p ? '（不含專案）' : '');
      $('o-mean').textContent = st.n ? yen(st.mean) : '—';
      var partial = d.months.filter(function (m) { return full.indexOf(m) < 0; });
      $('o-basis').textContent = full.length ? '依 ' + full.length + ' 個完整月份（' + full.map(mLabel).join('、') + '）計算' + (partial.length ? '；' + partial.map(mLabel).join('、') + '還沒結束或資料不完整，不列入' : '') : '還沒有完整的月份';
      $('o-median').textContent = st.n ? yen(st.median) : '—';
      $('o-sd').textContent = st.n > 1 ? yen(st.sd) : '—';
      if (st.n) {
        var hi = full[0], lo = full[0];
        full.forEach(function (m) { if (d.total.m[m] > d.total.m[hi]) hi = m; if (d.total.m[m] < d.total.m[lo]) lo = m; });
        $('o-range').textContent = mLabel(hi) + ' ' + yen(d.total.m[hi]) + '／' + mLabel(lo) + ' ' + yen(d.total.m[lo]);
      } else { $('o-range').textContent = '—'; }

      // 每月總額＋平均線
      chart.data.labels = d.months.map(mLabel);
      chart.data.datasets = [
        { type: 'bar', label: '總額', data: d.months.map(function (m) { return d.total.m[m]; }),
          backgroundColor: d.months.map(function (m) { return full.indexOf(m) >= 0 ? v('--accent') : v('--accent') + '59'; }), borderRadius: 4, maxBarThickness: 40, order: 2 },
        { type: 'line', label: '平均', data: d.months.map(function () { return st.mean; }), borderColor: v('--text-secondary'), borderDash: [5, 4], borderWidth: 2, pointRadius: 0, order: 1 }
      ];
      chart.update();

      // 分類逐月表
      var head = '<thead><tr><th class="sticky">分類</th>' + d.months.map(function (m) { return '<th class="num' + (full.indexOf(m) < 0 ? ' cell-part' : '') + '">' + mLabel(m) + (full.indexOf(m) < 0 ? '*' : '') + '</th>'; }).join('') +
        '<th class="num">平均</th><th class="num">中位數</th><th class="num">標準差</th><th class="num">波動</th><th>趨勢</th></tr></thead>';
      var row = function (o, isSub) {
        var s = o.stat, vals = d.months.map(function (m) { return o.m[m] || 0; });
        var trend = s.n > 1 && s.mean > 0 ? (Math.abs(s.slope) / s.mean < 0.05 ? '<span class="muted">持平</span>' : (s.slope > 0 ? '<span class="delta more">▲ ' : '<span class="delta less">▼ ') + yen(Math.abs(s.slope)) + '/月</span>') : '<span class="muted">—</span>';
        var name = isSub ? '<span class="sub-name">' + esc(o.name.split('／').slice(1).join('／')) + '</span>' :
          '<button type="button" class="cat-btn" data-cat="' + esc(o.name) + '" aria-expanded="' + !!openCat[o.name] + '"><span class="swatch" style="background:' + color(o.name) + '"></span>' + esc(o.name) + '</button>';
        return '<tr class="' + (isSub ? 'sub-row' : 'cat-row') + '"><td class="sticky">' + name + '</td>' +
          d.months.map(function (m) { return cell(o.m[m] || 0, s, full.indexOf(m) >= 0); }).join('') +
          '<td class="num strong">' + yen(s.mean) + '</td><td class="num">' + yen(s.median) + '</td><td class="num">' + (s.n > 1 ? yen(s.sd) : '—') + '</td>' +
          '<td class="num">' + (s.cv === null ? '—' : (s.cv * 100).toFixed(0) + '%') + '</td><td class="trend">' + spark(vals) + trend + '</td></tr>';
      };
      var body = d.cats.map(function (c) {
        var html = row(c, false);
        if (openCat[c.name]) html += d.subs.filter(function (s) { return s.cat === c.name; }).map(function (s) { return row(s, true); }).join('');
        return html;
      }).join('');
      var tot = '<tr class="total-row"><td class="sticky">合計</td>' + d.months.map(function (m) { return cell(d.total.m[m], st, full.indexOf(m) >= 0); }).join('') +
        '<td class="num strong">' + yen(st.mean) + '</td><td class="num">' + yen(st.median) + '</td><td class="num">' + (st.n > 1 ? yen(st.sd) : '—') + '</td><td class="num">' + (st.cv === null ? '—' : (st.cv * 100).toFixed(0) + '%') + '</td><td class="trend">' + spark(d.months.map(function (m) { return d.total.m[m]; })) + '</td></tr>';
      $('o-table').innerHTML = head + '<tbody>' + body + tot + '</tbody>';

      // 和日本 4 人家庭比
      var sv = d.survey, mx = Math.max.apply(null, sv.rows.map(function (r) { return Math.max(r.mine, r.avg); })) || 1;
      var diff = sv.mine - sv.avg;
      $('o-cmp-sum').innerHTML = '<div><span class="muted">我們每月</span><strong>' + yen(sv.mine) + '</strong></div><div><span class="muted">日本 4 人家庭</span><strong>' + yen(sv.avg) + '</strong></div>' +
        '<div><span class="muted">差距</span><strong class="delta ' + (diff > 0 ? 'more' : 'less') + '">' + (diff > 0 ? '+' : '−') + yen(Math.abs(diff)) + '（' + (diff > 0 ? '+' : '−') + Math.abs(diff / sv.avg * 100).toFixed(0) + '%）</strong></div>';
      $('o-excl').textContent = yen(sv.excluded);
      $('o-cmp').innerHTML = sv.rows.slice().sort(function (a, b) { return (b.mine - b.avg) - (a.mine - a.avg); }).map(function (r) {
        var dd = r.mine - r.avg, pct = r.avg ? dd / r.avg * 100 : 0;
        return '<li><div class="rank-row"><span class="rank-name">' + esc(r.name) + '</span><span class="muted small">' + yen(r.mine) + ' vs ' + yen(r.avg) + '</span>' +
          '<strong class="delta ' + (dd > 0 ? 'more' : 'less') + '">' + (dd > 0 ? '+' : '−') + Math.abs(pct).toFixed(0) + '%</strong></div>' +
          '<div class="cmp-bars"><span class="cmp-me" style="width:' + (r.mine / mx * 100).toFixed(1) + '%"></span><span class="cmp-jp" style="width:' + (r.avg / mx * 100).toFixed(1) + '%"></span></div></li>';
      }).join('');
    }

    $('o-table').addEventListener('click', function (e) {
      var b = e.target.closest('.cat-btn'); if (!b) return;
      openCat[b.dataset.cat] = !openCat[b.dataset.cat]; render();
    });
    [['daily', 'd'], ['noproj', 'p']].forEach(function (x) {
      var box = $(x[0]);
      box.checked = flags[x[1]];
      box.addEventListener('change', function () {
        flags[x[1]] = box.checked;
        try { var u = new URL(location.href); box.checked ? u.searchParams.set(x[1], '1') : u.searchParams.delete(x[1]); history.replaceState(null, '', u); } catch (e) {}
        render();
      });
    });

    // ---- 專案 ----
    function renderProjects() {
      var P = D.projects, el = $('o-proj');
      if (!P.list.length) { el.innerHTML = '<li class="muted small">還沒有專案。在記帳表「交易」分頁的「專案」欄填名稱就會出現。</li>'; return; }
      var mx = P.list[0].total || 1;
      el.innerHTML = P.list.map(function (o) {
        var cats = Object.keys(o.cats);
        var meta = (o.ongoing
          ? o.n + ' 筆・' + o.first.slice(0, 7).replace('-', '/') + ' 起・' + (o.avg_month !== null ? '完整月份平均每月 ' + yen(o.avg_month) : '')
          : o.n + ' 筆・' + o.first.slice(5).replace('-', '/') + (o.last !== o.first ? '–' + o.last.slice(5).replace('-', '/') : '')) + '・占全部支出 ' + (o.share * 100).toFixed(1) + '%';
        var isOpen = !!openProj[o.name];
        var bars = o.ongoing ? '<div class="proj-months">' + D.modes.n.months.map(function (m) {
          var v = o.months[m] || 0, mm = Math.max.apply(null, Object.keys(o.months).map(function (k) { return o.months[k]; })) || 1;
          return '<div class="km" title="' + esc(m + '：' + yen(v)) + '"><div class="km-bar"><span style="height:' + (v / mm * 100).toFixed(1) + '%"></span></div><div class="km-v">' + (v >= 10000 ? (v / 10000).toFixed(1) + '萬' : Math.round(v).toLocaleString('ja-JP')) + '</div><div class="muted small">' + (+m.slice(5)) + '月</div></div>';
        }).join('') + '</div>' : '';
        return '<li class="proj"><button type="button" class="proj-head" data-proj="' + esc(o.name) + '" aria-expanded="' + isOpen + '"><span class="rank-name"><strong>' + esc(o.name) + '</strong></span><strong>' + yen(o.total) + '</strong></button>' +
          '<div class="muted small">' + meta + '</div>' +
          '<div class="stack proj-stack">' + cats.map(function (c) { return '<div class="stack-seg" style="flex-grow:' + Math.max(o.cats[c], 0) + ';background:' + color(c) + '" title="' + esc(c + '：' + yen(o.cats[c])) + '"></div>'; }).join('') + '</div>' +
          '<div class="muted small">' + cats.map(function (c) { return esc(c) + ' ' + yen(o.cats[c]); }).join('・') + '</div>' + bars +
          (isOpen ? '<ul class="tx-items proj-tx">' + o.tx.map(function (t) { return '<li><span class="ti-name"><span class="muted small">' + esc(t[0].slice(5).replace('-', '/')) + '</span> ' + esc(t[1]) + '<span class="muted small ti-sub">' + esc(t[2]) + '</span></span><span class="ti-amt">' + yen(t[3]) + '</span></li>'; }).join('') + '</ul>' : '') + '</li>';
      }).join('');
    }
    // ---- 保費 ----
    function renderPremiums() {
      var P = D.premiums, card = $('prem-card');
      if (!P.people.length) {
        $('o-prem-sum').innerHTML = ''; $('o-prem').innerHTML = '<li class="muted small">還沒有保費資料。在記帳表「固定收支」新增子分類是「壽險」、頻率是「每年」或「每月」的列就會出現；如果已經有，請重貼並部署新版 Apps Script（scripts/sheets_export.gs）。</li>';
        $('o-prem-note').textContent = ''; return;
      }
      $('o-prem-sum').innerHTML = '<div><span class="muted">全家每月</span><strong>' + yen(P.monthly_jpy) + '</strong></div><div><span class="muted">全家每年</span><strong>' + yen(P.annual_jpy) + '</strong></div><div><span class="muted">保單</span><strong>' + P.n_policies + ' 張（繳費中 ' + P.n_paying + '）</strong></div>';
      var mx = Math.max.apply(null, P.people.map(function (p) { return p.annual_jpy; })) || 1;
      $('o-prem').innerHTML = P.people.slice().sort(function (a, b) { return b.annual_jpy - a.annual_jpy; }).map(function (p) {
        var pols = p.policies.slice().sort(function (a, b) { return b.annual - a.annual; }).map(function (x) {
          var label = esc((x.vendor ? x.vendor + ' ' : '') + (x.name || ''));
          return '<li><span class="ti-name">' + label + (x.code ? '<span class="muted small ti-sub">' + esc(x.code) + '</span>' : '') + '</span><span class="ti-amt">' +
            (x.paid_up ? '<span class="tag">已繳清</span>' : Math.round(x.annual).toLocaleString('ja-JP') + ' ' + esc(x.cur)) + '</span></li>';
        }).join('');
        return '<li><div class="rank-row"><span class="rank-name"><strong>' + esc(p.name) + '</strong></span><span class="muted small">每年 ' + Math.round(p.annual).toLocaleString('ja-JP') + ' ' + esc(p.cur) + '・每月約 ' + yen(p.monthly_jpy) + '</span><strong>' + yen(p.annual_jpy) + '</strong></div>' +
          '<div class="rank-bar"><span style="width:' + (p.annual_jpy / mx * 100).toFixed(1) + '%"></span></div>' +
          (p.policies.length && p.policies[0].name ? '<ul class="tx-items prem-pol">' + pols + '</ul>' : '') + '</li>';
      }).join('');
      var note = '換算成日圓用 ' + esc(P.rate_month || '') + ' 的匯率。';
      if (P.missing.length) note += ' 找不到 ' + P.missing.map(esc).join('、') + ' 的匯率，那幾列沒有計入。';
      if (P.logged_monthly_jpy !== null) note += ' 交易表裡已記錄的壽險扣款，完整月份平均每月 ' + yen(P.logged_monthly_jpy) + '，是同一筆保費的部分扣款紀錄，和這裡是兩個來源，不要相加（每月統計仍照實際扣款算，不受這張卡影響）。';
      note += ' 問 AI 時，家人的姓名不會送出去（AI 只看到「成員 1、2…」），但保險公司和保單名稱會送出，AI 才能回答每張保單的問題。';
      $('o-prem-note').innerHTML = note;
    }
    renderPremiums();

    $('o-proj').addEventListener('click', function (e) {
      var b = e.target.closest('.proj-head'); if (!b) return;
      openProj[b.dataset.proj] = !openProj[b.dataset.proj]; renderProjects();
    });
    renderProjects();
    render();

    // ---- AI 問答 ----
    // 簡單的 Markdown：先跳脫，再處理粗體、條列、換行
    function md(t) {
      var lines = esc(t).split('\n'), out = '', inList = false;
      lines.forEach(function (l) {
        var m = /^\s*(?:[-*•]|\d+\.)\s+(.*)$/.exec(l);
        if (m) { if (!inList) { out += '<ul>'; inList = true; } out += '<li>' + m[1] + '</li>'; return; }
        if (inList) { out += '</ul>'; inList = false; }
        var hm = /^\s*#{1,4}\s+(.*)$/.exec(l);
        out += hm ? '<p><strong>' + hm[1] + '</strong></p>' : (l.trim() ? '<p>' + l + '</p>' : '');
      });
      if (inList) out += '</ul>';
      return out.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    }
    var log = $('ai-log');
    Array.prototype.forEach.call(log.querySelectorAll('.msg[data-md="1"]'), function (el) { el.innerHTML = md(el.textContent); });
    var add = function (cls, html) { var el = document.createElement('div'); el.className = 'msg ' + cls; el.innerHTML = html; log.appendChild(el); el.scrollIntoView({ block: 'nearest' }); return el; };
    var post = function (body) {
      var f = new FormData(); f.append('csrf', CSRF); Object.keys(body).forEach(function (k) { f.append(k, body[k]); });
      return fetch('spending_ai.php', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    };
    var busy = false;
    function ask(q) {
      q = q.trim(); if (!q || busy) return;
      busy = true; $('ai-send').disabled = true;
      add('me', esc(q)); $('ai-q').value = '';
      var wait = add('bot pending', '思考中…');
      post({ action: 'ask', q: q }).then(function (r) {
        wait.classList.remove('pending');
        if (r.ok) { wait.innerHTML = md(r.answer); $('ai-clear').hidden = false; }
        else { wait.classList.add('err'); wait.textContent = r.error || '發生錯誤'; }
      }).catch(function () { wait.classList.remove('pending'); wait.classList.add('err'); wait.textContent = '連線失敗，請再試一次。'; })
        .then(function () { busy = false; $('ai-send').disabled = false; });
    }
    $('ai-form').addEventListener('submit', function (e) { e.preventDefault(); ask($('ai-q').value); });
    $('ai-q').addEventListener('keydown', function (e) { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); ask($('ai-q').value); } });
    $('ai-chips').addEventListener('click', function (e) { var b = e.target.closest('.chip'); if (b && !$('ai-q').disabled) ask(b.textContent); });
    $('ai-clear').addEventListener('click', function () { post({ action: 'clear' }).then(function () { log.innerHTML = ''; $('ai-clear').hidden = true; }); });
    $('ai-refresh').addEventListener('click', function () {
      var b = this; b.disabled = true; b.textContent = '更新中…';
      post({ action: 'refresh' }).then(function (r) {
        if (r.ok) { location.reload(); return; }
        b.disabled = false; b.textContent = '更新記帳表資料'; alert(r.error || '更新失敗');
      }).catch(function () { b.disabled = false; b.textContent = '更新記帳表資料'; });
    });
  })();
  </script>
<?php page_footer();
