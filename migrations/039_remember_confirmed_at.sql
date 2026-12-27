-- When a remembered device last confirmed who it is (UTC). See Auth::requireSensitiveAuth(). Safe to run twice.
ALTER TABLE `remember_tokens` ADD COLUMN IF NOT EXISTS `confirmed_at` datetime DEFAULT NULL;
