// scripts/sheets_export.gs
// 把 Google 試算表「交易」分頁中計入統計=1 的列，提供給網站的「消費」頁讀取。
//
// 設定方式（只要做一次）：
//  1. 打開記帳表 → 擴充功能 → Apps Script，把這整段貼上（取代原本內容）並儲存。
//  2. 左邊齒輪「專案設定」→ 指令碼屬性 → 新增屬性：
//       名稱 FINBOT_TOKEN，值是一串長亂碼（和主機 .env 的 SHEETS_TOKEN 填一樣的）。
//  3. 右上「部署」→ 新增部署作業 → 類型選「網頁應用程式」：
//       執行身分：我；誰可以存取：所有人 → 部署，第一次會要求授權。
//  4. 複製「網頁應用程式網址」（…/exec 結尾），填到主機 .env 的 SHEETS_URL。
//
// 沒帶正確密碼的請求只會拿到 unauthorized，看不到任何資料。
// 之後改了這段程式，要用「管理部署作業 → 編輯 → 新版本」才會生效，網址不變。

var SHEET_NAME = '交易';
var ITEMS_SHEET = '品項明細';   // 選用：一張收據裡的每個品項，用「交易ID」對應到交易
var TZ = 'Asia/Tokyo';

function doGet(e) {
  var token = PropertiesService.getScriptProperties().getProperty('FINBOT_TOKEN');
  var given = (e && e.parameter && e.parameter.token) || '';
  if (!token || given !== token) return out_({ ok: false, error: 'unauthorized' });

  var sh = SpreadsheetApp.getActiveSpreadsheet().getSheetByName(SHEET_NAME);
  if (!sh) return out_({ ok: false, error: 'sheet not found' });

  var values = sh.getDataRange().getValues();
  var head = values.shift().map(String);
  var c = {
    id: head.indexOf('交易ID'), date: head.indexOf('日期'), store: head.indexOf('商家'),
    item: head.indexOf('品項摘要'), cat: head.indexOf('分類'), sub: head.indexOf('子分類'),
    pay: head.indexOf('付款方式'), src: head.indexOf('來源'),
    jpy: head.indexOf('換算JPY'), counted: head.indexOf('計入統計')
  };
  for (var k in c) if (c[k] < 0) return out_({ ok: false, error: 'missing column: ' + k });
  // 「專案」欄（選用）：沒有這一欄就當作全部沒有專案。同一個專案請用同一個名稱。
  var proj = head.indexOf('專案');

  var rows = [];
  values.forEach(function (r) {
    if (!r[c.id] || String(r[c.counted]) !== '1') return;
    var d = r[c.date];
    var jpy = Number(r[c.jpy]);
    if (!isFinite(jpy)) return;
    rows.push([
      String(r[c.id]),
      d instanceof Date ? Utilities.formatDate(d, TZ, 'yyyy-MM-dd') : String(d).slice(0, 10),
      String(r[c.store]), String(r[c.item]), String(r[c.cat]), String(r[c.sub]),
      String(r[c.pay]), String(r[c.src]), Math.round(jpy),
      proj >= 0 ? String(r[proj]).trim() : ''
    ]);
  });
  return out_({ ok: true, generated: new Date().toISOString(),
                fields: ['id', 'date', 'store', 'item', 'category', 'subcategory', 'payment', 'source', 'jpy', 'project'],
                rows: rows,
                item_fields: ['txid', 'name', 'subcategory', 'paid', 'discount', 'list', 'tax', 'jp'],
                items: items_(),
                fixed_fields: ['item', 'flow', 'category', 'subcategory', 'frequency', 'amount', 'currency', 'vendor', 'code', 'start', 'end', 'certainty'],
                fixed: fixed_(),
                rates: rates_() });
}

// 固定收支（選用）：網站「保費」卡用。沒有這個分頁就回傳空陣列。
function fixed_() {
  var sh = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('固定收支');
  if (!sh) return [];
  var v = sh.getDataRange().getValues();
  var head = v.shift().map(String);
  var c = { item: head.indexOf('項目'), flow: head.indexOf('收支'), cat: head.indexOf('分類'), sub: head.indexOf('子分類'),
            freq: head.indexOf('頻率'), amt: head.indexOf('帳單金額'), cur: head.indexOf('幣別') };
  for (var k in c) if (c[k] < 0) return [];
  var vi = head.indexOf('供應商／方案'), ci = head.indexOf('契約末四碼');   // 選用
  var si = head.indexOf('開始月'), ei = head.indexOf('結束月'), qi = head.indexOf('確定度');   // 選用（收入預估用）
  var ym = function (i, r) {
    if (i < 0 || r[i] === '' || r[i] === null) return '';
    return r[i] instanceof Date ? Utilities.formatDate(r[i], TZ, 'yyyy-MM') : String(r[i]).trim().replace('/', '-').slice(0, 7);
  };
  var out = [];
  v.forEach(function (r) {
    if (!r[c.item]) return;
    var a = Number(String(r[c.amt]).replace(/,/g, ''));
    if (!isFinite(a)) return;
    out.push([String(r[c.item]), String(r[c.flow]), String(r[c.cat]), String(r[c.sub]), String(r[c.freq]), a, String(r[c.cur]),
              vi >= 0 ? String(r[vi]).trim() : '', ci >= 0 ? String(r[ci]).trim() : '',
              ym(si, r), ym(ei, r), qi >= 0 ? String(r[qi]).trim() : '']);
  });
  return out;
}

// 匯率（選用）：[月份 yyyy-mm, 幣別, 1 JPY 兌該幣]，最近兩年內的月份
function rates_() {
  var sh = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('匯率');
  if (!sh) return [];
  var v = sh.getDataRange().getValues();
  v.shift();
  var out = [];
  v.forEach(function (r) {
    var m = r[0] instanceof Date ? Utilities.formatDate(r[0], TZ, 'yyyy-MM') : String(r[0]).slice(0, 7);
    var n = Number(r[2]);
    if (m && r[1] && isFinite(n) && n > 0) out.push([m, String(r[1]), n]);
  });
  return out;
}

// 品項明細：沒有這個分頁、或欄位不齊，就回傳空陣列（消費頁照常運作，只是沒有品項可展開）
function items_() {
  var sh = SpreadsheetApp.getActiveSpreadsheet().getSheetByName(ITEMS_SHEET);
  if (!sh) return [];
  var v = sh.getDataRange().getValues();
  var head = v.shift().map(String);
  var c = { tx: head.indexOf('交易ID'), name: head.indexOf('品項名稱'), sub: head.indexOf('子分類'),
            paid: head.indexOf('實付金額'), disc: head.indexOf('折扣'),
            list: head.indexOf('牌價'), tax: head.indexOf('外稅分攤'), jp: head.indexOf('日文原名') };
  if (c.tx < 0 || c.name < 0 || c.paid < 0) return [];
  var out = [];
  v.forEach(function (r) {
    if (!r[c.tx] || !r[c.name]) return;
    var paid = Number(String(r[c.paid]).replace(/,/g, ''));
    if (!isFinite(paid)) return;
    var disc = c.disc >= 0 ? String(r[c.disc]).trim() : '';
    var num = function (i) { var n = i >= 0 ? Number(String(r[i]).replace(/,/g, '')) : 0; return isFinite(n) ? Math.round(n) : 0; };
    out.push([String(r[c.tx]), String(r[c.name]), c.sub >= 0 ? String(r[c.sub]) : '', Math.round(paid), disc === '-' ? '' : disc,
              num(c.list), num(c.tax), c.jp >= 0 ? String(r[c.jp]).trim() : '']);
  });
  return out;
}

function out_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
