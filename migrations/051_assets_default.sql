-- ============================================================================
-- Gadgets: overdue recalls and "default"
-- Run once on an install that already ran assets_chat.sql. Safe to run twice (CREATE TABLE IF NOT EXISTS).
--
-- One row per loan at most. The daily job adds a row with status 'Flagged' when a recalled gadget is still with its holder
-- 3 days after the due date (only for loans accepted under agreement version 3 or later). Staff then decide:
--   Flagged   -> Defaulted   staff confirmed it (reason required). Blocks new loans and pickups. Recorded on the member's profile.
--   Flagged   -> Dismissed   staff decided it is not a default
--   Defaulted -> Cleared     staff lifted it after the member wrote to DCW Support (note required). A default never expires by itself.
-- ============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `asset_defaults` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `recall_id` int(11) DEFAULT NULL,
  `member_id` varchar(40) NOT NULL,
  `status` enum('Flagged','Defaulted','Dismissed','Cleared') NOT NULL DEFAULT 'Flagged',
  `flagged_at` datetime NOT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decided_by` varchar(255) DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `cleared_at` datetime DEFAULT NULL,
  `cleared_by` varchar(255) DEFAULT NULL,
  `clear_note` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_default_loan` (`loan_id`),
  KEY `idx_default_member` (`member_id`,`status`),
  KEY `idx_default_status` (`status`),
  CONSTRAINT `fk_asset_defaults_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
