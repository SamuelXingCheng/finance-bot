<?php
// spending.php — 消費總覽（資料來自 Google 試算表「交易」分頁，金額為日圓）
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/SpendingService.php';

$uid = require_login();
$svc = new SpendingService();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refresh') {
    check_csrf();
    $err = $svc->isConfigured() ? $svc->refresh() : '尚未設定記帳表連線。';
    $err ? flash($err, 'error') : flash('已從記帳表更新。');
    redirect('spending.php');
}

$t0 = microtime(true);
$data = $svc->isConfigured() ? $svc->get() : ['rows' => [], 'items' => [], 'fetched_at' => null, 'age' => null, 'error' => null];
$rows = $data['rows'];
$itemsByTx = [];
foreach ($data['items'] as $it) $itemsByTx[$it[0]][] = [$it[1], $it[2], $it[3], $it[4], $it[5] ?? 0, $it[6] ?? 0, $it[7] ?? ''];
$rate = new ExchangeRateService();
$jpyToTwd = $rate->getRateToUSD('JPY') * $rate->getUsdTwdRate();

// 分類顏色（固定，換月份不會變色）
const SPEND_COLORS = [
    '餐飲' => '#338ced', '生活用品' => '#e76624', '住房' => '#00a888', '交通' => '#d28e05',
    '醫療保險' => '#e24d8b', '治裝' => '#0aac23', '通訊與訂閱' => '#9887ef', '學業與研究' => '#b0a46b',
    '社交與娛樂' => '#4cb8c4', '稅金與規費' => '#c96bd6', '其他' => '#8f8a82',
];

// 固定支出（每月差不多固定、不太能調整的子分類）。想增減就改這裡。
const FIXED_SUBS = ['房租', '水電瓦斯', '國民健康保險稅', '手機', '網路', '影音訂閱'];

// 「只看日常開銷」時排除的分類／子分類（大筆、不常發生、會把月份拉歪的）
const NON_DAILY_CATS = ['返台相關'];
const NON_DAILY_SUBS = ['房租', '旅行', '壽險'];

// 旅行：from/to 是旅行日期（這段期間的花費都算進去，房租、保費、機票除外），
// keys 是預訂時就先付掉的項目（店家或摘要含這些字就算進來，不管刷卡日），同一天的國外交易手續費會一起算。
const TRIPS = [
    ['name' => '川越＋輕井澤', 'from' => '2026-11-05', 'to' => '2026-11-07', 'keys' => ['R House', 'Compass Duo']],
    ['name' => '湯澤', 'from' => '2027-02-10', 'to' => '2027-02-13', 'keys' => ['湯澤']],
];

page_header('消費');
?>
    <nav class="subtabs"><a href="spending_overview.php">總覽</a><a href="spending.php" class="active">每月</a></nav>
<?php

if (!$svc->isConfigured()): ?>
    <section class="card empty">
      <h2>還沒連上記帳表</h2>
      <p class="muted">照 README「記帳表連線」的步驟，在 Google 試算表部署 Apps Script，再把網址和密碼填進主機的 .env。</p>
    </section>
<?php page_footer(); exit; endif;

if ($data['error']): ?>
    <div class="flash error"><?= h($data['error']) ?></div>
<?php endif;

if (!$rows): ?>
    <section class="card empty">
      <h2>還沒有資料</h2>
      <p class="muted">記帳表裡沒有計入統計的交易，或還沒抓到資料。</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="refresh">
        <button class="btn btn-primary">立即更新</button></form>
    </section>
