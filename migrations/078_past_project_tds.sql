-- Totals-only projects from May 2025 had TDS deducted from the grant.
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `past_tds_paise` bigint(20) DEFAULT NULL;
