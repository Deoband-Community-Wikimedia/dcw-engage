-- ============================================================
-- Gadgets: recalls, pickups and the recall chat.   Save as migrations/050_assets_chat.sql
--
-- Run on an install that already has the gadget tables (assets.sql), whether or not assets_phase3.sql and
-- assets_phase3b.sql were ever run. Every step checks before it changes anything, so it is safe to run
-- twice and safe after a half-finished earlier attempt. A fresh install does NOT run this: it uses
-- database.sql (see database_assets_chat_section.sql).
--
-- What it does
--   1. Makes sure the phase 3 / 3b columns and asset_loan_messages exist (fixes installs that skipped a step).
--   2. Adds custodian_member_id / custody_since to asset_loans.
--   3. Creates asset_recalls, asset_pickups, asset_message_reads.
--   4. Adds recall_id, pickup_id, is_internal, hidden_* to asset_loan_messages and widens `sender`.
--   5. Backfills: one recall per loan that has recall columns set, one pickup per set picker, then links messages.
--   6. DELETES messages that belong to no current recall (chats of recalls that were cancelled earlier).
--   7. Makes asset_loan_messages.recall_id NOT NULL.
--
-- Not done here, on purpose (a later release, once the code no longer reads them):
--   * handover_proposal, picker_member_id, pickup_note, pickup_set_at stay on asset_loans. handover_proposal is NOT
--     copied anywhere: it was only "the holder's latest message", and the chat now holds it.
--   * `member` stays in the sender enum. AssetModel treats it as holder.
--
-- Take a backup first. Step 6 is not reversible.
-- Run it through the mysql client or phpMyAdmin (both understand DELIMITER).
-- ============================================================

SET NAMES utf8mb4;

DELIMITER $$

DROP PROCEDURE IF EXISTS asset_add_column$$
CREATE PROCEDURE asset_add_column(IN t VARCHAR(64), IN c VARCHAR(64), IN def TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = t AND COLUMN_NAME = c) THEN
    SET @asset_sql = CONCAT('ALTER TABLE `', t, '` ADD COLUMN `', c, '` ', def);
    PREPARE asset_st FROM @asset_sql; EXECUTE asset_st; DEALLOCATE PREPARE asset_st;
  END IF;
END$$

DROP PROCEDURE IF EXISTS asset_add_index$$
CREATE PROCEDURE asset_add_index(IN t VARCHAR(64), IN i VARCHAR(64), IN cols TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = t AND INDEX_NAME = i) THEN
    SET @asset_sql = CONCAT('ALTER TABLE `', t, '` ADD KEY `', i, '` (', cols, ')');
    PREPARE asset_st FROM @asset_sql; EXECUTE asset_st; DEALLOCATE PREPARE asset_st;
  END IF;
END$$

DROP PROCEDURE IF EXISTS asset_add_fk$$
CREATE PROCEDURE asset_add_fk(IN t VARCHAR(64), IN fk VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = t AND CONSTRAINT_NAME = fk
                    AND CONSTRAINT_TYPE = 'FOREIGN KEY') THEN
    SET @asset_sql = CONCAT('ALTER TABLE `', t, '` ADD CONSTRAINT `', fk, '` ', ddl);
    PREPARE asset_st FROM @asset_sql; EXECUTE asset_st; DEALLOCATE PREPARE asset_st;
  END IF;
END$$

DELIMITER ;

-- ---- 1. Earlier phases, in case a step was skipped ---------------------------------------------------
CALL asset_add_column('asset_loans', 'handover_proposal', 'varchar(300) DEFAULT NULL');
CALL asset_add_column('asset_loans', 'picker_member_id',  'varchar(40) DEFAULT NULL');
CALL asset_add_column('asset_loans', 'pickup_note',       'varchar(300) DEFAULT NULL');
CALL asset_add_column('asset_loans', 'pickup_set_at',     'datetime DEFAULT NULL');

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

