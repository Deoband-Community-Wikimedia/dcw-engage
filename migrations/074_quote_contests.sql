-- Wikiquote contests: a third contest type, with a minimum length for the introduction of a new page.
ALTER TABLE `contests` MODIFY `type` enum('article','photo','quote') NOT NULL DEFAULT 'article';
ALTER TABLE `contests` ADD COLUMN IF NOT EXISTS `min_intro_words` int(10) UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `contest_pages` ADD COLUMN IF NOT EXISTS `intro_words` int(10) UNSIGNED DEFAULT NULL;
