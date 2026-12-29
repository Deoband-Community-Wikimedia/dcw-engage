-- Gadgets: inventory, loans, recalls, pickups, chat and reports.

-- One row per physical gadget. tag          DCW-LAP-008 style, made by AssetModel.
CREATE TABLE IF NOT EXISTS `assets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tag` varchar(24) NOT NULL,
  `type` varchar(20) NOT NULL,                      -- laptop, projector, audio, camera, tripod, power, cable, other (checked in AssetModel)
  `make_model` varchar(160) NOT NULL,
  `serial_no` varchar(120) DEFAULT NULL,
  `acquired_on` date DEFAULT NULL,
  `cost_paise` int(10) UNSIGNED DEFAULT NULL,
  `funding` varchar(160) DEFAULT NULL,
  `notes` varchar(1000) DEFAULT NULL,
  `images_json` text DEFAULT NULL,                  -- [{"file":"7f3a9c1e5b2d4a60.jpg","alt":"..."}]; first is the cover
  `condition_now` enum('New','Good','Fair','Needs repair','Damaged') NOT NULL DEFAULT 'Good',
  `status` enum('In stock','Reserved','Issued','Return requested','Under repair','Retired','Lost') NOT NULL DEFAULT 'In stock',
  `visibility` enum('public','hidden') NOT NULL DEFAULT 'hidden',
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_asset_tag` (`tag`),
  KEY `idx_asset_status` (`status`,`visibility`),
  KEY `idx_asset_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member asks to borrow a gadget.
CREATE TABLE IF NOT EXISTS `asset_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(12) NOT NULL,               -- e.g. 'AR-7K4N9XQ2'
  `asset_id` int(11) NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `purpose` varchar(1000) NOT NULL,
  `needed_from` date NOT NULL,
  `expected_return` date NOT NULL,
  `eligibility_basis` enum('Conversation Hour','Technical contributor','Active member') NOT NULL,
  `status` enum('Pending','Needs info','Approved','Rejected','Cancelled','Expired','Issued') NOT NULL DEFAULT 'Pending',
  `open_member_id` varchar(40) DEFAULT NULL,
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(1000) DEFAULT NULL,       -- shown to the member
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_asset_request_tracking` (`tracking_id`),
  UNIQUE KEY `uq_asset_request_open_member` (`open_member_id`),
  KEY `idx_asset_request_status` (`status`,`created_at`),
  KEY `idx_asset_request_member` (`member_id`),
  KEY `idx_asset_request_asset` (`asset_id`),
  CONSTRAINT `fk_asset_requests_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The conversation on a request ("Needs info" and the member's reply).
CREATE TABLE IF NOT EXISTS `asset_request_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `sender` enum('reviewer','member') NOT NULL,
  `author` varchar(255) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_asset_msg_request` (`request_id`,`id`),
  CONSTRAINT `fk_asset_msg_request` FOREIGN KEY (`request_id`) REFERENCES `asset_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per handover.
CREATE TABLE IF NOT EXISTS `asset_loans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `asset_id` int(11) NOT NULL,
  `request_id` int(11) DEFAULT NULL,                -- NULL when staff record a loan directly (e.g. to an owner)
  `holder_type` enum('member','team') NOT NULL,
  `holder_member_id` varchar(40) DEFAULT NULL,
  `holder_email` varchar(255) DEFAULT NULL,
  `purpose` varchar(1000) DEFAULT NULL,
  `status` enum('Awaiting acknowledgement','Active','Returned') NOT NULL DEFAULT 'Awaiting acknowledgement',
  `open_asset_id` int(11) DEFAULT NULL,
  `open_member_id` varchar(40) DEFAULT NULL,
  `issued_on` date NOT NULL,
  `due_back_on` date DEFAULT NULL,
  `condition_at_issue` enum('New','Good','Fair','Needs repair','Damaged') NOT NULL,
  `accessories` varchar(500) DEFAULT NULL,
  `handover_by` varchar(255) NOT NULL,
  `agreement_version` smallint(5) UNSIGNED DEFAULT NULL,
  `agreement_ack_at` datetime DEFAULT NULL,
  `recall_reason` varchar(30) DEFAULT NULL,         -- inactive, no_report, project_ended, reallocation, repair
  `recall_requested_at` datetime DEFAULT NULL,
  `recall_requested_by` varchar(255) DEFAULT NULL,
  `recall_due_on` date DEFAULT NULL,
  `return_method` enum('handover','courier') DEFAULT NULL,
  `return_tracking` varchar(120) DEFAULT NULL,      -- courier and tracking number, only for types that allow shipping
  `custodian_member_id` varchar(40) DEFAULT NULL,   -- NULL = the holder has it. Set = the member who collected it for DCW.
  `custody_since` datetime DEFAULT NULL,            -- when that member confirmed collection
  `returned_at` datetime DEFAULT NULL,
  `received_by` varchar(255) DEFAULT NULL,
  `condition_at_return` enum('New','Good','Fair','Needs repair','Damaged') DEFAULT NULL,
  `return_note` varchar(1000) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_loan_open_asset` (`open_asset_id`),
  UNIQUE KEY `uq_loan_open_member` (`open_member_id`),
  KEY `idx_loan_asset` (`asset_id`),
  KEY `idx_loan_member` (`holder_member_id`,`status`),
  KEY `idx_loan_email` (`holder_email`,`status`),
  KEY `idx_loan_status` (`status`,`recall_due_on`),
  KEY `idx_loan_custodian` (`custodian_member_id`),
  CONSTRAINT `fk_asset_loans_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`),
  CONSTRAINT `fk_asset_loans_request` FOREIGN KEY (`request_id`) REFERENCES `asset_requests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gadgets: recalls, pickups and the recall chat (one shared thread per recall; see migrations/050_assets_chat.sql).

-- One row per recall.
CREATE TABLE IF NOT EXISTS `asset_recalls` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `reason` varchar(30) NOT NULL,                    -- inactive, no_report, project_ended, reallocation, repair
  `requested_at` datetime NOT NULL,
  `requested_by` varchar(255) NOT NULL,
  `due_on` date NOT NULL,
  `status` enum('Open','Completed','Cancelled') NOT NULL DEFAULT 'Open',
  `closed_at` datetime DEFAULT NULL,
  `purged_at` datetime DEFAULT NULL,                -- chat and pickup notes deleted
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_recall_loan` (`loan_id`,`status`),
  KEY `idx_recall_purge` (`status`,`closed_at`,`purged_at`),
  CONSTRAINT `fk_asset_recalls_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per collector DCW asks.
CREATE TABLE IF NOT EXISTS `asset_pickups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `recall_id` int(11) NOT NULL,
  `loan_id` int(11) NOT NULL,
  `picker_member_id` varchar(40) NOT NULL,
  `note` varchar(300) NOT NULL DEFAULT '',          -- when and where, written by staff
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

