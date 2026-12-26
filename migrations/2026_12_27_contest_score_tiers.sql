-- Contests: word-count score levels, and references counted per entry. Safe to re-run.
CREATE TABLE IF NOT EXISTS `contest_score_tiers` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `is_new` tinyint(1) NOT NULL,
  `min_words` int(10) UNSIGNED NOT NULL,
  `score` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`contest_id`,`is_new`,`min_words`),
  CONSTRAINT `fk_cst_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- References added by the participant. NULL = entry saved before this rule and not checked since.
ALTER TABLE `contest_pages`
  ADD COLUMN IF NOT EXISTS `refs` int(10) UNSIGNED DEFAULT NULL AFTER `words`;
