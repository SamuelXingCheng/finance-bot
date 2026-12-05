-- 只保留自己的資料，刪除其他所有使用者與他們的資料。
-- ⚠ 刪除後無法復原。執行前請先在 phpMyAdmin「匯出」整個資料庫備份。
-- 用法：把下一行的 1 改成你在 users 表的 id（與 .env 的 OWNER_USER_ID 相同），再到 phpMyAdmin「SQL」分頁貼上執行。
SET @owner := 1;

START TRANSACTION;

-- 先確認這個 id 存在，不存在就整個停止
SELECT IF(COUNT(*) = 1, 'ok', (SELECT 1 UNION SELECT 2)) AS owner_check FROM users WHERE id = @owner;

-- 各資料表中其他人的資料
DELETE FROM account_balance_history WHERE user_id <> @owner;
DELETE FROM accounts               WHERE user_id <> @owner;
DELETE FROM api_usage_logs         WHERE user_id <> @owner;
DELETE FROM budgets                WHERE user_id <> @owner;
DELETE FROM crypto_futures         WHERE user_id <> @owner;
DELETE FROM crypto_holdings        WHERE user_id <> @owner;
DELETE FROM crypto_import_queue    WHERE user_id <> @owner;
DELETE FROM crypto_snapshots       WHERE user_id <> @owner;
DELETE FROM crypto_transactions    WHERE user_id <> @owner;
DELETE FROM recurring_rules        WHERE user_id <> @owner;
DELETE FROM transactions           WHERE user_id <> @owner;
DELETE FROM user_strategies        WHERE user_id <> @owner;
DELETE FROM ledger_invitations     WHERE inviter_id <> @owner;
DELETE FROM ledger_members         WHERE user_id <> @owner;
DELETE FROM gemini_tasks
  WHERE line_user_id <> COALESCE((SELECT line_user_id FROM users WHERE id = @owner), '');

-- 別人建立的帳本（你若是共用成員，你的資料會保留，只是不再屬於那個帳本）
CREATE TEMPORARY TABLE tmp_other_ledgers AS SELECT id FROM ledgers WHERE owner_id <> @owner;
UPDATE transactions            SET ledger_id = NULL WHERE ledger_id IN (SELECT id FROM tmp_other_ledgers);
UPDATE recurring_rules         SET ledger_id = NULL WHERE ledger_id IN (SELECT id FROM tmp_other_ledgers);
UPDATE accounts                SET ledger_id = NULL, last_updated_at = last_updated_at WHERE ledger_id IN (SELECT id FROM tmp_other_ledgers);
UPDATE account_balance_history SET ledger_id = NULL WHERE ledger_id IN (SELECT id FROM tmp_other_ledgers);
UPDATE users SET active_ledger_id = NULL WHERE id = @owner AND active_ledger_id IN (SELECT id FROM tmp_other_ledgers);
DELETE FROM ledger_invitations WHERE ledger_id IN (SELECT id FROM tmp_other_ledgers);
DELETE FROM ledgers WHERE owner_id <> @owner;
DROP TEMPORARY TABLE tmp_other_ledgers;

-- 最後刪除其他使用者
DELETE FROM users WHERE id <> @owner;

COMMIT;

-- 檢查：每個表剩下幾筆
SELECT 'users' AS t, COUNT(*) AS n FROM users
UNION ALL SELECT 'accounts', COUNT(*) FROM accounts
UNION ALL SELECT 'account_balance_history', COUNT(*) FROM account_balance_history
UNION ALL SELECT 'transactions', COUNT(*) FROM transactions
UNION ALL SELECT 'crypto_transactions', COUNT(*) FROM crypto_transactions
UNION ALL SELECT 'ledgers', COUNT(*) FROM ledgers;
