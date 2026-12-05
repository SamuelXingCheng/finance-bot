# 個人資產管理

自己用的資產管理網頁：記錄各帳戶（現金、股票、債券、加密貨幣、負債）的餘額快照，換算成新台幣，畫出淨值趨勢與資產配置。

> 原本的 LINE Bot、口語／語音記帳、網頁收支記帳、會員方案與付款、獨立的加密貨幣頁，完整保存在 `archive/line-bot-saas` 分支。

## 結構

| 路徑 | 說明 |
| --- | --- |
| `index.php` | 總覽：淨值、趨勢、資產配置、帳戶列表、AI 整理 |
| `account.php` | 新增帳戶、更新餘額、歷史快照、刪除 |
| `update.php` | 一次更新所有帳戶餘額 |
| `login.php`、`logout.php` | 登入／登出（PHP session） |
| `config.php` | 讀取 `.env` |
| `src/bootstrap.php` | 每頁共用：載入、session、CSRF、版面 |
| `src/AuthService.php` | 單一使用者密碼登入 |
| `src/AssetService.php` | 帳戶、快照、淨值計算 |
| `src/ExchangeRateService.php` | 匯率（法幣 open.er-api.com、加密貨幣 CoinGecko，含快取與備用匯率） |
| `src/GeminiService.php` | AI 資產健檢（選用） |
| `assets/` | 樣式（深色）、圖示、Chart.js |
| `scripts/` | 命令列工具（產生密碼雜湊、搬移舊加密貨幣資料） |
| `sql/` | `cleanup_keep_owner.sql`：只留自己的資料、刪除其他使用者 |

## 設定

1. 複製 `.env.example` 成 `.env`，填資料庫連線。
2. 執行 `php scripts/hash_password.php`，把印出的 `APP_PASSWORD_HASH` 貼進 `.env`。
3. `OWNER_USER_ID` 填你在 `users` 表的 id（沿用舊資料）。
4. 資料庫結構不需要調整（程式已對應 `ledger_id` 與「名稱＋幣別」的帳戶唯一鍵）。
5. 舊的加密貨幣持倉（`crypto_holdings`）要併進一般帳戶：先跑 `php scripts/migrate_crypto_to_accounts.php` 看結果，沒問題再加 `--apply`。
6. 選用：要刪除其他使用者的資料，先備份資料庫，再到 phpMyAdmin 執行 `sql/cleanup_keep_owner.sql`（第一行改成自己的 id）。

## 部署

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

## 主幣別

所有金額換算成新台幣（TWD）顯示。
