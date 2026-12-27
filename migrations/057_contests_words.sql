-- Contests measure words instead of bytes. Run once, after contests.sql.
ALTER TABLE `contests`
  CHANGE `min_new_bytes` `min_new_words` int(10) UNSIGNED NOT NULL,
  CHANGE `min_expand_bytes` `min_expand_words` int(10) UNSIGNED NOT NULL;
ALTER TABLE `contest_pages` CHANGE `bytes` `words` int(11) NOT NULL;

-- Word count of a revision never changes, so each one is fetched only once.
CREATE TABLE IF NOT EXISTS `contest_revision_words` (
  `wiki` varchar(80) NOT NULL,
  `rev_id` bigint UNSIGNED NOT NULL,
  `words` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`wiki`,`rev_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Any contest already created still holds byte limits: reset them.
UPDATE `contests` SET `min_new_words` = 300, `min_expand_words` = 150;
