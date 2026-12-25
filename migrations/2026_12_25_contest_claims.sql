-- Winner emails and private prize links (models/ContestClaim.php). Safe to run twice.
ALTER TABLE `contest_participants` ADD COLUMN IF NOT EXISTS `notify_email` varbinary(512) DEFAULT NULL;
ALTER TABLE `contest_winners`
  ADD COLUMN IF NOT EXISTS `notify_email` varbinary(512) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `claim_token_hash` char(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `claim_expires_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `notified_at` datetime DEFAULT NULL;