-- Recall chat messages.
CREATE TABLE IF NOT EXISTS `asset_loan_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `recall_id` int(11) NOT NULL,
  `pickup_id` int(11) DEFAULT NULL,
  `sender` enum('staff','member','holder','picker','system') NOT NULL,
  `author` varchar(255) NOT NULL,
  `body` varchar(1000) NOT NULL,
  `is_internal` tinyint(1) NOT NULL DEFAULT 0,
  `hidden_at` datetime DEFAULT NULL,
  `hidden_by` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_loan_msg` (`loan_id`,`id`),
  KEY `idx_recall_msg` (`recall_id`,`id`),
  KEY `idx_pickup_msg` (`pickup_id`,`id`),
  CONSTRAINT `fk_asset_loan_msg_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_asset_loan_msg_recall` FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_asset_loan_msg_pickup` FOREIGN KEY (`pickup_id`) REFERENCES `asset_pickups` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Read and notification state, one row per member per recall.
CREATE TABLE IF NOT EXISTS `asset_message_reads` (
  `recall_id` int(11) NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `last_read_message_id` int(11) NOT NULL DEFAULT 0,
  `last_notified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`recall_id`,`member_id`),
  CONSTRAINT `fk_asset_reads_recall` FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Also holds the recall and pickup reminder kinds.

-- Overdue recalls and "default" (see migrations/051_assets_default.sql).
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

-- One row per loan per quarter (Phase 2).
CREATE TABLE IF NOT EXISTS `asset_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `period` char(7) NOT NULL,
  `due_on` date NOT NULL,
  `submitted_at` datetime DEFAULT NULL,
  `used_where` varchar(1000) DEFAULT NULL,
  `usage_level` enum('Not used','Occasionally','Regularly','Daily') DEFAULT NULL,
  `evidence_url` varchar(500) DEFAULT NULL,
  `condition_now` enum('New','Good','Fair','Needs repair','Damaged') DEFAULT NULL,
  `still_needed` tinyint(1) DEFAULT NULL,
  `notes` varchar(1000) DEFAULT NULL,
  `flagged` tinyint(1) NOT NULL DEFAULT 0,
  `reviewed_by` varchar(255) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_report_loan_period` (`loan_id`,`period`),
  KEY `idx_report_due` (`submitted_at`,`due_on`),
  CONSTRAINT `fk_asset_reports_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reminders already sent, so none goes out twice.
CREATE TABLE IF NOT EXISTS `asset_reminders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `kind` varchar(30) NOT NULL,
  `ref` varchar(20) NOT NULL,
  `sent_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reminder` (`loan_id`,`kind`,`ref`),
  CONSTRAINT `fk_asset_reminders_loan` FOREIGN KEY (`loan_id`) REFERENCES `asset_loans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only history of each gadget.
CREATE TABLE IF NOT EXISTS `asset_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `asset_id` int(11) NOT NULL,
  `loan_id` int(11) DEFAULT NULL,
  `event` varchar(40) NOT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `actor` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_asset_events_asset` (`asset_id`,`id`),
  CONSTRAINT `fk_asset_events_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
