# 個人資產管理

自己用的資產管理網頁：記錄各帳戶（現金、股票、債券、加密貨幣、負債）的餘額快照，換算成新台幣，畫出淨值趨勢與資產配置。

> 原本的 LINE Bot、口語／語音記帳、網頁收支記帳、會員方案與付款、獨立的加密貨幣頁，完整保存在 `archive/line-bot-saas` 分支。

## 結構

| 路徑 | 說明 |
| --- | --- |
| `index.php` | 總覽：淨值、趨勢、資產配置、帳戶列表、AI 整理 |
| `account.php` | 新增帳戶、更新餘額、歷史快照、刪除 |
| `update.php` | 一次更新所有帳戶餘額 |
| `spending.php` | 消費：每月支出、分類、常去店家、明細（資料來自 Google 試算表，日圓） |
| `login.php`、`logout.php` | 登入／登出（PHP session） |
| `config.php` | 讀取 `.env` |
| `src/bootstrap.php` | 每頁共用：載入、session、CSRF、版面 |
| `src/AuthService.php` | 單一使用者密碼登入 |
| `src/AssetService.php` | 帳戶、快照、淨值計算 |
| `src/ExchangeRateService.php` | 匯率（法幣 open.er-api.com、加密貨幣 CoinGecko，含快取與備用匯率） |
| `src/GeminiService.php` | AI 資產健檢（選用） |
| `src/PriceService.php` | 股價（Yahoo Finance 公開報價，快取在 `stock_prices` 表，自動建立） |
| `src/SpendingService.php` | 讀記帳表並快取在 `sheet_cache` 表（自動建立） |
| `cashflow.php`、`src/Cashflow.php` | 現金流：固定收支表的收入（開始月／結束月／確定度）＋持股配息 − 支出 − 貸款利息，推估淨值走勢 |
| `src/CashflowSettings.php` | 現金流「一次性大額支出」的分類規則（門檻、分類、專案），存在 `cashflow_settings` 表（自動建立） |
| `src/YieldService.php` | 持股過去 12 個月配息與過去股價年增率（Yahoo Finance，快取在 `stock_yields` 表，自動建立） |
| `assets/` | 樣式（深色）、圖示、Chart.js |
| `scripts/` | 命令列工具（產生密碼雜湊、搬移舊加密貨幣資料）、`daily_update.php`（排程：每天重抓股價、更新持股市值）、`sheets_export.gs`（貼到記帳表的 Apps Script） |
| `sql/` | `cleanup_keep_owner.sql`：只留自己的資料、刪除其他使用者 |

## 設定

1. 複製 `.env.example` 成 `.env`，填資料庫連線。
2. 執行 `php scripts/hash_password.php`，把印出的 `APP_PASSWORD_HASH` 貼進 `.env`。
3. `OWNER_USER_ID` 填你在 `users` 表的 id（沿用舊資料）。
4. 資料庫結構不需要調整（程式已對應 `ledger_id` 與「名稱＋幣別」的帳戶唯一鍵）。
5. 舊的加密貨幣持倉（`crypto_holdings`）要併進一般帳戶：先跑 `php scripts/migrate_crypto_to_accounts.php` 看結果，沒問題再加 `--apply`。
6. 選用：要刪除其他使用者的資料，先備份資料庫，再到 phpMyAdmin 執行 `sql/cleanup_keep_owner.sql`（第一行改成自己的 id）。

## 記帳表連線（消費頁）

消費頁讀 Google 試算表「交易」分頁裡「計入統計」= 1 的列，金額用「換算JPY」欄。

1. 產生一串長亂碼當密碼，例如在電腦上執行 `openssl rand -hex 24`。
2. 打開記帳表 → 擴充功能 → Apps Script，貼上 `scripts/sheets_export.gs` 的內容並儲存。
3. 專案設定 → 指令碼屬性 → 新增 `FINBOT_TOKEN`，值填第 1 步的密碼。
4. 部署 → 新增部署作業 → 網頁應用程式；執行身分「我」，存取權「所有人」，按部署並授權。
5. 把網頁應用程式網址（`…/exec`）和密碼填進主機 `.env` 的 `SHEETS_URL`、`SHEETS_TOKEN`。

