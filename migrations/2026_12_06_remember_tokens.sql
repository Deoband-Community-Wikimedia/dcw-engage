-- "Keep me signed in": one row per remembered device (organizer or member). See includes/remember.php.
--
--   user_type       'admin' (user_id = admin_users.id) or 'member' (user_id = members.id).
--                   No foreign key, because two different tables are referenced.
--   selector        public half of the cookie; looked up here. Unique.
--   validator_hash  SHA-256 of the secret half of the cookie. The secret itself is never stored.
--   pw_stamp        the account's password stamp when the device was remembered
--                   (admin_users.password_changed_at / members.password_set_at). A changed password makes the
--                   token useless, because it no longer matches.
--   expires_at      about 6 months after last use; moved forward on use (at most once a day).
-- All dates are UTC. Expired rows are removed whenever someone ticks "Keep me signed in".
-- Safe to run twice.

CREATE TABLE IF NOT EXISTS `remember_tokens` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_type` enum('admin','member') NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `selector` char(24) NOT NULL,
  `validator_hash` char(64) NOT NULL,
  `pw_stamp` varchar(32) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `last_used_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_remember_selector` (`selector`),
  KEY `idx_remember_user` (`user_type`,`user_id`),
  KEY `idx_remember_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
