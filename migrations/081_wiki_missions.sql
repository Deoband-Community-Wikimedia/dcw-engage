CREATE TABLE IF NOT EXISTS `wiki_missions` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `title` varchar(200) NOT NULL,
  `kind` enum('label','statement','commons') NOT NULL,
  `lang` varchar(8) NOT NULL,
  `property` varchar(12) NOT NULL DEFAULT '',
  `items` mediumtext NOT NULL,              -- JSON: Q or M id => name
  `points` int(10) UNSIGNED NOT NULL,
  `ends_on` date NOT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `closed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `wiki_mission_entries` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `mission_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `item` varchar(20) NOT NULL,
  `revid` bigint(20) UNSIGNED NOT NULL,
  `edited_at` datetime NOT NULL,            -- UTC
  `status` enum('waiting','approved','rejected') NOT NULL DEFAULT 'waiting',
  `reviewed_by` varchar(255) DEFAULT NULL,
  UNIQUE KEY `uniq_wme` (`mission_id`,`item`,`member_id`),
  KEY `idx_wme_member` (`member_id`),
  CONSTRAINT `fk_wme_mission` FOREIGN KEY (`mission_id`) REFERENCES `wiki_missions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Carries the points of accepted mission edits. Inactive, so it can't be awarded or claimed by hand.
INSERT IGNORE INTO `activity_types` (`code`,`name`,`category`,`points`,`is_active`)
VALUES ('wiki_mission','Wiki mission edit','contribute',1,0);
