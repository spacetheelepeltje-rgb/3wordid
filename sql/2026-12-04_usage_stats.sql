-- Usage logging for 3wordID and Bumperchat (admin graph page 3wid_usage.php).
-- Run this ONCE on the database (for example in phpMyAdmin, SQL tab).
-- Safe to run again: nothing changes if the tables already exist.
--
-- No IP addresses and no user agents are stored. Logged-in users are counted once per day
-- with a hash made with that day's random salt; those rows and salts are deleted after 2 days.
-- Until these tables exist, the logging does nothing and no page is affected.

-- Daily totals: one row per day / site ('3wordid' | 'bumperchat') / metric
-- metrics: requests, polls, messages, active_users, php_ms, page:<type>
CREATE TABLE IF NOT EXISTS usage_daily (
    day DATE NOT NULL,
    site VARCHAR(16) NOT NULL,
    metric VARCHAR(40) NOT NULL,
    value BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, site, metric)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Distinct logged-in users per day and site (hashed with the daily salt). Pruned after 2 days.
CREATE TABLE IF NOT EXISTS usage_active (
    day DATE NOT NULL,
    site VARCHAR(16) NOT NULL,
    user_hash CHAR(64) NOT NULL,
    PRIMARY KEY (day, site, user_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One random salt per day for the hashes above. Pruned after 2 days.
CREATE TABLE IF NOT EXISTS usage_daily_salt (
    day DATE NOT NULL,
    salt CHAR(64) NOT NULL,
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
