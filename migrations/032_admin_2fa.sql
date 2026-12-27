-- Two-factor sign-in (TOTP) for staff. See includes/totp.php and models/TwoFactorModel.php.
-- Run once on an install that already has admin_users. A fresh install gets this from database.sql.
-- Needs security.field_encryption_key in config.php: the authenticator secret is stored encrypted with it.

-- One row per staff account that has two-factor on. No row = off. The secret is AES-256-GCM encrypted
-- (includes/crypto.php); last_step is the newest 30-second step already accepted, so a code cannot be used twice.
CREATE TABLE IF NOT EXISTS `admin_2fa` (
  `admin_id` int(11) NOT NULL,
  `secret_enc` varbinary(255) NOT NULL,
  `last_step` bigint(20) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`admin_id`),
  CONSTRAINT `fk_admin_2fa_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ten single-use recovery codes per account, for a lost phone. Only a keyed hash is stored, never the code.
CREATE TABLE IF NOT EXISTS `admin_recovery_codes` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_recovery_code` (`admin_id`,`code_hash`),
  CONSTRAINT `fk_admin_recovery_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
