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
      String(r[c.pay]), String(r[c.src]), Math.round(jpy)
    ]);
  });
  return out_({ ok: true, generated: new Date().toISOString(),
                fields: ['id', 'date', 'store', 'item', 'category', 'subcategory', 'payment', 'source', 'jpy'],
                rows: rows });
}

function out_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
