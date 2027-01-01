-- A past project recorded by its totals only: past_spent_paise is set, and it has no expense entries.
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `past_spent_paise` bigint(20) DEFAULT NULL;
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `returned_paise` bigint(20) DEFAULT NULL;
