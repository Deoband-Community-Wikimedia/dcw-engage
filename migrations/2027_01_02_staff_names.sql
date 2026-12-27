-- Names for team members. Safe to re-run.
ALTER TABLE `admin_users` ADD COLUMN IF NOT EXISTS `name` varchar(100) NOT NULL DEFAULT '';
ALTER TABLE `admin_invites` ADD COLUMN IF NOT EXISTS `name` varchar(100) NOT NULL DEFAULT '';