-- ---- 2. Custody ----------------------------------------------------------------------------------------
CALL asset_add_column('asset_loans', 'custodian_member_id', 'varchar(40) DEFAULT NULL');
CALL asset_add_column('asset_loans', 'custody_since',       'datetime DEFAULT NULL');
CALL asset_add_index('asset_loans', 'idx_loan_custodian', '`custodian_member_id`');

-- ---- 3. New tables ---------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `asset_recalls` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `reason` varchar(30) NOT NULL,
  `requested_at` datetime NOT NULL,
  `requested_by` varchar(255) NOT NULL,
  `due_on` date NOT NULL,
  `status` enum('Open','Completed','Cancelled') NOT NULL DEFAULT 'Open',
  `closed_at` datetime DEFAULT NULL,
  `purged_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_recall_loan` (`loan_id`,`status`),
  KEY `idx_recall_purge` (`status`,`closed_at`,`purged_at`),
  CONSTRAINT `fk_asset_recalls_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_pickups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `recall_id` int(11) NOT NULL,
  `loan_id` int(11) NOT NULL,
  `picker_member_id` varchar(40) NOT NULL,
  `note` varchar(300) NOT NULL DEFAULT '',
  `status` enum('Assigned','Accepted','Declined','Collected','Delivered','Cleared','Reversed') NOT NULL DEFAULT 'Assigned',
  `open_recall_id` int(11) DEFAULT NULL,
  `assigned_by` varchar(255) NOT NULL,
  `assigned_at` datetime NOT NULL,
  `responded_at` datetime DEFAULT NULL,
  `decline_note` varchar(300) DEFAULT NULL,
  `handed_over_at` datetime DEFAULT NULL,
  `collected_at` datetime DEFAULT NULL,
  `collected_condition` enum('New','Good','Fair','Needs repair','Damaged') DEFAULT NULL,
  `collected_agreement_version` smallint(5) UNSIGNED DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `closed_by` varchar(255) DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pickup_open_recall` (`open_recall_id`),
  KEY `idx_pickup_picker` (`picker_member_id`,`status`),
  KEY `idx_pickup_loan` (`loan_id`),
  CONSTRAINT `fk_asset_pickups_recall` FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_asset_pickups_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_message_reads` (
  `recall_id` int(11) NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `last_read_message_id` int(11) NOT NULL DEFAULT 0,
  `last_notified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`recall_id`,`member_id`),
  CONSTRAINT `fk_asset_reads_recall` FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- 4. Messages: new columns, wider sender --------------------------------------------------------
-- Existing `staff` and `member` rows stay valid. Re-running this MODIFY changes nothing.
ALTER TABLE `asset_loan_messages`
  MODIFY COLUMN `sender` enum('staff','member','holder','picker','system') NOT NULL;

CALL asset_add_column('asset_loan_messages', 'recall_id',   'int(11) DEFAULT NULL AFTER `loan_id`');
CALL asset_add_column('asset_loan_messages', 'pickup_id',   'int(11) DEFAULT NULL AFTER `recall_id`');
CALL asset_add_column('asset_loan_messages', 'is_internal', 'tinyint(1) NOT NULL DEFAULT 0');
CALL asset_add_column('asset_loan_messages', 'hidden_at',   'datetime DEFAULT NULL');
CALL asset_add_column('asset_loan_messages', 'hidden_by',   'varchar(255) DEFAULT NULL');
CALL asset_add_index('asset_loan_messages', 'idx_recall_msg', '`recall_id`,`id`');
CALL asset_add_index('asset_loan_messages', 'idx_pickup_msg', '`pickup_id`,`id`');

