# 個人資產管理

自己用的資產管理網頁：記錄各帳戶（現金、股票、債券、加密貨幣、負債）的餘額快照，換算成新台幣，畫出淨值趨勢與資產配置。

> 原本的 LINE Bot、口語／語音記帳、網頁收支記帳、會員方案與付款、獨立的加密貨幣頁，完整保存在 `archive/line-bot-saas` 分支。

## 結構

| 路徑 | 說明 |
| --- | --- |
| `api.php` | API 入口（登入、帳戶、快照、淨值歷史、AI 健檢） |
| `config.php` | 讀取 `.env` |
| `src/AuthService.php` | 單一使用者密碼登入與 token |
| `src/AssetService.php` | 帳戶、快照、淨值計算 |
| `src/ExchangeRateService.php` | 匯率（法幣 open.er-api.com、加密貨幣 CoinGecko，含快取與備用匯率） |
| `src/GeminiService.php` | AI 資產健檢（選用） |
| `index.html`、`assets/` | 前端（Vue 3 與 Chart.js 已放在 `assets/vendor`，不需打包） |
| `scripts/` | 命令列工具（產生密碼雜湊、搬移舊加密貨幣資料） |
| `sql/` | 資料庫調整 |

## 設定

1. 複製 `.env.example` 成 `.env`，填資料庫連線。
2. 執行 `php scripts/hash_password.php`，把印出的 `APP_PASSWORD_HASH` 和 `APP_SECRET` 貼進 `.env`。
3. `OWNER_USER_ID` 填你在 `users` 表的 id（沿用舊資料）。
4. 執行一次 `sql/2026-12_personal_use.sql`。
5. 舊的加密貨幣交易要併進一般帳戶：先跑 `php scripts/migrate_crypto_to_accounts.php` 看結果，沒問題再加 `--apply`。

## 部署

不需要 Node.js，也不需要打包。把整個倉庫（`.git` 除外）用 SFTP 或 rsync 傳到主機的網站資料夾即可，例如：

```bash
rsync -av --exclude .git --exclude .env ./ user@主機:/網站資料夾/
```

`index.html` 和 `api.php` 要在同一個資料夾。`.env` 只放在主機上，不要覆蓋。
Apache 主機會依 `.htaccess` 擋掉 `.env`、`src/`、`scripts/`、`sql/` 的網址存取；Nginx 主機請自行設定同樣的規則。

## 主幣別

所有金額換算成新台幣（TWD）顯示。
