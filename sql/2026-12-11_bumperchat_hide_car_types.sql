-- Bumperchat settings: "Hide car types" (google_users.hide_car_types).
-- 1 = the user does not see the make + colour badges of other cars (My chats, chat view).
-- 0 = shown (default, unchanged behaviour).
--
-- Written for MySQL 8.0. Run ONCE (phpMyAdmin, SQL tab). Optional: until it has run, the
-- choice is kept for the current login session only.
-- If a line says "Duplicate column name", that part is already there: skip it.
-- google_users_deleted gets the same column, so a deleted account keeps it.

ALTER TABLE google_users
  ADD COLUMN IF NOT EXISTS hide_car_types TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE google_users_deleted
  ADD COLUMN IF NOT EXISTS hide_car_types TINYINT(1) NOT NULL DEFAULT 0;

-- MySQL alternative if ADD COLUMN IF NOT EXISTS is not supported:
-- ALTER TABLE google_users ADD COLUMN hide_car_types TINYINT(1) NOT NULL DEFAULT 0;
-- ALTER TABLE google_users_deleted ADD COLUMN hide_car_types TINYINT(1) NOT NULL DEFAULT 0;
