-- A failed payment can be sent back to the applicant to correct payout details.
-- 1 while the claim waits on the applicant for that (status 'Info Requested'), 0 otherwise.
ALTER TABLE `reimbursement_requests`
  ADD COLUMN IF NOT EXISTS `payment_fix` tinyint(1) NOT NULL DEFAULT 0 AFTER `status`;
