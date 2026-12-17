-- Photo contests, step 1: import from a Commons category and size screening.
ALTER TABLE contests ADD COLUMN `type` enum('article','photo') NOT NULL DEFAULT 'article';

CREATE TABLE IF NOT EXISTS `photo_contest_settings` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `category` varchar(255) NOT NULL,
  `min_bytes` int(10) UNSIGNED NOT NULL DEFAULT 2000000,
  PRIMARY KEY (`contest_id`),
  CONSTRAINT `fk_pcs_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_photos` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `page_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `uploader` varchar(255) NOT NULL,
  `uploaded_at` datetime NOT NULL,          -- first upload, UTC
  `bytes` int(10) UNSIGNED NOT NULL,        -- version as it stood at the deadline
  `width` int(10) UNSIGNED NOT NULL,
  `height` int(10) UNSIGNED NOT NULL,
  `thumb_url` varchar(1000) NOT NULL,
  `page_url` varchar(1000) NOT NULL,
  `flag` varchar(100) DEFAULT NULL,         -- why screening flagged it
  `decision` enum('auto','removed','kept') NOT NULL DEFAULT 'auto',
  `decided_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contest_photo` (`contest_id`,`page_id`),
  CONSTRAINT `fk_cph_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
