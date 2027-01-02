-- Fund requests carry an activity's first and last day, and the dates finance approves.
ALTER TABLE `finance_fund_requests` ADD COLUMN IF NOT EXISTS `planned_to` date DEFAULT NULL;
ALTER TABLE `finance_fund_requests` ADD COLUMN IF NOT EXISTS `approved_from` date DEFAULT NULL;
ALTER TABLE `finance_fund_requests` ADD COLUMN IF NOT EXISTS `approved_to` date DEFAULT NULL;
