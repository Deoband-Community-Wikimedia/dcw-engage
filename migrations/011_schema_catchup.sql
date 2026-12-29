-- Schema catch-up for installs created before these changes.

-- ---- forms ----------------------------------------------------------------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'forms' AND COLUMN_NAME = 'deadline_at') = 0,
            'ALTER TABLE `forms` ADD COLUMN `deadline_at` DATETIME NULL DEFAULT NULL AFTER `is_active`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---- email_verifications --------------------------------------------------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_verifications' AND COLUMN_NAME = 'name') = 0,
            'ALTER TABLE `email_verifications` ADD COLUMN `name` VARCHAR(150) NULL DEFAULT NULL AFTER `email`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

ALTER TABLE `email_verifications` MODIFY `form_id` INT NULL DEFAULT NULL;

-- ---- admin_users / admin_invites ------------------------------------------
ALTER TABLE `admin_users` MODIFY `role` VARCHAR(50) NOT NULL DEFAULT 'organizer';

ALTER TABLE `admin_invites` MODIFY `role` VARCHAR(50) NOT NULL DEFAULT 'organizer';

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_invites' AND COLUMN_NAME = 'roles') = 0,
            'ALTER TABLE `admin_invites` ADD COLUMN `roles` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `role`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_invites' AND COLUMN_NAME = 'chapters') = 0,
            'ALTER TABLE `admin_invites` ADD COLUMN `chapters` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `roles`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---- applications ---------------------------------------------------------
ALTER TABLE `applications`
    MODIFY `status` ENUM('Draft','New','Under Review','Accepted','Rejected','Discarded') DEFAULT 'New';

-- ---- reimbursement_requests -----------------------------------------------
ALTER TABLE `reimbursement_requests` MODIFY `reimbursement_form_id` INT NULL DEFAULT NULL;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'event_name') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `event_name` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `applicant_name`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'event_date') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `event_date` DATE NULL DEFAULT NULL AFTER `event_name`',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'receipts_downloaded_at') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `receipts_downloaded_at` DATETIME NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'approved_amount_paise') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `approved_amount_paise` INT UNSIGNED NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'approved_amount_note') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `approved_amount_note` VARCHAR(500) NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'paid_amount_paise') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `paid_amount_paise` INT UNSIGNED NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'paid_amount_note') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `paid_amount_note` VARCHAR(500) NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'sent_back_by') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `sent_back_by` VARCHAR(255) NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'sent_back_at') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `sent_back_at` DATETIME NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reimbursement_requests' AND COLUMN_NAME = 'sent_back_note') = 0,
            'ALTER TABLE `reimbursement_requests` ADD COLUMN `sent_back_note` VARCHAR(1000) NULL DEFAULT NULL',
            'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Status values, including 'Info Requested' which the model already uses.
ALTER TABLE `reimbursement_requests`
    MODIFY `status` ENUM('Submitted','Under Review','Rejected','Approved for Payment','Paid','Payment Failed','Discarded','Info Requested')
    NOT NULL DEFAULT 'Submitted';
