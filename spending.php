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

page_header('消費');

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
        <div class="hero-label">當月支出</div>
        <select id="month" class="input month-select" aria-label="選擇月份"></select>
      </div>
      <div class="hero-value" id="m-total">—</div>
      <div class="hero-change" id="m-change"></div>
      <div class="hero-sub">
        <div><span class="muted">約合台幣</span><strong id="m-twd">—</strong></div>
        <div><span class="muted">筆數</span><strong id="m-count">—</strong></div>
        <div><span class="muted">日平均</span><strong id="m-daily">—</strong></div>
      </div>
    </section>

    <section class="card">
      <div class="card-head"><h3>每月支出</h3><span class="muted small">點長條可切換月份</span></div>
      <div class="chart-box"><canvas id="monthly" role="img" aria-label="每月支出長條圖，依分類堆疊"></canvas></div>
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
      <div class="card-head"><h3>常去店家</h3></div>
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
    var rows = <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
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
    var byMonth = {}, catTotals = {};
    rows.forEach(function (r) {
      var m = r[1].slice(0, 7);
      (byMonth[m] = byMonth[m] || {})[r[4]] = (byMonth[m][r[4]] || 0) + r[8];
      catTotals[r[4]] = (catTotals[r[4]] || 0) + r[8];
    });
    var months = Object.keys(byMonth).sort();
    var cats = Object.keys(catTotals).sort(function (a, b) { return catTotals[b] - catTotals[a]; });
    var sum = function (o) { return Object.keys(o || {}).reduce(function (s, k) { return s + o[k]; }, 0); };

    var txById = {};
    rows.forEach(function (r) { txById[r[0]] = r; });
    // 品項攤平：只收「計入統計」的交易底下的品項
    var flat = [], itemTx = {};
    Object.keys(items).forEach(function (id) {
      var t = txById[id]; if (!t) return;
      itemTx[id] = 1;
      items[id].forEach(function (i) {
        flat.push({ name: String(i[0]).trim(), paid: i[2], disc: i[3], list: i[4] || 0, tax: i[5] || 0, jp: String(i[6] || ''), m: t[1].slice(0, 7), store: t[2], date: t[1] });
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

    var params = new URLSearchParams(location.search);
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
    var chart = new Chart($('monthly'), {
      type: 'bar',
      data: {
        labels: months.map(function (m) { return +m.slice(5) + '月'; }),
        datasets: cats.map(function (c) {
          return { label: c, data: months.map(function (m) { return byMonth[m][c] || 0; }), backgroundColor: color(c), borderRadius: 2, maxBarThickness: 36 };
        })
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
      var top = Object.keys(stores).sort(function (a, b) { return stores[b].v - stores[a].v; }).slice(0, 8);
      var max = top.length ? stores[top[0]].v : 1;
      $('stores').innerHTML = top.map(function (s) {
        return '<li><div class="rank-row"><span class="rank-name">' + esc(s) + '</span><span class="muted small">' + stores[s].n + ' 次</span><strong>' + yen(stores[s].v) + '</strong></div>' +
          '<div class="rank-bar"><span style="width:' + (stores[s].v / max * 100).toFixed(1) + '%"></span></div></li>';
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
      var list = rows.filter(function (r) { return r[5] === '待分類' || String(r[6]).indexOf('⚠') === 0; })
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

    renderTodo();
    render();
  })();
  </script>
<?php page_footer();
