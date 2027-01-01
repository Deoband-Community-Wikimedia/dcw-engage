-- Totals-only projects: bank interest, spending from earlier underspend, and spending in the later year.
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `past_interest_paise` bigint(20) DEFAULT NULL;
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `past_carried_in_paise` bigint(20) DEFAULT NULL;
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `past_later_year_paise` bigint(20) DEFAULT NULL;
