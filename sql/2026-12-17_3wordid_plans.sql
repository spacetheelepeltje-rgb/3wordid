-- 3WordID plans (3wid_credit.php, php/payments/3wordid_plans.json).
-- Stores until when a paid plan is valid on the account. Payments themselves are
-- logged in the existing payments / payment_events tables (no change needed).
--
-- Run ONCE (MySQL Workbench or the mysql command line). Until it has run, paying
-- still works: max_3wids is set and the payment row gets paid_at / period_end;
-- only google_users.paid_until is not filled in.
-- If a line gives "Duplicate column name", that column is already there: skip it.

ALTER TABLE google_users ADD COLUMN paid_until DATETIME NULL DEFAULT NULL;
ALTER TABLE google_users_deleted ADD COLUMN paid_until DATETIME NULL DEFAULT NULL;

-- Check:
-- SHOW COLUMNS FROM google_users LIKE 'paid_until';
