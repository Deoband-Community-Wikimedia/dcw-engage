-- Project ledger: the total WMF approved, entered on the project itself. Safe to re-run.
ALTER TABLE `finance_projects`
  ADD COLUMN IF NOT EXISTS `approved_total_paise` bigint(20) DEFAULT NULL AFTER `original_ends_on`;
