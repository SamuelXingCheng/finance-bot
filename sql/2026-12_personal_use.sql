-- 改成個人使用後需要的資料庫調整（執行一次即可）
-- 1. 允許帳戶類型 Crypto（若 type 原本是 ENUM，這行會改成 VARCHAR；原本就是 VARCHAR 也可安全執行）
ALTER TABLE accounts MODIFY type VARCHAR(20) NOT NULL DEFAULT 'Cash';

-- 以下資料表已不再使用，資料保留不動。確認不需要後可自行備份再刪除：
--   transactions, gemini_tasks, api_usage_logs, crypto_transactions
--   users 表的 line_user_id / bmc_email / is_premium / premium_expire_date / is_onboarded 等欄位
