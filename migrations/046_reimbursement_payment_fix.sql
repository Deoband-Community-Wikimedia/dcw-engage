-- Marks a failed payment waiting for the applicant to correct payout details.
ALTER TABLE `reimbursement_requests`
  ADD COLUMN IF NOT EXISTS `payment_fix` tinyint(1) NOT NULL DEFAULT 0 AFTER `status`;
