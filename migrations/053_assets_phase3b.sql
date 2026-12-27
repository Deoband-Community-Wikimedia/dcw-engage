-- Gadgets, Phase 3b: recall conversation and pickup.
-- Run ONCE on an install that already ran assets_phase3.sql. A fresh install gets all of it from database.sql.
-- (MySQL has no ADD COLUMN IF NOT EXISTS: running the ALTER twice gives "Duplicate column name", which is harmless.)

ALTER TABLE `asset_loans`
  ADD COLUMN `picker_member_id` varchar(40) DEFAULT NULL AFTER `handover_proposal`,
  ADD COLUMN `pickup_note` varchar(300) DEFAULT NULL AFTER `picker_member_id`,
  ADD COLUMN `pickup_set_at` datetime DEFAULT NULL AFTER `pickup_note`;

CREATE TABLE IF NOT EXISTS `asset_loan_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `sender` enum('staff','member') NOT NULL,
  `author` varchar(255) NOT NULL,
  `body` varchar(1000) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_loan_msg` (`loan_id`,`id`),
  CONSTRAINT `fk_asset_loan_msg_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
