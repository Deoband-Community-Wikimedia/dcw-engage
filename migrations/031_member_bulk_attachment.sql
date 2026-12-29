-- Bulk email to members: an optional PDF per message (#282).
ALTER TABLE `member_bulk_emails`
  ADD COLUMN `attachment_path` varchar(255) DEFAULT NULL,
  ADD COLUMN `attachment_size` int(10) UNSIGNED DEFAULT NULL,
  ADD COLUMN `attachment_sha` char(12) DEFAULT NULL,
  ADD COLUMN `doc_type` varchar(20) NOT NULL DEFAULT '',
  ADD COLUMN `doc_other` varchar(60) NOT NULL DEFAULT '';
