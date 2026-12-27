-- Photo contests, steps 2 and 3: jury rounds and results. Run after photo_contests.sql.
ALTER TABLE contest_photos ADD COLUMN `licence` varchar(80) DEFAULT NULL;
ALTER TABLE contest_winners ADD COLUMN `photo_id` int(10) UNSIGNED DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `photo_rounds` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `type` enum('yesno','rating','ranking') NOT NULL,
  `advance` int(10) UNSIGNED NOT NULL DEFAULT 0,   -- how many go through; unused for ranking (the final)
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  PRIMARY KEY (`id`),
  KEY `idx_pr_contest` (`contest_id`),
  CONSTRAINT `fk_pr_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `photo_round_entries` (
  `round_id` int(10) UNSIGNED NOT NULL,
  `photo_id` int(10) UNSIGNED NOT NULL,
  `score` decimal(6,3) DEFAULT NULL,               -- set when the round closes
  `advanced` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`round_id`,`photo_id`),
  CONSTRAINT `fk_pre_round` FOREIGN KEY (`round_id`) REFERENCES `photo_rounds` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pre_photo` FOREIGN KEY (`photo_id`) REFERENCES `contest_photos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `photo_votes` (
  `round_id` int(10) UNSIGNED NOT NULL,
  `photo_id` int(10) UNSIGNED NOT NULL,
  `juror` varchar(255) NOT NULL,                   -- ContestModel::userKey of the Wikimedia username
  `value` tinyint UNSIGNED NOT NULL,               -- yesno 0/1, rating 1-5, ranking = place (1 is best)
  PRIMARY KEY (`round_id`,`photo_id`,`juror`),
  CONSTRAINT `fk_pv_entry` FOREIGN KEY (`round_id`,`photo_id`) REFERENCES `photo_round_entries` (`round_id`,`photo_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
