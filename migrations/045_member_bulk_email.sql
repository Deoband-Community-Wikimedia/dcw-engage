-- Bulk email to members: one row per message, one row per recipient. Sent slowly by cron/send_member_bulk.php.
CREATE TABLE IF NOT EXISTS `member_bulk_emails` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `subject` varchar(150) NOT NULL,
  `body` text NOT NULL,
  `audience` varchar(20) NOT NULL,
  `created_by` varchar(190) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` enum('queued','done','cancelled') NOT NULL DEFAULT 'queued',
  `total` int(10) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_bulk_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_bulk_recipients` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bulk_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `email` varchar(190) NOT NULL,
  `name` varchar(190) NOT NULL DEFAULT '',
  `status` enum('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bulk_email` (`bulk_id`,`email`),
  KEY `idx_bulk_status` (`bulk_id`,`status`),
  CONSTRAINT `member_bulk_recipients_ibfk_1` FOREIGN KEY (`bulk_id`) REFERENCES `member_bulk_emails` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
