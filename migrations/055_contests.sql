-- Contests (all times UTC). Safe to re-run.
CREATE TABLE IF NOT EXISTS `contests` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` varchar(60) NOT NULL,
  `name` varchar(160) NOT NULL,
  `rules` text NOT NULL,
  `wikis` varchar(500) NOT NULL,               -- domains, space separated
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `min_new_bytes` int(10) UNSIGNED NOT NULL,
  `min_expand_bytes` int(10) UNSIGNED NOT NULL,
  `points_new` smallint(5) UNSIGNED NOT NULL,
  `points_expand` smallint(5) UNSIGNED NOT NULL,
  `status` enum('draft','open','closed') NOT NULL DEFAULT 'draft',
  `created_by` varchar(255) NOT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_contest_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_participants` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `fetched_at` datetime DEFAULT NULL,
  PRIMARY KEY (`contest_id`,`member_id`),
  CONSTRAINT `fk_cp_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_pages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(80) NOT NULL,
  `page_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(500) NOT NULL,
  `is_new` tinyint(1) NOT NULL,
  `bytes` int(11) NOT NULL,
  `decision` enum('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  `comment` varchar(500) DEFAULT NULL,
  `reviewed_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_contest_page` (`contest_id`,`member_id`,`wiki`,`page_id`),
  CONSTRAINT `fk_cpg_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
