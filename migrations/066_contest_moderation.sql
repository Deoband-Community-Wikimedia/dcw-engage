-- People stopped from a writing contest. contest_id NULL: every writing contest not yet over when it was made.
-- Lifting keeps the row, so who did what stays on record.
CREATE TABLE IF NOT EXISTS `contest_blocks` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `contest_id` int(10) UNSIGNED DEFAULT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `blocked_by` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL,              -- UTC, like the contest dates
  `lifted_by` varchar(255) DEFAULT NULL,
  `lifted_at` datetime DEFAULT NULL,
  KEY `idx_cb_person` (`member_id`),
  KEY `idx_cb_name` (`username`),
  CONSTRAINT `fk_cb_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Questions sent to participants through Engage. The address itself is never stored here.
CREATE TABLE IF NOT EXISTS `contest_messages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `subject` varchar(150) NOT NULL,
  `body` text NOT NULL,
  `sent_by` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL,
  KEY `idx_cm_person` (`contest_id`,`member_id`),
  CONSTRAINT `fk_cm_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