品項明細：若記帳表有「品項明細」分頁（欄位含交易ID、品項名稱、實付金額，選填子分類、折扣），消費頁的每筆交易會多一個「N 個品項」可展開；沒有這個分頁也能正常使用。消費頁另有子分類、和上月比、固定與變動、品項搜尋、折扣、待整理清單。折扣統計會讀品項明細的「牌價」「外稅分攤」欄（沒有就算不出省多少）。選填「日文原名」欄（收據原文），展開品項時會顯示，品項搜尋也找得到。固定支出的範圍寫在 `spending.php` 的 `FIXED_SUBS`。更新 Apps Script 程式後，要「管理部署作業 → 編輯 → 新版本」才會生效。

網站每小時自動重抓一次，消費頁下方也有「立即更新」。沒帶正確密碼的請求只會拿到 `unauthorized`。

## 部署

### 自動部署（GitHub Actions）

合併到 `master` 後，`.github/workflows/deploy.yml` 會用 FTP 把有變動的檔案上傳到主機，不用再手動傳。第一次要在 GitHub repo 的 Settings → Secrets and variables → Actions 新增四個 secret：

| 名稱 | 填什麼 |
| --- | --- |
| `FTP_SERVER` | FTP 主機位址（不要加 `ftp://`） |
| `FTP_USERNAME` | FTP 帳號 |
| `FTP_PASSWORD` | FTP 密碼 |
| `FTP_SERVER_DIR` | 網站在主機上的資料夾，結尾要有 `/`，例如 `finance-bot/` |

不會上傳：`.env`、`.htaccess`、`sql/`、`*.md`、`.github/`。主機上原本的 `.env` 和 `.htaccess` 不會被覆蓋，repo 裡沒有的舊檔案也不會被刪掉。要重新部署，到 Actions → 部署到主機 → Run workflow。

### 手動部署

全部是 PHP 頁面，不需要 Node.js，也不需要打包。把整個倉庫（`.git` 除外）用 SFTP 或 rsync 傳到主機的網站資料夾即可，例如：

```bash
rsync -av --exclude .git --exclude .env ./ user@主機:/網站資料夾/
```

`.env` 只放在主機上，不要覆蓋。
Apache 主機會依 `.htaccess` 擋掉 `.env`、`src/`、`scripts/`、`sql/` 的網址存取；Nginx 主機請加上：

```nginx
location ~ /\.          { deny all; }
location ~ ^/(src|scripts|sql)/ { deny all; }
```

設定好後，用瀏覽器打開 `https://你的網址/.env`，應該要看到 403 或 404。

## 股票用股數記錄

股票、債券、其他投資類型的帳戶可以勾「用股數計算」，填代號和股數（成本總額選填）。網站每 4 小時抓一次股價，自動算市值並記一筆當天的快照。台股填 `2330`、`0050`（幣別台幣），日股填 `7203`（日圓），美股填 `AAPL`（美元）。抓不到股價時沿用上次的市值。

## 每日更新（排程）

股價只有在有人打開網頁時才會更新。要讓淨值趨勢每天都有紀錄，在 cPanel「Cron Jobs」加一筆排程：

```
0 14 * * *  /usr/bin/php /home/帳號/public_html/scripts/daily_update.php
```

腳本會強制重抓所有持股的股價，市值有變動就記一筆當天快照；現金、房產這類不會自己變動的帳戶不動。想看結果可以手動執行 `php scripts/daily_update.php -v`。沒有問題時腳本什麼都不印；有持股抓不到最新股價（或超過 26 小時沒更新成功）時會印出訊息，cPanel 會把輸出寄到你的信箱，所以**不要**在指令後面加 `> /dev/null 2>&1`。

## 主幣別

所有金額換算成新台幣（TWD）顯示。
