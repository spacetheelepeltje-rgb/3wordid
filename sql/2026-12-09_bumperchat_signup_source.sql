-- Bumperchat: remember where an account was created (google_users.signup_source).
-- 'bumperchat' = created on Bumperchat ("Create account" on the Bumperchat login,
-- "Register for a reply", or a new Google account through Bumperchat). NULL = not recorded,
-- then the origin is read from what the account owns, as before.
--
-- Written for MySQL 8.0. Run ONCE (phpMyAdmin, SQL tab). Optional: until it has run, the code
-- does not use the column; the session that created the account still lands in Bumperchat,
-- but a later login of an account without a plate is read as a 3wordID account.
-- If a line says "Duplicate column name", that part is already there: skip it.
-- google_users_deleted gets the same column, so a deleted account keeps it.

ALTER TABLE google_users
  ADD COLUMN IF NOT EXISTS signup_source VARCHAR(16) NULL DEFAULT NULL;

ALTER TABLE google_users_deleted
  ADD COLUMN IF NOT EXISTS signup_source VARCHAR(16) NULL DEFAULT NULL;

-- MySQL alternative if ADD COLUMN IF NOT EXISTS is not supported:
-- ALTER TABLE google_users ADD COLUMN signup_source VARCHAR(16) NULL DEFAULT NULL;
-- ALTER TABLE google_users_deleted ADD COLUMN signup_source VARCHAR(16) NULL DEFAULT NULL;
