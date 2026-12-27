-- Members who unsubscribed from bulk announcements (includes/unsubscribe.php, views/unsubscribe.php).
-- Only announcements from /admin/email-bulk are affected, not emails about a member's own account.
-- Run once with:  php bin/migrate.php up      A fresh install gets this from database.sql.
CREATE TABLE IF NOT EXISTS `member_bulk_optout` (
  `member_id` varchar(20) NOT NULL,
  `opted_out_at` datetime NOT NULL,
  `source` varchar(20) NOT NULL DEFAULT 'link',   -- link, one-click or staff
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
