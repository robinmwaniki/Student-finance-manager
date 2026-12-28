-- Apply once to an existing legacy MySQL/MariaDB database before deploying
-- the authentication rate limiter. Safe to re-run.
CREATE TABLE IF NOT EXISTS `auth_rate_limits` (
  `bucket_key` char(64) NOT NULL,
  `attempts` int unsigned NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  PRIMARY KEY (`bucket_key`),
  KEY `idx_auth_rate_limits_window` (`window_started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
