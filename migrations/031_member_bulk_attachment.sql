-- Bulk email to members: an optional PDF per message (#282).
-- The PDF is kept in uploads/bulk_email/ only until the message is done or cancelled, then deleted
-- (models/MemberBulkMailModel.php, cron/send_member_bulk.php). attachment_path is NULL once it is gone.
-- Run once on an install that already has member_bulk_emails. A fresh install gets this from database.sql.
ALTER TABLE `member_bulk_emails`
  ADD COLUMN `attachment_path` varchar(255) DEFAULT NULL,
  ADD COLUMN `attachment_size` int(10) UNSIGNED DEFAULT NULL,
  ADD COLUMN `attachment_sha` char(12) DEFAULT NULL,
  ADD COLUMN `doc_type` varchar(20) NOT NULL DEFAULT '',
  ADD COLUMN `doc_other` varchar(60) NOT NULL DEFAULT '';
