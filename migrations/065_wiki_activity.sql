-- Wikimedia activity for members with a verified username. Safe to re-run.
-- Days are UTC. Also add these to database.sql for fresh installs.

CREATE TABLE IF NOT EXISTS `wiki_activity_members` (
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `global_edits` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `complete` tinyint(1) NOT NULL DEFAULT 0,   -- 0 = at least one wiki failed on the last run
  `fetched_at` datetime NOT NULL,
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Edit count per wiki at the last successful fetch: unchanged means nothing new to fetch.
CREATE TABLE IF NOT EXISTS `wiki_activity_wikis` (
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(64) NOT NULL,
  `editcount` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`member_id`,`wiki`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_activity_daily` (
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(64) NOT NULL,
  `day` date NOT NULL,
  `edits` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`member_id`,`wiki`,`day`),
  KEY `idx_wad_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
