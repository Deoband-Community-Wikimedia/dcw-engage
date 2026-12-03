-- ============================================================
-- Gadgets (assets): inventory, borrow requests, loans, quarterly reports
--
-- Run ONCE on an install that was set up before this change (save as migrations/assets.sql).
-- For a fresh install, paste the same block into database.sql after the Event cards section.
-- Safe to re-run: every table uses CREATE TABLE IF NOT EXISTS.
--
-- member_id is the Member ID from members (letter + 8 digits), VARCHAR(40) with no foreign key,
-- exactly like the Goodies tables, because members has one row per chapter under the same ID.
-- Holders can also be team accounts (holder_type = 'team', identified by admin_users email). Whether a
-- team holder is exempt from reporting is worked out live from their roles, never stored.
-- Timestamps are UTC, shown in IST.
-- ============================================================

-- One row per physical gadget.
--   tag          DCW-LAP-008 style, made by AssetModel. Unique. This is what the public page shows.
--   serial_no    staff only. Never shown on a public page.
--   cost_paise   staff only.
--   visibility   'public' = listed on /gadgets. New gadgets start 'hidden'. Retiring sets it back to 'hidden'.
--   status       In stock -> Reserved (a request is pending) -> Issued -> Return requested -> In stock,
--                or Under repair / Retired / Lost.
CREATE TABLE IF NOT EXISTS `assets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tag` varchar(24) NOT NULL,
  `type` varchar(20) NOT NULL,                      -- laptop, camera, phone, tablet, audio, accessory, other (checked in AssetModel)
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

-- A member asks to borrow a gadget. Staff approve, reject or ask for more information.
--   open_member_id  = member_id while the request is open (Pending, Needs info, Approved), otherwise NULL.
--                     The unique key means a member can never have two open requests, even on a double click.
--   eligibility_basis  why the member qualified when they asked (shown to staff).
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

-- One row per handover. A loan starts when staff record the handover AND the member acknowledges the agreement.
--   holder_type          'member' (holder_member_id) or 'team' (holder_email, an admin_users account)
--   status               Awaiting acknowledgement -> Active -> Returned
--   open_asset_id        = asset_id while the loan is open (not Returned), otherwise NULL.
--                        The unique key means one gadget can never be on two open loans.
--   open_member_id       = holder_member_id while a MEMBER's loan is open, otherwise NULL.
--                        The unique key is the "one gadget per member" rule, enforced by the database.
--   recall_*             set when staff recall the gadget (Phase 3). Return is by recorded handover; return_method
--                        'courier' is allowed only for gadget types that permit shipping (never laptops).
--   agreement_version    which loan agreement text the member accepted (Appendix A in the issue).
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
  CONSTRAINT `fk_asset_loans_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`),
  CONSTRAINT `fk_asset_loans_request` FOREIGN KEY (`request_id`) REFERENCES `asset_requests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per loan per quarter (Phase 2). Made by the daily job; never made for an owner-held loan.
--   period       '2027-Q1' (calendar quarters). The unique key makes the job safe to run twice.
--   flagged      1 when staff should look: damaged, "no longer needed", or not used.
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

-- Which reminder went out when, so the daily job never sends the same one twice (Phase 2).
--   kind  'report_open', 'report_due_soon', 'report_due', 'report_late_7', 'report_late_14',
--         'recall_notice', 'recall_late', 'request_stale'
--   ref   the period or recall date the reminder belongs to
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

-- Append-only history of a gadget: added, edited, requested, approved, issued, report, recalled, received,
-- repaired, retired. The application only inserts and reads here. `actor` is a snapshot (staff email or a Member ID).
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
