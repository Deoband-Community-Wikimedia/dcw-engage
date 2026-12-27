-- Contests: Wikimedia sign-in, entry-by-entry submission. Run once, after contests_words.sql.
ALTER TABLE `contests` ADD COLUMN `jurors` varchar(1000) NOT NULL DEFAULT '' AFTER `wikis`;
ALTER TABLE `contest_winners` ADD COLUMN `email` varchar(255) DEFAULT NULL AFTER `upi_id`;