-- ---- 5. Backfill -------------------------------------------------------------------------------------------
-- One recall per loan whose recall columns are set (open recalls, and recalls on loans that were then returned).
INSERT INTO `asset_recalls` (`loan_id`, `reason`, `requested_at`, `requested_by`, `due_on`, `status`, `closed_at`)
SELECT l.`id`,
       COALESCE(l.`recall_reason`, 'unknown'),
       l.`recall_requested_at`,
       COALESCE(l.`recall_requested_by`, 'unknown'),
       COALESCE(l.`recall_due_on`, DATE(l.`recall_requested_at`)),
       IF(l.`status` = 'Returned', 'Completed', 'Open'),
       IF(l.`status` = 'Returned', COALESCE(l.`returned_at`, l.`updated_at`), NULL)
  FROM `asset_loans` l
 WHERE l.`recall_requested_at` IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM `asset_recalls` r WHERE r.`loan_id` = l.`id` AND r.`requested_at` = l.`recall_requested_at`);

-- Messages written since that recall began belong to it. Older ones came from recalls that were cancelled.
UPDATE `asset_loan_messages` m
  JOIN `asset_recalls` r ON r.`loan_id` = m.`loan_id`
   SET m.`recall_id` = r.`id`
 WHERE m.`recall_id` IS NULL AND m.`created_at` >= r.`requested_at`;

-- One pickup per set picker. Status Assigned (nobody has accepted under the old flow); Delivered if the loan was returned.
INSERT INTO `asset_pickups` (`recall_id`, `loan_id`, `picker_member_id`, `note`, `status`, `open_recall_id`,
                             `assigned_by`, `assigned_at`, `delivered_at`)
SELECT r.`id`, l.`id`, l.`picker_member_id`, COALESCE(l.`pickup_note`, ''),
       IF(l.`status` = 'Returned', 'Delivered', 'Assigned'),
       IF(l.`status` = 'Returned', NULL, r.`id`),
       'migration', COALESCE(l.`pickup_set_at`, UTC_TIMESTAMP()),
       IF(l.`status` = 'Returned', l.`returned_at`, NULL)
  FROM `asset_loans` l
  JOIN `asset_recalls` r ON r.`loan_id` = l.`id` AND r.`requested_at` = l.`recall_requested_at`
 WHERE l.`picker_member_id` IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM `asset_pickups` p WHERE p.`recall_id` = r.`id`);

-- Messages from the moment the picker was set are the shared thread. Earlier ones stay holder-and-DCW only.
UPDATE `asset_loan_messages` m
  JOIN `asset_pickups` p ON p.`recall_id` = m.`recall_id`
   SET m.`pickup_id` = p.`id`
 WHERE m.`pickup_id` IS NULL AND m.`recall_id` IS NOT NULL AND m.`created_at` >= p.`assigned_at`;

-- ---- 6. Remove chats that belong to no current recall (NOT reversible) -------------------------------------
DELETE FROM `asset_loan_messages` WHERE `recall_id` IS NULL;

-- ---- 7. Lock it down -----------------------------------------------------------------------------------------------
ALTER TABLE `asset_loan_messages` MODIFY COLUMN `recall_id` int(11) NOT NULL;
CALL asset_add_fk('asset_loan_messages', 'fk_asset_loan_msg_recall', 'FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE');
CALL asset_add_fk('asset_loan_messages', 'fk_asset_loan_msg_pickup', 'FOREIGN KEY (`pickup_id`) REFERENCES `asset_pickups` (`id`) ON DELETE SET NULL');

DROP PROCEDURE IF EXISTS asset_add_column;
DROP PROCEDURE IF EXISTS asset_add_index;
DROP PROCEDURE IF EXISTS asset_add_fk;

-- ---- Check afterwards (should return 0, 0) -------------------------------------------------------------------------
SELECT (SELECT COUNT(*) FROM asset_loan_messages WHERE recall_id IS NULL) AS messages_without_recall,
       (SELECT COUNT(*) FROM asset_loans l WHERE l.recall_requested_at IS NOT NULL AND l.status <> 'Returned'
           AND NOT EXISTS (SELECT 1 FROM asset_recalls r WHERE r.loan_id = l.id AND r.status = 'Open')) AS open_recalls_missing;
