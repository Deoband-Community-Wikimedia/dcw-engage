-- Voucher choice, and what a prize receipt needs. Run after contest_claims. Safe to run twice.
ALTER TABLE `contest_winners`
  ADD COLUMN IF NOT EXISTS `voucher_brand` varchar(40) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `upi_masked` varchar(120) DEFAULT NULL;
-- Unsent vouchers: the winner now has to choose one first.
UPDATE `contest_winners` SET `status` = 'awaiting_details' WHERE `prize_type` = 'voucher' AND `status` = 'ready' AND `voucher_brand` IS NULL;
