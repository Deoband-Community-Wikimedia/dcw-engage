-- Database-backed rate limiting (admin login, /track, /member/forgot-id).

CREATE TABLE IF NOT EXISTS `rate_limit_hits` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bucket` varchar(32) NOT NULL,
  `key_hash` char(64) NOT NULL,
  `hit_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rate_lookup` (`bucket`,`key_hash`,`hit_at`),
  KEY `idx_rate_hit_at` (`hit_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
