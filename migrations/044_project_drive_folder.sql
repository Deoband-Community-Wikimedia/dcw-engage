-- Project ledger: receipts move to a Google Drive folder per project. Safe to re-run.
ALTER TABLE `finance_projects` ADD COLUMN IF NOT EXISTS `drive_url` varchar(500) NOT NULL DEFAULT '';
UPDATE `finance_expenses` SET `receipt_status` = CASE `receipt_status`
  WHEN 'Receipt provided' THEN 'Uploaded to Drive' WHEN 'No receipt' THEN 'Not available' ELSE 'Pending' END
  WHERE `receipt_status` NOT IN ('Pending', 'Uploaded to Drive', 'Not available');