<?php page_footer(); exit; endif; ?>

    <section class="card hero">
      <div class="card-head">
        <div class="hero-label" id="m-label">當月支出</div>
        <select id="month" class="input month-select" aria-label="選擇月份"></select>
      </div>
      <div class="hero-value" id="m-total">—</div>
      <div class="hero-change" id="m-change"></div>
      <div class="hero-sub">
        <div><span class="muted">約合台幣</span><strong id="m-twd">—</strong></div>
        <div><span class="muted">筆數</span><strong id="m-count">—</strong></div>
        <div><span class="muted">日平均</span><strong id="m-daily">—</strong></div>
      </div>
      <div class="forecast" id="m-forecast" hidden></div>
      <label class="toggle"><input type="checkbox" id="daily"> 只看日常開銷 <span class="muted small">（不含房租、機票、旅行、保費）</span></label>
    </section>

    <section class="card">
      <div class="card-head"><h3>每月支出</h3><span class="muted small">點長條可切換月份</span></div>
      <div class="chart-box"><canvas id="monthly" role="img" aria-label="每月支出長條圖，依分類堆疊"></canvas></div>
    </section>

    <section class="card">
      <div class="card-head"><h3>每天花多少</h3><span class="muted small">不含固定支出、機票、旅行、保費</span></div>
      <div class="cal" id="cal"></div>
      <div class="cal-scale muted small" id="cal-scale"></div>
      <h4 class="sub-head">星期幾花最多 <span class="muted small" id="wk-note"></span></h4>
      <ul class="rank" id="wk"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>分類</h3><span class="muted small" id="cat-filter-note"></span></div>
      <div class="stack" id="cat-stack"></div>
      <ul class="legend legend-click" id="cat-legend"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>子分類</h3><span class="muted small" id="sub-note"></span></div>
      <ul class="rank" id="subs"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>和上月比</h3><span class="muted small" id="mom-note"></span></div>
      <ul class="rank mom" id="mom"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>固定與變動</h3><span class="muted small">固定＝房租、水電、保險稅、通訊訂閱</span></div>
      <div class="stack" id="fv-stack"></div>
      <ul class="legend" id="fv-legend"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>品項</h3><span class="muted small" id="item-note"></span></div>
      <div class="item-tools">
        <input type="search" id="item-q" class="input" placeholder="搜尋品項，例如 優格" aria-label="搜尋品項">
        <select id="item-scope" class="input month-select" aria-label="範圍"><option value="month">本月</option><option value="all">全部月份</option></select>
      </div>
      <div id="item-sum" class="item-sum"></div>
      <ul class="rank rank-click" id="item-rank"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>折扣</h3><span class="muted small" id="disc-note"></span></div>
      <div class="hero-sub" id="disc-sum"></div>
      <ul class="disc-list" id="disc-list"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>價格追蹤</h3><span class="muted small">同一品項買過 2 次以上</span></div>
      <input type="search" id="price-q" class="input" placeholder="搜尋品項，看每次買的價格" aria-label="搜尋價格追蹤">
      <ul class="price-list" id="price"></ul>
      <button class="btn btn-ghost btn-block" id="price-more" hidden>顯示更多</button>
    </section>

    <section class="card">
      <div class="card-head"><h3>回購週期</h3><span class="muted small">買過 3 次以上，依下次預計日期排序</span></div>
      <ul class="tx-list" id="cycle"></ul>
      <button class="btn btn-ghost btn-block" id="cycle-more" hidden>顯示更多</button>
    </section>

    <section class="card">
      <div class="card-head"><h3>育兒</h3><span class="muted small" id="kid-note"></span></div>
      <div class="kid-months" id="kid-months"></div>
      <ul class="rank" id="kid-items"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>旅行</h3><span class="muted small">每趟旅行的總花費</span></div>
      <div id="trips"></div>
    </section>

    <section class="card">
      <div class="card-head"><h3>常去店家</h3><span class="muted small">依次數排序</span></div>
      <ul class="rank" id="stores"></ul>
    </section>

    <section class="card">
      <div class="card-head"><h3>明細</h3><span class="muted small" id="tx-note"></span></div>
      <ul class="tx-list" id="tx"></ul>
      <button class="btn btn-ghost btn-block" id="tx-more" hidden>顯示全部</button>
    </section>

    <section class="card" id="todo-card" hidden>
      <div class="card-head"><h3>待整理</h3><span class="muted small" id="todo-note"></span></div>
      <ul class="tx-list" id="todo"></ul>
      <button class="btn btn-ghost btn-block" id="todo-more" hidden>顯示全部</button>
    </section>

    <section class="sync-note muted small">
      <?php $age = $data['age']; ?>
      記帳表資料<?= $age === null ? '尚未更新' : ($age < 60 ? '剛剛更新' : ($age < 3600 ? floor($age / 60) . ' 分鐘前更新' : ($age < 86400 ? floor($age / 3600) . ' 小時前更新' : floor($age / 86400) . ' 天前更新'))) ?>（每小時自動更新）
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="refresh">
        <button class="btn btn-ghost btn-sm">立即更新</button></form>
      <div>頁面產生 <?= number_format(microtime(true) - $t0, 2) ?> 秒</div>
    </section>

  <script src="assets/vendor/chart.umd.min.js"></script>
  <script>
  (function () {
    // rows: [id, date, store, item, category, subcategory, payment, source, jpy]
    var allRows = <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var NON_DAILY_CATS = <?= json_encode(NON_DAILY_CATS, JSON_UNESCAPED_UNICODE) ?>, NON_DAILY_SUBS = <?= json_encode(NON_DAILY_SUBS, JSON_UNESCAPED_UNICODE) ?>;
    var TRIPS = <?= json_encode(TRIPS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var isDaily = function (r) { return NON_DAILY_CATS.indexOf(r[4]) < 0 && NON_DAILY_SUBS.indexOf(r[5]) < 0; };
    var params = new URLSearchParams(location.search);
    var dailyOnly = params.get('d') === '1';
    var rows = dailyOnly ? allRows.filter(isDaily) : allRows;
    // items: 交易ID => [[品項名稱, 子分類, 實付金額, 折扣], ...]（記帳表的「品項明細」，沒有就是空的）
    var items = <?= json_encode((object)$itemsByTx, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var FIXED = <?= json_encode(FIXED_SUBS, JSON_UNESCAPED_UNICODE) ?>;
    var COLORS = <?= json_encode(SPEND_COLORS, JSON_UNESCAPED_UNICODE) ?>;
    var JPY_TWD = <?= json_encode(round($jpyToTwd, 6)) ?>;
    var color = function (c) { return COLORS[c] || '#8f8a82'; };
    var yen = function (x) { return '¥' + Math.round(x).toLocaleString('ja-JP'); };
    var twd = function (x) { return 'NT$ ' + Math.round(x).toLocaleString('zh-TW'); };
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; };
    var $ = function (id) { return document.getElementById(id); };

    // 月份 × 分類加總
    // 月份清單固定用全部資料，切換「只看日常」時月份不會少
    var months = {};
    allRows.forEach(function (r) { months[r[1].slice(0, 7)] = 1; });
    months = Object.keys(months).sort();
    var byMonth, catTotals, cats;
    function build() {
      rows = dailyOnly ? allRows.filter(isDaily) : allRows;
      byMonth = {}; catTotals = {};
      months.forEach(function (m) { byMonth[m] = {}; });
      rows.forEach(function (r) {
        var m = r[1].slice(0, 7);
        byMonth[m][r[4]] = (byMonth[m][r[4]] || 0) + r[8];
        catTotals[r[4]] = (catTotals[r[4]] || 0) + r[8];
      });
      cats = Object.keys(catTotals).sort(function (a, b) { return catTotals[b] - catTotals[a]; });
    }
    build();
    var sum = function (o) { return Object.keys(o || {}).reduce(function (s, k) { return s + o[k]; }, 0); };

    var txById = {};
    allRows.forEach(function (r) { txById[r[0]] = r; });
    // 品項攤平：只收「計入統計」的交易底下的品項
    var flat = [], itemTx = {};
    Object.keys(items).forEach(function (id) {
      var t = txById[id]; if (!t) return;
      itemTx[id] = 1;
      items[id].forEach(function (i) {
        flat.push({ name: String(i[0]).trim(), sub: String(i[1] || ''), paid: i[2], disc: i[3], list: i[4] || 0, tax: i[5] || 0, jp: String(i[6] || ''), m: t[1].slice(0, 7), store: t[2], date: t[1], t: t });
      });
    });
    var signed = function (d) { return (d > 0 ? '+' : d < 0 ? '−' : '') + yen(Math.abs(d)); };
    var rankRows = function (arr, max, withCount) {
      return arr.map(function (a) {
        return '<li' + (a.attr || '') + '><div class="rank-row">' + (a.sw ? '<span class="swatch" style="background:' + a.sw + '"></span>' : '') +
          '<span class="rank-name">' + esc(a.name) + '</span>' + (a.n ? '<span class="muted small">' + a.n + ' 次</span>' : '') + '<strong>' + yen(a.v) + '</strong></div>' +
          '<div class="rank-bar"><span style="width:' + (a.v / (max || 1) * 100).toFixed(1) + '%"></span></div></li>';
      }).join('');
    };

    var open = {};
    var state = { month: months.indexOf(params.get('m')) >= 0 ? params.get('m') : months[months.length - 1], cat: null, all: false };

    var sel = $('month');
    months.slice().reverse().forEach(function (m) {
      var o = document.createElement('option'); o.value = m; o.textContent = m.replace('-', ' 年 ') + ' 月'; sel.appendChild(o);
    });
    sel.addEventListener('change', function () { setMonth(sel.value); });

    // 每月長條圖（依分類堆疊）
    var css = getComputedStyle(document.documentElement);
    var v = function (n) { return css.getPropertyValue(n).trim(); };
    var chartData = function () {
      return cats.map(function (c) {
        return { label: c, data: months.map(function (m) { return byMonth[m][c] || 0; }), backgroundColor: color(c), borderRadius: 2, maxBarThickness: 36 };
      });
    };
    var chart = new Chart($('monthly'), {
      type: 'bar',
      data: {
        labels: months.map(function (m) { return +m.slice(5) + '月'; }),
        datasets: chartData()
      },
      options: {
        responsive: true, maintainAspectRatio: false, animation: { duration: 200 },
        interaction: { mode: 'index', intersect: false },
        onClick: function (e, els) { if (els.length) setMonth(months[els[0].index]); },
        plugins: {
          legend: { display: false },
          tooltip: {
            filter: function (i) { return i.raw > 0; },
            itemSort: function (a, b) { return b.raw - a.raw; },
            callbacks: {
              title: function (i) { return months[i[0].dataIndex] + '　合計 ' + yen(sum(byMonth[months[i[0].dataIndex]])); },
              label: function (c) { return c.dataset.label + '  ' + yen(c.raw); }
            }
          }
        },
        scales: {
          x: { stacked: true, grid: { display: false }, ticks: { color: v('--text-secondary') } },
          y: { stacked: true, grid: { color: v('--grid') }, border: { display: false },
               ticks: { color: v('--text-secondary'), maxTicksLimit: 5, callback: function (x) { return x >= 10000 ? (x / 10000) + ' 萬' : x; } } }
        }
      }
    });

    function setMonth(m) {
      state.month = m; state.cat = null; state.all = false;
      try { var u = new URL(location.href); u.searchParams.set('m', m); history.replaceState(null, '', u); } catch (e) {}
      render();
    }

    function render() {
      var m = state.month, mc = byMonth[m] || {}, total = sum(mc);
      sel.value = m;
      $('m-label').textContent = dailyOnly ? '當月日常開銷' : '當月支出';

      // 摘要
      var mRows = rows.filter(function (r) { return r[1].slice(0, 7) === m; });
      $('m-total').textContent = yen(total);
      $('m-twd').textContent = twd(total * JPY_TWD);
      $('m-count').textContent = mRows.length + ' 筆';
      var now = new Date(), y = +m.slice(0, 4), mo = +m.slice(5);
      var isCurrent = now.getFullYear() === y && now.getMonth() + 1 === mo;
      var days = isCurrent ? now.getDate() : new Date(y, mo, 0).getDate();
      $('m-daily').textContent = yen(total / days);
      var prev = months[months.indexOf(m) - 1], ch = $('m-change');
      if (prev) {
        var d = total - sum(byMonth[prev]);
        ch.className = 'hero-change ' + (d > 0 ? 'down' : 'up');
        ch.innerHTML = (d > 0 ? '▲ ' : '▼ ') + yen(Math.abs(d)) + ' <span class="muted">與 ' + esc(prev) + ' 相比' + (isCurrent ? '（本月尚未結束）' : '') + '</span>';
      } else { ch.textContent = ''; }
      renderForecast(m, mRows, total, isCurrent, prev);

      // 長條圖標出選中的月份
      var idx = months.indexOf(m);
      chart.data.datasets.forEach(function (ds) {
        ds.backgroundColor = months.map(function (_, i) { return i === idx ? color(ds.label) : color(ds.label) + '59'; });
      });
      chart.update('none');

      // 分類
      var list = Object.keys(mc).filter(function (c) { return mc[c] > 0; }).sort(function (a, b) { return mc[b] - mc[a]; });
      $('cat-stack').innerHTML = list.map(function (c) {
        return '<div class="stack-seg" style="flex-grow:' + mc[c] + ';background:' + color(c) + '" title="' + esc(c + '：' + yen(mc[c])) + '"></div>';
      }).join('');
      $('cat-legend').innerHTML = list.map(function (c) {
        var on = state.cat === c ? ' active' : '';
        return '<li class="' + on + '" data-cat="' + esc(c) + '" tabindex="0" role="button"><span class="swatch" style="background:' + color(c) + '"></span><span>' + esc(c) + '</span>' +
          '<span class="legend-pct">' + (mc[c] / (total || 1) * 100).toFixed(1) + '%</span><span class="legend-val">' + yen(mc[c]) + '</span></li>';
      }).join('');
      $('cat-filter-note').textContent = state.cat ? '只看「' + state.cat + '」，再點一次取消' : '點分類可篩選下方';

      // 店家與明細（依分類篩選）
      var fRows = state.cat ? mRows.filter(function (r) { return r[4] === state.cat; }) : mRows;
      var stores = {};
      fRows.forEach(function (r) { var s = stores[r[2]] = stores[r[2]] || { n: 0, v: 0 }; s.n++; s.v += r[8]; });
      var top = Object.keys(stores).sort(function (a, b) { return stores[b].n - stores[a].n || stores[b].v - stores[a].v; }).slice(0, 10);
      var max = top.length ? stores[top[0]].n : 1;
      $('stores').innerHTML = top.map(function (s) {
        return '<li><div class="rank-row"><span class="rank-name">' + esc(s) + '</span><strong class="store-n">' + stores[s].n + ' 次</strong>' +
          '<span class="muted small store-v">' + yen(stores[s].v) + '・每次 ' + yen(stores[s].v / stores[s].n) + '</span></div>' +
          '<div class="rank-bar"><span style="width:' + (stores[s].n / max * 100).toFixed(1) + '%"></span></div></li>';
      }).join('') || '<li class="muted small">沒有資料</li>';

      var sorted = fRows.slice().sort(function (a, b) { return b[1] < a[1] ? -1 : b[1] > a[1] ? 1 : (b[0] < a[0] ? -1 : 1); });
      var shown = state.all ? sorted : sorted.slice(0, 30);
      $('tx').innerHTML = shown.map(function (r) {
        var its = items[r[0]], isOpen = !!open[r[0]], detail = '';
        if (its && its.length) {
          detail = '<button type="button" class="tx-toggle" data-tx="' + esc(r[0]) + '" aria-expanded="' + isOpen + '">' + (isOpen ? '▾ 收起品項' : '▸ ' + its.length + ' 個品項') + '</button>';
          if (isOpen) detail += '<ul class="tx-items">' + its.map(function (i) {
            return '<li><span class="ti-name">' + esc(i[0]) + (i[3] ? ' <span class="tag">' + esc(i[3]) + '</span>' : '') +
              (i[1] ? '<span class="muted small ti-sub">' + esc(i[1]) + '</span>' : '') + (i[6] ? '<span class="muted small ti-jp">' + esc(i[6]) + '</span>' : '') + '</span><span class="ti-amt">' + yen(i[2]) + '</span></li>';
          }).join('') + '</ul>';
        }
        return '<li><span class="tx-date">' + esc(r[1].slice(5).replace('-', '/')) + '</span>' +
          '<div class="tx-main"><div class="tx-store">' + esc(r[2]) + '</div>' + (its && its.length ? '' : '<div class="muted small tx-item">' + esc(r[3]) + '</div>') +
          '<div class="tx-meta"><span class="swatch" style="background:' + color(r[4]) + '"></span>' + esc(r[4] + (r[5] ? '／' + r[5] : '')) + '</div>' + detail + '</div>' +
          '<strong>' + yen(r[8]) + '</strong></li>';
      }).join('');
      $('tx-note').textContent = fRows.length + ' 筆';
      $('tx-more').hidden = state.all || sorted.length <= 30;

      renderSubs(mRows); renderMom(m); renderFixed(mRows, total); renderItems(); renderDiscount(m);
      renderCalendar(m, mRows); renderKids(m);
    }

    // ---- 月底預測：固定支出照實算，變動支出照目前的速度推到月底 ----
    function renderForecast(m, mRows, total, isCurrent, prev) {
      var el = $('m-forecast');
      if (!isCurrent) { el.hidden = true; return; }
      var now = new Date(), day = now.getDate(), dim = new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate();
      var fixed = mRows.reduce(function (s, r) { return s + (FIXED.indexOf(r[5]) >= 0 ? r[8] : 0); }, 0);
      var proj = fixed + (total - fixed) / day * dim;
      var html = '<div><span class="muted">照目前速度，月底約</span> <strong>' + yen(proj) + '</strong></div>';
      if (prev) {
        var same = rows.filter(function (r) { return r[1].slice(0, 7) === prev && +r[1].slice(8, 10) <= day; }).reduce(function (s, r) { return s + r[8]; }, 0);
        var full = sum(byMonth[prev]), d = total - same;
        html += '<div class="muted small">上月同期（1–' + day + ' 日）' + yen(same) + '，本月' + (d > 0 ? '多 ' : '少 ') + yen(Math.abs(d)) + '；上月整月 ' + yen(full) + '</div>';
      }
      html += '<div class="muted small">收據和帳單還沒輸入完的話會偏低。</div>';
      el.innerHTML = html; el.hidden = false;
    }

    // ---- 日曆熱力圖＋星期分布（不含固定支出，房租那天才不會蓋掉其他天） ----
    var CAL_STEPS = ['#1c3a5c', '#22528a', '#2a6bb8', '#338ced', '#7cb6f5'];
    function renderCalendar(m, mRows) {
      var y = +m.slice(0, 4), mo = +m.slice(5), dim = new Date(y, mo, 0).getDate();
      var byDay = {}, cnt = {};
      mRows.forEach(function (r) { if (FIXED.indexOf(r[5]) >= 0 || !isDaily(r)) return; var d = +r[1].slice(8, 10); byDay[d] = (byDay[d] || 0) + r[8]; cnt[d] = (cnt[d] || 0) + 1; });
      var vals = Object.keys(byDay).map(function (k) { return byDay[k]; }).filter(function (x) { return x > 0; }).sort(function (a, b) { return a - b; });
      // 依當月有花錢的日子分五級（分位數），一兩天大筆不會讓其他天全變淡
      var cuts = [0.2, 0.4, 0.6, 0.8].map(function (q) { return vals.length ? vals[Math.min(vals.length - 1, Math.floor(vals.length * q))] : 0; });
      var level = function (x) { var i = 0; while (i < cuts.length && x > cuts[i]) i++; return i; };
      var first = (new Date(y, mo - 1, 1).getDay() + 6) % 7; // 週一開頭
      var now = new Date(), html = ['一', '二', '三', '四', '五', '六', '日'].map(function (w) { return '<div class="cal-h">' + w + '</div>'; }).join('');
      for (var i = 0; i < first; i++) html += '<div></div>';
      for (var d = 1; d <= dim; d++) {
        var v = byDay[d] || 0, future = new Date(y, mo - 1, d) > now;
        var bg = v > 0 ? CAL_STEPS[level(v)] : '';
        var tip = mo + '/' + d + (v ? '：' + yen(v) + '（' + cnt[d] + ' 筆）' : (future ? '' : '：沒有花費'));
        html += '<div class="cal-d' + (v > 0 ? ' has' : '') + (future ? ' future' : '') + (level(v) >= 3 && v > 0 ? ' dark-ink' : '') + '"' + (bg ? ' style="background:' + bg + '"' : '') +
          ' title="' + esc(tip) + '"><span>' + d + '</span>' + (v ? '<em>' + (v >= 10000 ? (v / 10000).toFixed(1) + '萬' : Math.round(v / 100) / 10 + 'k') + '</em>' : '') + '</div>';
      }
      $('cal').innerHTML = html;
      $('cal-scale').innerHTML = vals.length ? '少 ' + CAL_STEPS.map(function (c) { return '<span class="cal-sw" style="background:' + c + '"></span>'; }).join('') + ' 多　最高 ' + yen(vals[vals.length - 1]) : '這個月沒有變動支出';

      // 星期分布：全部月份，每個星期幾的平均花費（有資料的期間內，沒花錢的日子也算進平均）
      var wsum = [0, 0, 0, 0, 0, 0, 0], wdays = [0, 0, 0, 0, 0, 0, 0], dates = {};
      rows.forEach(function (r) { if (FIXED.indexOf(r[5]) >= 0 || !isDaily(r)) return; var w = (new Date(r[1] + 'T00:00:00').getDay() + 6) % 7; wsum[w] += r[8]; dates[r[1]] = 1; });
      var ds = Object.keys(dates).sort();
      if (ds.length) {
        for (var t = new Date(ds[0] + 'T00:00:00'), end = new Date(ds[ds.length - 1] + 'T00:00:00'); t <= end; t.setDate(t.getDate() + 1)) wdays[(t.getDay() + 6) % 7]++;
      }
      var names = ['週一', '週二', '週三', '週四', '週五', '週六', '週日'];
      var avg = wsum.map(function (s, i) { return wdays[i] ? s / wdays[i] : 0; }), mx = Math.max.apply(null, avg) || 1;
      $('wk-note').textContent = ds.length ? '（' + ds[0].slice(5).replace('-', '/') + '–' + ds[ds.length - 1].slice(5).replace('-', '/') + ' 的每日平均）' : '';
      $('wk').innerHTML = avg.map(function (a, i) {
        return '<li><div class="rank-row"><span class="rank-name">' + names[i] + '</span><strong>' + yen(a) + '</strong></div><div class="rank-bar"><span style="width:' + (a / mx * 100).toFixed(1) + '%"></span></div></li>';
      }).join('');
    }

    // ---- 品項的共同鍵：優先用日文原名（收據原文），沒有才用中文名；去掉「(原價N)」「×N」 ----
    var qtyOf = function (i) { var q = /[×x]\s*(\d+)/.exec(i.name); return q ? Math.max(1, parseInt(q[1], 10)) : 1; };
    var keyOf = function (i) {
      var k = (i.jp || i.name).replace(/[（(]\s*原價[^)）]*[)）]/g, '').replace(/[×x]\s*\d+\s*$/, '').replace(/\s+/g, ' ').trim();
      return k.toLowerCase();
    };
    var cleanName = function (i) { return i.name.replace(/[（(]\s*原價[^)）]*[)）]/g, '').replace(/\s*[×x]\s*\d+\s*$/, '').trim(); };
    var groups = (function () {
      var g = {};
      flat.forEach(function (i) {
        if (!(i.paid > 0)) return;
        var k = keyOf(i); if (!k) return;
        var o = g[k] = g[k] || { name: cleanName(i), jp: i.jp, buys: [] };
        o.buys.push({ date: i.date, store: i.store, unit: i.paid / qtyOf(i), qty: qtyOf(i), paid: i.paid });
      });
      Object.keys(g).forEach(function (k) { g[k].buys.sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : 0; }); });
      return g;
    })();

    // ---- 單價追蹤 ----
    var priceShown = 12;
    function renderPrice() {
      var q = $('price-q').value.trim().toLowerCase();
      var list = Object.keys(groups).map(function (k) { return groups[k]; }).filter(function (o) {
        return o.buys.length >= 2 && (!q || o.name.toLowerCase().indexOf(q) >= 0 || o.jp.toLowerCase().indexOf(q) >= 0);
      }).map(function (o) {
        var lo = o.buys[0], hi = o.buys[0];
        o.buys.forEach(function (b) { if (b.unit < lo.unit) lo = b; if (b.unit > hi.unit) hi = b; });
        // 各店平均單價，找最便宜的店
        var st = {};
        o.buys.forEach(function (b) { var s = st[b.store] = st[b.store] || { n: 0, v: 0 }; s.n++; s.v += b.unit; });
        var stores = Object.keys(st).map(function (s) { return { s: s, avg: st[s].v / st[s].n, n: st[s].n }; }).sort(function (a, b) { return a.avg - b.avg; });
        return { o: o, lo: lo, hi: hi, spread: hi.unit - lo.unit, stores: stores };
      }).sort(function (a, b) { return b.spread - a.spread || b.o.buys.length - a.o.buys.length; });
      $('price').innerHTML = list.slice(0, q ? 50 : priceShown).map(function (x) {
        var last = x.o.buys[x.o.buys.length - 1];
        var hb = x.o.buys.length > 10 ? x.o.buys.slice(-10) : x.o.buys;
        var hist = (hb.length < x.o.buys.length ? '<span class="ph">…前 ' + (x.o.buys.length - hb.length) + ' 次</span>' : '') + hb.map(function (b) {
          return '<span class="ph' + (b === x.lo ? ' lo' : '') + '" title="' + esc(b.date + ' ' + b.store) + '">' + esc(b.date.slice(5).replace('-', '/')) + ' ' + yen(b.unit) + '</span>';
        }).join('');
        var storeTxt = x.stores.length > 1 ? '最便宜的店：' + esc(x.stores[0].s) + '（平均 ' + yen(x.stores[0].avg) + '）' : '都在 ' + esc(x.stores[0].s) + ' 買';
        return '<li><div class="rank-row"><span class="rank-name">' + esc(x.o.name) + '</span><span class="muted small">' + x.o.buys.length + ' 次</span>' +
          '<strong>' + (x.spread ? yen(x.lo.unit) + '–' + yen(x.hi.unit) : yen(x.lo.unit)) + '</strong></div>' +
          (x.o.jp ? '<div class="muted small ti-jp">' + esc(x.o.jp) + '</div>' : '') +
          '<div class="muted small">' + storeTxt + '；最近一次 ' + yen(last.unit) + '</div><div class="price-hist">' + hist + '</div></li>';
      }).join('') || '<li class="muted small">' + (q ? '沒有符合、而且買過兩次以上的品項' : '還沒有重複購買的品項') + '</li>';
      $('price-more').hidden = !!q || list.length <= priceShown;
    }

    // ---- 回購週期：不同日期買 3 次以上的品項 ----
    var cycleShown = 10;
    function renderCycle() {
      var today = new Date(); today.setHours(0, 0, 0, 0);
      var DAY = 86400000;
      var list = Object.keys(groups).map(function (k) { return groups[k]; }).map(function (o) {
        var ds = []; o.buys.forEach(function (b) { if (ds.indexOf(b.date) < 0) ds.push(b.date); });
        if (ds.length < 3) return null;
        var t = ds.map(function (d) { return new Date(d + 'T00:00:00').getTime(); });
        var gap = (t[t.length - 1] - t[0]) / (t.length - 1) / DAY;
        var next = new Date(t[t.length - 1] + Math.round(gap) * DAY);
        return { o: o, n: ds.length, gap: gap, last: ds[ds.length - 1], next: next, late: Math.round((today - next) / DAY) };
      }).filter(Boolean).sort(function (a, b) { return a.next - b.next; });
      $('cycle').innerHTML = list.slice(0, cycleShown).map(function (x) {
        var f = function (d) { return (d.getMonth() + 1) + '/' + d.getDate(); };
        var st = x.late > 0 ? '<span class="tag tag-warn">已過 ' + x.late + ' 天</span>' : x.late === 0 ? '<span class="tag tag-warn">今天</span>' : '<span class="tag">還有 ' + (-x.late) + ' 天</span>';
        return '<li><span class="tx-date">' + f(x.next) + '</span><div class="tx-main"><div class="tx-store">' + esc(x.o.name) + '</div>' +
          '<div class="muted small">平均每 ' + (x.gap < 1.5 ? '1' : Math.round(x.gap)) + ' 天買一次・共 ' + x.n + ' 次・上次 ' + esc(x.last.slice(5).replace('-', '/')) + '</div>' +
          '<div class="tx-meta">' + st + '</div></div></li>';
      }).join('') || '<li class="muted small">還沒有買過 3 次以上的品項</li>';
      $('cycle-more').hidden = list.length <= cycleShown;
    }

    // ---- 育兒：交易子分類是育兒，或品項子分類是育兒 ----
    function renderKids(m) {
      var kidRows = allRows.filter(function (r) { return r[5] === '育兒'; });
      var kidTx = {}; kidRows.forEach(function (r) { kidTx[r[0]] = 1; });
      var kidItems = flat.filter(function (i) { return i.sub === '育兒' || kidTx[i.t[0]]; });
      // 每月合計：育兒交易全額＋其他交易裡的育兒品項
      var bm = {};
      months.forEach(function (k) { bm[k] = 0; });
      kidRows.forEach(function (r) { bm[r[1].slice(0, 7)] += r[8]; });
      kidItems.forEach(function (i) { if (!kidTx[i.t[0]]) bm[i.m] += i.paid; });
      var mx = Math.max.apply(null, months.map(function (k) { return bm[k]; })) || 1;
      $('kid-note').textContent = '本月 ' + yen(bm[m] || 0) + '・平均每月 ' + yen(months.reduce(function (s, k) { return s + bm[k]; }, 0) / (months.length || 1));
      $('kid-months').innerHTML = months.map(function (k) {
        return '<div class="km' + (k === m ? ' on' : '') + '" title="' + esc(k + '：' + yen(bm[k])) + '"><div class="km-bar"><span style="height:' + (bm[k] / mx * 100).toFixed(1) + '%"></span></div>' +
          '<div class="km-v">' + (bm[k] >= 10000 ? (bm[k] / 10000).toFixed(1) + '萬' : Math.round(bm[k]).toLocaleString('ja-JP')) + '</div><div class="muted small">' + (+k.slice(5)) + '月</div></div>';
      }).join('');
      // 本月育兒品項（沒有品項明細的交易就列交易本身）
      var g = {};
      kidItems.filter(function (i) { return i.m === m; }).forEach(function (i) { var k = cleanName(i); var o = g[k] = g[k] || { n: 0, v: 0 }; o.n++; o.v += i.paid; });
      kidRows.filter(function (r) { return r[1].slice(0, 7) === m && !itemTx[r[0]]; }).forEach(function (r) { var k = r[2] + (r[3] ? '：' + r[3] : ''); var o = g[k] = g[k] || { n: 0, v: 0 }; o.n++; o.v += r[8]; });
      var names = Object.keys(g).sort(function (a, b) { return g[b].v - g[a].v; }).slice(0, 10);
      $('kid-items').innerHTML = rankRows(names.map(function (k) { return { name: k, n: g[k].n > 1 ? g[k].n : 0, v: g[k].v }; }), names.length ? g[names[0]].v : 1) ||
        '<li class="muted small">這個月沒有育兒花費</li>';
    }

    // ---- 旅行：旅行期間的花費＋預先付掉的住宿等 ----
    function renderTrips() {
      var used = {};
      var out = TRIPS.map(function (tr) {
        var keyRows = allRows.filter(function (r) { return tr.keys.some(function (k) { return (r[2] + ' ' + r[3]).indexOf(k) >= 0; }); });
        var keyDates = {}; keyRows.forEach(function (r) { keyDates[r[1]] = 1; });
        var list = allRows.filter(function (r) {
          if (keyRows.indexOf(r) >= 0) return true;
          if (r[5] === '手續費' && keyDates[r[1]]) return true;   // 預訂當天的國外交易手續費
          return r[1] >= tr.from && r[1] <= tr.to && FIXED.indexOf(r[5]) < 0 && (isDaily(r) || r[5] === '旅行');
        });
        list.forEach(function (r) { used[r[0]] = 1; });
        var by = {};
        list.forEach(function (r) { var k = r[5] === '旅行' || keyRows.indexOf(r) >= 0 ? '住宿／行程' : r[4]; by[k] = (by[k] || 0) + r[8]; });
        var total = list.reduce(function (s, r) { return s + r[8]; }, 0);
        return { tr: tr, list: list, by: by, total: total };
      });
      var loose = allRows.filter(function (r) { return r[5] === '旅行' && !used[r[0]]; });
      var nd = new Date(), today = nd.getFullYear() + '-' + ('0' + (nd.getMonth() + 1)).slice(-2) + '-' + ('0' + nd.getDate()).slice(-2);
      var html = out.map(function (x) {
        var nights = Math.round((new Date(x.tr.to) - new Date(x.tr.from)) / 86400000);
        var cats = Object.keys(x.by).sort(function (a, b) { return x.by[b] - x.by[a]; });
        return '<div class="trip"><div class="rank-row"><span class="rank-name"><strong>' + esc(x.tr.name) + '</strong>' + (x.tr.from > today ? ' <span class="tag">還沒出發</span>' : '') + '</span><strong>' + yen(x.total) + '</strong></div>' +
          '<div class="muted small">' + esc(x.tr.from.replace(/-/g, '/')) + '–' + esc(x.tr.to.slice(5).replace('-', '/')) + '・' + nights + ' 晚' + (nights ? '・每晚約 ' + yen(x.total / nights) : '') + '・' + x.list.length + ' 筆</div>' +
          '<div class="stack trip-stack">' + cats.map(function (c) { return '<div class="stack-seg" style="flex-grow:' + Math.max(x.by[c], 0) + ';background:' + (c === '住宿／行程' ? '#4cb8c4' : color(c)) + '" title="' + esc(c + '：' + yen(x.by[c])) + '"></div>'; }).join('') + '</div>' +
          '<div class="muted small">' + cats.map(function (c) { return esc(c) + ' ' + yen(x.by[c]); }).join('・') + '</div></div>';
      }).join('');
      if (loose.length) {
        html += '<div class="trip-loose muted small">還沒歸到哪一趟的旅行花費：' + loose.map(function (r) { return esc(r[1].slice(5).replace('-', '/') + ' ' + r[2] + ' ' + yen(r[8])); }).join('、') + '</div>';
      }
      $('trips').innerHTML = html || '<p class="muted small">還沒有設定旅行。在 spending.php 上方的 TRIPS 加一筆就會出現。</p>';
    }


    // ---- 分析區塊 ----
    function renderSubs(mRows) {
      var src = state.cat ? mRows.filter(function (r) { return r[4] === state.cat; }) : mRows, g = {};
      src.forEach(function (r) { var k = state.cat ? (r[5] || '（未填）') : r[4] + '／' + (r[5] || '（未填）'); var o = g[k] = g[k] || { n: 0, v: 0, c: r[4] }; o.n++; o.v += r[8]; });
      var list = Object.keys(g).sort(function (a, b) { return g[b].v - g[a].v; }).slice(0, state.cat ? 12 : 10);
      var max = list.length ? g[list[0]].v : 1;
      $('sub-note').textContent = state.cat ? '「' + state.cat + '」的子分類' : '全部分類的前 10 名，點上面分類可只看一類';
      $('subs').innerHTML = rankRows(list.map(function (k) { return { name: k, n: g[k].n, v: g[k].v, sw: color(g[k].c) }; }), max) || '<li class="muted small">沒有資料</li>';
    }

    function renderMom(m) {
      var prev = months[months.indexOf(m) - 1];
      if (!prev) { $('mom-note').textContent = ''; $('mom').innerHTML = '<li class="muted small">沒有上個月的資料可比較</li>'; return; }
      var cur = byMonth[m] || {}, old = byMonth[prev] || {}, all = {};
      Object.keys(cur).concat(Object.keys(old)).forEach(function (c) { all[c] = 1; });
      var list = Object.keys(all).map(function (c) { return { c: c, a: old[c] || 0, b: cur[c] || 0, d: (cur[c] || 0) - (old[c] || 0) }; })
        .filter(function (x) { return x.d !== 0; }).sort(function (x, y) { return Math.abs(y.d) - Math.abs(x.d); }).slice(0, 8);
      var now = new Date(), isCur = now.getFullYear() === +m.slice(0, 4) && now.getMonth() + 1 === +m.slice(5);
      $('mom-note').textContent = prev + ' → ' + m + (isCur ? '（本月尚未結束）' : '');
      $('mom').innerHTML = list.map(function (x) {
        return '<li><div class="rank-row"><span class="swatch" style="background:' + color(x.c) + '"></span><span class="rank-name">' + esc(x.c) + '</span>' +
          '<span class="muted small">' + yen(x.a) + ' → ' + yen(x.b) + '</span><strong class="delta ' + (x.d > 0 ? 'more' : 'less') + '">' + signed(x.d) + '</strong></div></li>';
      }).join('') || '<li class="muted small">兩個月沒有差別</li>';
    }

    function renderFixed(mRows, total) {
      var fixed = 0, parts = {};
      mRows.forEach(function (r) { if (FIXED.indexOf(r[5]) >= 0) { fixed += r[8]; parts[r[5]] = (parts[r[5]] || 0) + r[8]; } });
      var vary = total - fixed, pct = function (x) { return total ? (x / total * 100).toFixed(1) + '%' : '—'; };
      $('fv-stack').innerHTML = '<div class="stack-seg" style="flex-grow:' + Math.max(fixed, 0) + ';background:#00a888" title="固定"></div><div class="stack-seg" style="flex-grow:' + Math.max(vary, 0) + ';background:#338ced" title="變動"></div>';
      var detail = Object.keys(parts).sort(function (a, b) { return parts[b] - parts[a]; }).map(function (k) { return esc(k) + ' ' + yen(parts[k]); }).join('、');
      $('fv-legend').innerHTML =
        '<li><span class="swatch" style="background:#00a888"></span><span>固定</span><span class="legend-pct">' + pct(fixed) + '</span><span class="legend-val">' + yen(fixed) + '</span></li>' +
        (detail ? '<li class="fv-detail muted small">' + detail + '</li>' : '') +
        '<li><span class="swatch" style="background:#338ced"></span><span>變動</span><span class="legend-pct">' + pct(vary) + '</span><span class="legend-val">' + yen(vary) + '</span></li>';
    }

    function renderItems() {
      var q = $('item-q').value.trim().toLowerCase(), scope = $('item-scope').value;
      var cover = Object.keys(itemTx).length;
      $('item-note').textContent = flat.length ? flat.length + ' 個品項（' + cover + ' 筆交易有品項）' : '';
      if (!flat.length) { $('item-sum').textContent = ''; $('item-rank').innerHTML = '<li class="muted small">記帳表還沒有「品項明細」資料。</li>'; return; }
      var match = function (i) { return !q || i.name.toLowerCase().indexOf(q) >= 0 || i.jp.toLowerCase().indexOf(q) >= 0; };
      var src = flat.filter(function (i) { return match(i) && (scope === 'all' || i.m === state.month); });
      var g = {};
      src.forEach(function (i) { var o = g[i.name] = g[i.name] || { n: 0, v: 0 }; o.n++; o.v += i.paid; });
      var names = Object.keys(g).sort(function (a, b) { return g[b].v - g[a].v; });
      var sumEl = $('item-sum');
      if (q) {
        var all = flat.filter(match), tot = 0, bm = {};
        all.forEach(function (i) { tot += i.paid; bm[i.m] = (bm[i.m] || 0) + i.paid; });
        sumEl.innerHTML = all.length ? '「' + esc($('item-q').value.trim()) + '」共買 <strong>' + all.length + '</strong> 次，合計 <strong>' + yen(tot) + '</strong>' +
          '<div class="muted small">' + Object.keys(bm).sort().map(function (k) { return k.slice(5).replace(/^0/, '') + '月 ' + yen(bm[k]); }).join('　') + '</div>' : '沒有符合的品項';
      } else { sumEl.textContent = ''; }
      var list = names.slice(0, 12), max = list.length ? g[list[0]].v : 1;
      $('item-rank').innerHTML = rankRows(list.map(function (k) { return { name: k, n: g[k].n, v: g[k].v, attr: ' data-name="' + esc(k) + '" tabindex="0" role="button"' }; }), max) ||
        '<li class="muted small">' + (scope === 'month' && !q ? '這個月沒有品項資料，可改選「全部月份」。' : '沒有資料') + '</li>';
    }

    function renderDiscount(m) {
      // 牌價欄記的是折後單價，原價寫在品名「(原價N)」裡；有寫原價就用它，沒有才退回牌價欄。
      flat.forEach(function (i) {
        if (i.orig !== undefined) return;
        var mo = /原價\s*([\d,]+)/.exec(i.name), mq = /[×x]\s*(\d+)/.exec(i.name);
        i.orig = mo ? parseInt(mo[1].replace(/,/g, ''), 10) * (mq ? parseInt(mq[1], 10) : 1) : 0;
      });
      var src = flat.filter(function (i) { return i.m === m && i.disc && (i.orig > 0 || i.list > 0); });
      src.forEach(function (i) {
        i.base = i.orig > 0 ? i.orig : i.list;
        i.save = Math.max(0, i.base - (i.paid - i.tax));
      });
      var save = src.reduce(function (s, i) { return s + i.save; }, 0), listSum = src.reduce(function (s, i) { return s + i.base; }, 0);
      $('disc-note').textContent = flat.some(function (i) { return i.m === m; }) ? '' : '這個月沒有品項資料';
      $('disc-sum').innerHTML = '<div><span class="muted">折扣品項</span><strong>' + src.length + ' 個</strong></div>' +
        '<div><span class="muted">省下約</span><strong>' + yen(save) + '</strong></div>' +
        '<div><span class="muted">折扣率</span><strong>' + (listSum ? (save / listSum * 100).toFixed(0) + '%' : '—') + '</strong></div>';
      $('disc-list').innerHTML = src.sort(function (a, b) { return b.save - a.save; }).slice(0, 8).map(function (i) {
        return '<li><span class="ti-name">' + esc(i.name) + ' <span class="tag">' + esc(i.disc) + '</span><span class="muted small ti-sub">' + esc(i.store) + '</span></span><span class="ti-amt">省 ' + yen(i.save) + '</span></li>';
      }).join('');
    }

    var todoAll = false;
    function renderTodo() {
      var list = allRows.filter(function (r) { return r[5] === '待分類' || String(r[6]).indexOf('⚠') === 0; })
        .sort(function (a, b) { return b[1] < a[1] ? -1 : b[1] > a[1] ? 1 : 0; });
      $('todo-card').hidden = !list.length;
      var nCat = list.filter(function (r) { return r[5] === '待分類'; }).length;
      $('todo-note').textContent = '待分類 ' + nCat + ' 筆、付款方式待確認 ' + list.filter(function (r) { return String(r[6]).indexOf('⚠') === 0; }).length + ' 筆';
      var shown = todoAll ? list : list.slice(0, 15);
      $('todo').innerHTML = shown.map(function (r) {
        var tags = (r[5] === '待分類' ? '<span class="tag">待分類</span> ' : '') + (String(r[6]).indexOf('⚠') === 0 ? '<span class="tag">' + esc(r[6]) + '</span>' : '');
        return '<li><span class="tx-date">' + esc(r[1].slice(5).replace('-', '/')) + '</span><div class="tx-main"><div class="tx-store">' + esc(r[2]) + '</div>' +
          '<div class="muted small tx-item">' + esc(r[3]) + '</div><div class="tx-meta">' + tags + ' <span class="muted small">' + esc(r[0]) + '</span></div></div><strong>' + yen(r[8]) + '</strong></li>';
      }).join('');
      $('todo-more').hidden = todoAll || list.length <= 15;
    }

    $('item-q').addEventListener('input', renderItems);
    $('item-scope').addEventListener('change', renderItems);
    $('item-rank').addEventListener('click', function (e) {
      var li = e.target.closest('li[data-name]'); if (!li) return; $('item-q').value = li.dataset.name; renderItems();
    });
    $('item-rank').addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.target.click(); } });
    $('todo-more').addEventListener('click', function () { todoAll = true; renderTodo(); });

    $('cat-legend').addEventListener('click', function (e) {
      var li = e.target.closest('li[data-cat]'); if (!li) return;
      state.cat = state.cat === li.dataset.cat ? null : li.dataset.cat; state.all = false; render();
    });
    $('cat-legend').addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.target.click(); } });
    $('tx-more').addEventListener('click', function () { state.all = true; render(); });
    $('tx').addEventListener('click', function (e) {
      var b = e.target.closest('.tx-toggle'); if (!b) return;
      open[b.dataset.tx] = !open[b.dataset.tx]; render();
    });

    var dailyBox = $('daily');
    dailyBox.checked = dailyOnly;
    dailyBox.addEventListener('change', function () {
      dailyOnly = dailyBox.checked; state.cat = null; state.all = false;
      try { var u = new URL(location.href); dailyOnly ? u.searchParams.set('d', '1') : u.searchParams.delete('d'); history.replaceState(null, '', u); } catch (e) {}
      build(); chart.data.datasets = chartData(); render();
    });
    $('price-q').addEventListener('input', renderPrice);
    $('price-more').addEventListener('click', function () { priceShown += 20; renderPrice(); });
    $('cycle-more').addEventListener('click', function () { cycleShown += 20; renderCycle(); });

    renderTodo(); renderPrice(); renderCycle(); renderTrips();
    render();
  })();
  </script>
<?php page_footer();
