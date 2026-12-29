-- ============================================================================
-- DCW Engage Portal - complete database schema
-- ============================================================================
--
-- This file creates every table the application uses. For a fresh install
-- it is the only SQL file you need:
--
--     mysql -u root -p your_database_name < database.sql
--
-- (Create the empty database first. On shared hosting you can import this
-- file through phpMyAdmin instead.)
--
-- WHAT IS IN HERE
--
--   1. Organizer accounts, roles and security   admin_users, admin_user_roles,
--                                               admin_invites, password_resets,
--                                               admin_2fa, admin_recovery_codes,
--                                               admin_review_filters,
--                                               audit_log, remember_tokens,
--                                               rate_limit_hits
--   2. Forms and applications                   forms, applications,
--                                               application_dispatches,
--                                               application_notes, application_history,
--                                               magic_links,
--                                               email_verifications,
--                                               feedback_responses,
--                                               scholarship_letters,
--                                               award_confirm_settings,
--                                               award_confirmations
--   3. Membership                               members, member_password_tokens,
--                                               member_profile, member_strikes,
--                                               membership_scopes,
--                                               membership_decisions,
--                                               membership_id_links,
--                                               member_directory_optout,
--                                               legacy_members
--   4. Membership cards                         member_cards, member_card_hits
--   5. Member support                           member_tickets,
--                                               member_ticket_messages,
--                                               internal_notes
--   6. Internet support                         internet_requests,
--                                               internet_request_messages,
--                                               internet_settings
--   7. Reimbursements                           reimbursement_forms,
--                                               reimbursement_eligibility,
--                                               reimbursement_requests,
--                                               reimbursement_line_items,
--                                               reimbursement_settings,
--                                               reimbursement_global_eligibility,
--                                               reimbursement_request_messages
--   8. Tech issues                              tech_issues, tech_issue_messages
--   9. Community records                        ch_sessions, ch_attendance,
--                                               ch_eligibility_snapshots,
--                                               tech_contributors
--  10. Goodies (member points)                  activity_types, events,
--                                               event_attendance, point_awards,
--                                               goodies, redemptions,
--                                               points_ledger, ch_session_hosts,
--                                               point_claims,
--                                               point_claim_messages
--  11. Event cards (printed participation       card_events,
--      cards, e.g. Train a Wikipedian)          card_participants
--  12. Gadgets (DCW-owned equipment on loan)    assets, asset_requests,
--                                               asset_request_messages,
--                                               asset_loans, asset_loan_messages,
--                                               asset_recalls, asset_pickups,
--                                               asset_message_reads, asset_defaults, asset_reports,
--                                               asset_reminders, asset_events
--  13. Wikimedia activity                       wiki_activity_members,
--                                               wiki_activity_wikis,
--                                               wiki_activity_daily
--
--  14. Contests                                 contests, contest_participants,
--                                               contest_pages, contest_revision_words,
--                                               contest_rewards, contest_winners

-- Tables are ordered so that every foreign key points at a table created
-- earlier in the file.
--
-- GOOD TO KNOW
--
--   * Schema only, apart from the starter rows at the very end of the file
--     (see "Default settings rows": two settings rows, plus a draft set of
--     Goodies activity types and inactive goodies). There are no
--     AUTO_INCREMENT counters, no DEFINER clauses and no credentials. Real
--     configuration lives in the git-ignored includes/config.php (and, if you
--     use them, includes/certs_db.php and includes/events_db.php).
--
--   * Safe to re-run. Every table uses CREATE TABLE IF NOT EXISTS and the
--     default rows use INSERT IGNORE, so importing again will not touch
--     tables (or data) that already exist.
--
--   * Portable. Tables use the utf8mb4_unicode_ci collation and JSON
--     columns, which work on MySQL 8.0+ and MariaDB 10.4+.
--
--   * No organizer account is seeded: a committed password hash is a
--     password everyone has. After importing, create the first owner from
--     the terminal:
--
--         php bin/create_admin.php admin@example.com
--
--   * migrations/ is for UPGRADING an install that was set up before a table
--     or column existed. Do not run it on a database you just created from
--     this file.
--
-- ============================================================================

SET NAMES utf8mb4;

-- ============================================================
-- Organizer accounts, roles and security
-- ============================================================

CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `name` varchar(100) NOT NULL DEFAULT '',
  `password_hash` varchar(255) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'organizer',
  `password_changed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_user_roles` (
  `admin_id` int(11) NOT NULL,
  `role` varchar(50) NOT NULL,
  PRIMARY KEY (`admin_id`,`role`),
  KEY `idx_role` (`role`),
  CONSTRAINT `fk_admin_user_roles_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_review_filters` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `name` varchar(60) NOT NULL,
  `query` varchar(1000) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_admin_name` (`admin_id`,`name`),
  CONSTRAINT `fk_review_filters_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_invites` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `name` varchar(100) NOT NULL DEFAULT '',
  `token_hash` char(64) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'organizer',
  `roles` varchar(255) NOT NULL DEFAULT '',
  `chapters` varchar(255) NOT NULL DEFAULT '',
  `invited_by` int(11) DEFAULT NULL,
  `invited_by_email` varchar(255) NOT NULL,
  `expires_at` datetime NOT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_invite_email` (`email`),
  KEY `invited_by` (`invited_by`),
  CONSTRAINT `admin_invites_ibfk_1` FOREIGN KEY (`invited_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `invalidated_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_reset_admin` (`admin_id`),
  CONSTRAINT `password_resets_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_id` int(11) DEFAULT NULL,
  `actor_email` varchar(255) NOT NULL,
  `action` varchar(64) NOT NULL,
  `target` varchar(255) DEFAULT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_action` (`action`),
  KEY `actor_id` (`actor_id`),
  CONSTRAINT `audit_log_ibfk_1` FOREIGN KEY (`actor_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Two-factor sign-in (TOTP) for staff. See includes/totp.php and models/TwoFactorModel.php.
-- One row per staff account that has two-factor on. No row = off. The secret is AES-256-GCM encrypted
-- (includes/crypto.php); last_step is the newest 30-second step already accepted, so a code cannot be used twice.
CREATE TABLE IF NOT EXISTS `admin_2fa` (
  `admin_id` int(11) NOT NULL,
  `secret_enc` varbinary(255) NOT NULL,
  `last_step` bigint(20) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`admin_id`),
  CONSTRAINT `fk_admin_2fa_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ten single-use recovery codes per account, for a lost phone. Only a keyed hash is stored, never the code.
CREATE TABLE IF NOT EXISTS `admin_recovery_codes` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_recovery_code` (`admin_id`,`code_hash`),
  CONSTRAINT `fk_admin_recovery_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Keep me signed in": one row per remembered device (organizer or member). See includes/remember.php.
--   user_type       'admin' (user_id = admin_users.id) or 'member' (user_id = members.id); no foreign key, two tables
--   selector        public half of the cookie, unique
--   validator_hash  SHA-256 of the secret half of the cookie (the secret itself is never stored)
--   pw_stamp        the account's password stamp when remembered; a changed password makes the token useless
--   expires_at      about 6 months after last use, moved forward on use. All dates UTC.
CREATE TABLE IF NOT EXISTS `remember_tokens` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_type` enum('admin','member') NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `selector` char(24) NOT NULL,
  `validator_hash` char(64) NOT NULL,
  `pw_stamp` varchar(32) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `last_used_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_remember_selector` (`selector`),
  KEY `idx_remember_user` (`user_type`,`user_id`),
  KEY `idx_remember_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rate limiting for admin login, /track and /member/forgot-id. See includes/rate_limiter.php.
--   bucket    which limit the hit counts against ('admin_login', 'track', 'forgot_id')
--   key_hash  HMAC-SHA256 of the account or IP (never the plain value)
--   hit_at    UTC. A limit is "N hits within W seconds". Rows older than a day are deleted while in use.
CREATE TABLE IF NOT EXISTS `rate_limit_hits` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bucket` varchar(32) NOT NULL,
  `key_hash` char(64) NOT NULL,
  `hit_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rate_lookup` (`bucket`,`key_hash`,`hit_at`),
  KEY `idx_rate_hit_at` (`hit_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Forms and applications
-- ============================================================

-- The kind of a form is the schema's "kind" key (see FormModel::kindOf()):
--   (no key)      program application
--   scholarship   scholarship / fellowship (committee letters, award confirmation)
--   swag          swag: an accepted application can be marked Dispatched
--   feedback      feedback form (responses live in feedback_responses)
-- Membership forms are recognised by their slug, not by a stored kind.
CREATE TABLE IF NOT EXISTS `forms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `form_type` varchar(100) NOT NULL,
  `schema_json` JSON NOT NULL,
  `notify_emails` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `deadline_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `form_type` (`form_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- letter_sent_at: when the scholarship award / decline letter went out.
-- letter_failed:  1 only when a decision was saved but its letter could not be sent
--                 (drives the "Resend letter" button). Applications decided before
--                 letters were switched on stay 0, so they never show a resend button.
-- status 'Dispatched': swag only. Set by ApplicationModel::dispatch() (Accepted -> Dispatched, with
--                 courier details in application_dispatches); no other code path can set it.
CREATE TABLE IF NOT EXISTS `applications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(12) DEFAULT NULL,
  `form_id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `applicant_name` varchar(255) DEFAULT NULL,
  `status` enum('Draft','New','Under Review','Accepted','Rejected','Discarded','Dispatched') DEFAULT 'New',
  `form_data` JSON DEFAULT NULL,
  `letter_sent_at` datetime DEFAULT NULL,
  `letter_failed` tinyint(1) NOT NULL DEFAULT 0,
  `sent_back_at` datetime DEFAULT NULL,           -- staff asked for more information; may be resubmitted after the deadline
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_form_email` (`form_id`,`email`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  -- Review queues: per-program status counts and per-program paging.
  KEY `idx_app_form_status_created` (`form_id`,`status`,`created_at`),
  CONSTRAINT `applications_ibfk_1` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which uploads each application holds, for /file (includes/application_files.php).
CREATE TABLE IF NOT EXISTS `application_files` (
  `application_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  PRIMARY KEY (`application_id`,`file_path`),
  KEY `idx_application_files_path` (`file_path`),
  CONSTRAINT `application_files_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Swag: courier details of a dispatched application, one row each. Removed with the application
-- (ON DELETE CASCADE) and by the PII scrub 30 days after dispatch (cron/scrub_pii.php).
--   awb            the courier's consignment number; not the DCW- tracking ID
--   tracking_url   optional link pasted from the courier's site
--   email_sent_at  UTC; NULL = the applicant has not been emailed ("Send dispatch email again" is offered)
CREATE TABLE IF NOT EXISTS `application_dispatches` (
  `application_id` int(11) NOT NULL,
  `courier` varchar(60) NOT NULL,
  `awb` varchar(80) NOT NULL,
  `tracking_url` varchar(500) DEFAULT NULL,
  `dispatched_by` varchar(255) NOT NULL,
  `dispatched_at` datetime NOT NULL,
  `email_sent_at` datetime DEFAULT NULL,
  `email_failed` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`application_id`),
  CONSTRAINT `fk_dispatch_application` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `application_id` int(11) NOT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `admin_email_snapshot` varchar(255) NOT NULL,
  `note_text` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `application_id` (`application_id`),
  KEY `admin_id` (`admin_id`),
  CONSTRAINT `application_notes_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
  CONSTRAINT `application_notes_ibfk_2` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_history` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `application_id` int(11) NOT NULL,
  `decision` enum('under_review','approved','rejected','info_requested','link_resent','discarded','restored','dispatched','marked_declined','letter_resent') NOT NULL,
  `reason` text DEFAULT NULL,
  `decided_by` varchar(190) NOT NULL,
  `decided_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_app_decision` (`application_id`, `decision`, `id`),
  CONSTRAINT `application_history_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `magic_links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `application_id` int(11) NOT NULL,
  `token` varchar(128) NOT NULL,
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `application_id` (`application_id`),
  CONSTRAINT `magic_links_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Email verification codes (8-character OTP typed into the page the visitor has open).
-- token_hash holds an HMAC-SHA256 of (form|email|code), 64 hex chars.
-- attempts counts wrong guesses spent against a code; the cap is enforced in
-- EmailVerificationModel::consume().
CREATE TABLE IF NOT EXISTS `email_verifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `form_id` int(11) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `token_hash` char(64) NOT NULL,
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `invalidated_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_verify_form_email` (`form_id`,`email`),
  CONSTRAINT `email_verifications_ibfk_1` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feedback_responses` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `form_id` int(11) NOT NULL,
  `name` varchar(100) DEFAULT NULL,
  `email` varchar(254) DEFAULT NULL,
  `answers_json` longtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `scrubbed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_form_created` (`form_id`,`created_at`),
  KEY `idx_form_email_created` (`form_id`,`email`,`created_at`),
  KEY `idx_scrub` (`scrubbed_at`,`created_at`),
  CONSTRAINT `fk_feedback_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scholarship letters: committee-written award / decline emails that replace the
-- standard status email when a scholarship application is Accepted / Rejected.
-- One row per form. No foreign key on purpose: keeps this independent of the
-- exact type of forms.id.
--   enabled: 1 = Accept / Reject send these letters instead of the status email
--   *_body:  wikitext subset, rendered by MiniWikiText
--   version: +1 on every save; written to the app log with each send
CREATE TABLE IF NOT EXISTS `scholarship_letters` (
  `form_id` int(11) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `award_subject` varchar(190) NOT NULL DEFAULT '',
  `award_body` text NOT NULL,
  `decline_subject` varchar(190) NOT NULL DEFAULT '',
  `decline_body` text NOT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  `saved_by` varchar(190) NOT NULL DEFAULT '',
  `saved_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`form_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Award confirmation: awardees open a private link, accept or decline the scholarship, and share
-- travel and stay details. One settings row per form, one confirmation row per awarded application.
-- Both tables are removed together with the form / application (ON DELETE CASCADE), so no personal
-- answers are left behind.
--   award_confirm_settings.deadline_at   UTC, like forms.deadline_at; typed and shown in IST
--   award_confirm_settings.fields_text   the questions, one per line: Label | type | required/optional | choices
--   award_confirmations.token            the private link, /confirm/<token>
--   award_confirmations.answers_enc      encrypted JSON (AES-256-GCM, security.field_encryption_key)
CREATE TABLE IF NOT EXISTS `award_confirm_settings` (
  `form_id` int(11) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `deadline_at` datetime DEFAULT NULL,
  `intro_text` text DEFAULT NULL,
  `fields_text` text DEFAULT NULL,
  `saved_by` varchar(190) DEFAULT NULL,
  `saved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`form_id`),
  CONSTRAINT `fk_acs_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `award_confirmations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `application_id` int(11) NOT NULL,
  `token_hash` char(64) DEFAULT NULL,        -- sha256 of the private link (see AwardConfirmationModel)
  `old_token_hash` char(64) DEFAULT NULL,    -- sha256 of a link emailed before links were hashed
  `response` enum('pending','confirmed','declined') NOT NULL DEFAULT 'pending',
  `answers_enc` mediumtext DEFAULT NULL,
  `responded_at` datetime DEFAULT NULL,
  `reminder_count` int(11) NOT NULL DEFAULT 0,
  `last_reminded_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_award_app` (`application_id`),
  UNIQUE KEY `uniq_award_token_hash` (`token_hash`),
  KEY `idx_award_old_token_hash` (`old_token_hash`),
  CONSTRAINT `fk_ac_application` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Membership
-- ============================================================

CREATE TABLE IF NOT EXISTS `members` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `member_id` varchar(20) NOT NULL,
  `email` varchar(190) NOT NULL,
  `full_name` varchar(190) NOT NULL,
  `chapter` enum('generic','amu','jamia','photographers') NOT NULL,
  `status` enum('active','expired') NOT NULL DEFAULT 'active',
  `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` datetime NOT NULL,
  `application_id` int(10) UNSIGNED DEFAULT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `password_set_at` datetime DEFAULT NULL,
  `failed_logins` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_member_chapter` (`email`,`chapter`),
  UNIQUE KEY `uq_member_id_chapter` (`member_id`,`chapter`),
  KEY `idx_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_password_tokens` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `member_row_id` int(10) UNSIGNED NOT NULL,
  `token_hash` char(64) NOT NULL,
  `purpose` enum('set','reset') NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_token_hash` (`token_hash`),
  KEY `idx_member` (`member_row_id`),
  CONSTRAINT `fk_mpt_member` FOREIGN KEY (`member_row_id`) REFERENCES `members` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_profile` (
  `member_id` varchar(32) NOT NULL,
  `wikimedia_username` varchar(255) DEFAULT NULL,
  `username_key` varchar(255) DEFAULT NULL,
  `username_verified_at` datetime DEFAULT NULL,
  `username_verified_by` varchar(255) DEFAULT NULL,
  `bio` varchar(280) DEFAULT NULL,
  `languages` varchar(500) DEFAULT NULL,
  `contribution_areas` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` varchar(255) DEFAULT NULL,
  `card_title` varchar(120) DEFAULT NULL,
  PRIMARY KEY (`member_id`),
  UNIQUE KEY `uq_member_profile_username` (`username_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_strikes` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `member_id` varchar(16) NOT NULL,
  `reason` text NOT NULL,
  `struck_by` varchar(190) NOT NULL,
  `struck_at` datetime NOT NULL,
  `lifted_at` datetime DEFAULT NULL,
  `lifted_by` varchar(190) DEFAULT NULL,
  `lift_reason` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_member_strikes_member` (`member_id`,`lifted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `membership_scopes` (
  `email` varchar(190) NOT NULL,
  `chapter` enum('generic','amu','jamia','photographers') NOT NULL,
  PRIMARY KEY (`email`,`chapter`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `membership_decisions` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `application_id` int(10) UNSIGNED NOT NULL,
  `decision` enum('approved','rejected','under_review','info_requested') NOT NULL,
  `reason` text DEFAULT NULL,
  `decided_by` varchar(190) NOT NULL,
  `decided_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_app` (`application_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `membership_id_links` (
  `application_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `linked_by` varchar(255) NOT NULL,
  `linked_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`application_id`),
  KEY `idx_member` (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public members directory (/members). Everyone with a verified Wikimedia username is listed
-- unless they opt out or are struck off.
--   member_directory_optout  a row = this Member ID asked not to be listed (delete the row to list again).
--                            Keyed on the Member ID, so the choice covers every chapter the person holds.
--   legacy_members           people imported once from the old Meta-Wiki list (Template:DCW/Members).
--                            Shown in "Listed before Engage" until the same username is on Engage; opt-outs
--                            and strikes always win. chapter '' = club not known. The username is
--                            utf8mb4_bin (case-sensitive) because Wikimedia usernames are.
--                            The data itself is in migrations/061_legacy_members_import.sql, not here.
CREATE TABLE IF NOT EXISTS `member_directory_optout` (
  `member_id` varchar(32) NOT NULL,
  `hidden_at` datetime NOT NULL,
  `hidden_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `legacy_members` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `chapter` varchar(20) NOT NULL DEFAULT '',
  `added_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_legacy_user_chapter` (`username`,`chapter`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Membership cards
-- ============================================================

CREATE TABLE IF NOT EXISTS `member_cards` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `member_id` varchar(16) NOT NULL,
  `token` char(32) NOT NULL,
  `created_at` datetime NOT NULL,
  `replaced_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_member_cards_token` (`token`),
  KEY `idx_member_cards_member` (`member_id`,`replaced_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_card_hits` (
  `ip_hash` char(64) NOT NULL,
  `window_start` datetime NOT NULL,
  `hits` smallint(5) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`ip_hash`,`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Member support (conversations and internal notes)
-- ============================================================

CREATE TABLE IF NOT EXISTS `member_tickets` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(12) NOT NULL,
  `member_id` varchar(16) NOT NULL,
  `member_email` varchar(255) NOT NULL,
  `member_name` varchar(255) NOT NULL DEFAULT '',
  `type` enum('complaint','suggestion','question') NOT NULL,
  `subject` varchar(160) NOT NULL,
  `status` varchar(32) NOT NULL,
  `about_staff` tinyint(1) NOT NULL DEFAULT 0,
  `hide_name` tinyint(1) NOT NULL DEFAULT 0,
  `last_sender` enum('member','staff') NOT NULL DEFAULT 'member',
  `assigned_to` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  KEY `idx_member` (`member_id`,`updated_at`),
  KEY `idx_staff` (`about_staff`,`status`,`updated_at`),
  KEY `idx_assigned` (`assigned_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_ticket_messages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) UNSIGNED NOT NULL,
  `sender` enum('member','staff','note') NOT NULL,
  `author` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ticket` (`ticket_id`,`id`),
  CONSTRAINT `fk_mtm_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `member_tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `internal_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `queue` enum('reimbursement','internet') NOT NULL,
  `request_id` int(11) NOT NULL,
  `author_email` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_queue_request` (`queue`,`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Internet support
-- ============================================================

CREATE TABLE IF NOT EXISTS `internet_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(20) NOT NULL,
  `email` varchar(255) NOT NULL,
  `applicant_name` varchar(255) NOT NULL,
  `phone_enc` varbinary(512) NOT NULL,
  `operator` varchar(50) NOT NULL,
  `package_name` varchar(120) NOT NULL,
  `package_price_paise` int(11) NOT NULL,
  `package_validity_days` int(11) DEFAULT NULL,
  `reason` text NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'Submitted',
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `recharged_by` varchar(255) DEFAULT NULL,
  `recharged_at` datetime DEFAULT NULL,
  `recharge_reference` varchar(255) DEFAULT NULL,
  `recharge_notes` text DEFAULT NULL,
  `receipt_path` varchar(255) NOT NULL DEFAULT '',
  `receipt_submitted_at` datetime DEFAULT NULL,
  `finance_notes` text DEFAULT NULL,
  `closed_by` varchar(255) DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `receipts_downloaded_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `wikimedia_username` varchar(255) DEFAULT NULL,
  `edits_80` tinyint(1) DEFAULT NULL,
  `attended_ch` tinyint(1) DEFAULT NULL,
  `tech_contributor` tinyint(1) DEFAULT NULL,
  `contributions` text DEFAULT NULL,
  `plans` text DEFAULT NULL,
  `approved_amount_paise` int(10) UNSIGNED DEFAULT NULL,
  `approved_amount_note` varchar(500) DEFAULT NULL,
  `paid_amount_paise` int(10) UNSIGNED DEFAULT NULL,
  `paid_amount_note` varchar(500) DEFAULT NULL,
  `sent_back_by` varchar(255) DEFAULT NULL,
  `sent_back_at` datetime DEFAULT NULL,
  `sent_back_note` varchar(1000) DEFAULT NULL,
  `current_pack_ends_on` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  KEY `idx_internet_status` (`status`),
  KEY `idx_internet_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `internet_request_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `sender` enum('reviewer','applicant') NOT NULL,
  `author` varchar(255) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_request` (`request_id`,`id`),
  CONSTRAINT `fk_irm_request` FOREIGN KEY (`request_id`) REFERENCES `internet_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `internet_settings` (
  `id` tinyint(4) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `max_amount_paise` int(11) NOT NULL DEFAULT 100000,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Reimbursements
-- ============================================================

CREATE TABLE IF NOT EXISTS `reimbursement_forms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `form_id` int(11) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `cash_threshold_paise` int(11) NOT NULL DEFAULT 80000,
  `expense_categories` JSON NOT NULL,
  `instructions` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `form_id` (`form_id`),
  CONSTRAINT `reimbursement_forms_ibfk_1` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_eligibility` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `reimbursement_form_id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `reimbursement_form_id` (`reimbursement_form_id`,`email`),
  CONSTRAINT `reimbursement_eligibility_ibfk_1` FOREIGN KEY (`reimbursement_form_id`) REFERENCES `reimbursement_forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `reimbursement_form_id` int(11) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `applicant_name` varchar(255) NOT NULL,
  `event_name` varchar(255) NOT NULL DEFAULT '',
  `event_date` date DEFAULT NULL,
  `total_amount_paise` int(11) NOT NULL,
  `payment_method` enum('upi','bank') NOT NULL,
  `upi_id` varchar(100) DEFAULT NULL,
  `bank_account_name` varchar(255) DEFAULT NULL,
  `bank_account_number_enc` varbinary(512) DEFAULT NULL,
  `bank_ifsc` varchar(11) DEFAULT NULL,
  `status` enum('Submitted','Under Review','Rejected','Approved for Payment','Paid','Payment Failed','Discarded','Info Requested') NOT NULL DEFAULT 'Submitted',
  `payment_fix` tinyint(1) NOT NULL DEFAULT 0,
  `tracking_id` varchar(20) NOT NULL,
  `admin_notes` text DEFAULT NULL,
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `payment_notes` text DEFAULT NULL,
  `payment_reference` varchar(255) DEFAULT NULL,
  `paid_by` varchar(255) DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `receipts_downloaded_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `approved_amount_paise` int(10) UNSIGNED DEFAULT NULL,
  `approved_amount_note` varchar(500) DEFAULT NULL,
  `paid_amount_paise` int(10) UNSIGNED DEFAULT NULL,
  `paid_amount_note` varchar(500) DEFAULT NULL,
  `sent_back_by` varchar(255) DEFAULT NULL,
  `sent_back_at` datetime DEFAULT NULL,
  `sent_back_note` varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  KEY `idx_reimb_requests_form_email` (`reimbursement_form_id`,`email`),
  KEY `idx_reimb_requests_status` (`reimbursement_form_id`,`status`),
  CONSTRAINT `reimbursement_requests_ibfk_1` FOREIGN KEY (`reimbursement_form_id`) REFERENCES `reimbursement_forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_line_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `category` varchar(100) NOT NULL,
  `description` varchar(500) NOT NULL,
  `amount_paise` int(11) NOT NULL,
  `receipt_path` varchar(500) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `request_id` (`request_id`),
  CONSTRAINT `reimbursement_line_items_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `reimbursement_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_settings` (
  `id` tinyint(3) UNSIGNED NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `cash_threshold_paise` int(11) NOT NULL DEFAULT 80000,
  `expense_categories` JSON NOT NULL,
  `instructions` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_global_eligibility` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_request_messages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `sender` enum('reviewer','applicant') NOT NULL,
  `author` varchar(255) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_request` (`request_id`),
  CONSTRAINT `fk_reimb_msg_request` FOREIGN KEY (`request_id`) REFERENCES `reimbursement_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Tech issues
-- ============================================================

CREATE TABLE IF NOT EXISTS `tech_issues` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(16) NOT NULL,
  `reporter_type` varchar(10) NOT NULL,
  `reporter_ref` varchar(190) NOT NULL,
  `reporter_label` varchar(190) NOT NULL,
  `category` varchar(20) NOT NULL,
  `severity` varchar(10) NOT NULL,
  `title` varchar(160) NOT NULL,
  `page_url` varchar(255) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'Open',
  `last_sender` varchar(10) NOT NULL DEFAULT 'reporter',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tech_tracking` (`tracking_id`),
  KEY `idx_tech_status` (`status`,`updated_at`),
  KEY `idx_tech_reporter` (`reporter_type`,`reporter_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tech_issue_messages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `issue_id` int(10) UNSIGNED NOT NULL,
  `sender` varchar(10) NOT NULL,
  `body` text NOT NULL,
  `author_email` varchar(190) DEFAULT NULL,
  `is_internal` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_msg_issue` (`issue_id`,`id`),
  CONSTRAINT `fk_msg_issue` FOREIGN KEY (`issue_id`) REFERENCES `tech_issues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Community records (Conversation Hour attendance, tech contributors)
-- ============================================================

CREATE TABLE IF NOT EXISTS `ch_sessions` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `held_on` date NOT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edited_by` varchar(255) DEFAULT NULL,
  `edited_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_held_on` (`held_on`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ch_attendance` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` int(10) UNSIGNED NOT NULL,
  `person_key` varchar(300) NOT NULL,
  `member_id` varchar(20) DEFAULT NULL,
  `wikimedia_username` varchar(255) NOT NULL DEFAULT '',
  `status` enum('present','excused') NOT NULL DEFAULT 'present',
  `note` varchar(500) NOT NULL DEFAULT '',
  `logged_by` varchar(255) NOT NULL,
  `logged_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_session_person` (`session_id`,`person_key`),
  KEY `idx_member` (`member_id`),
  KEY `idx_username` (`wikimedia_username`),
  CONSTRAINT `fk_ch_att_session` FOREIGN KEY (`session_id`) REFERENCES `ch_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ch_eligibility_snapshots` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(40) NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `snapshot_json` mediumtext NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tracking` (`tracking_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tech_contributors` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `member_id` varchar(20) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `added_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reason` varchar(500) NOT NULL,
  `confirmed_until` date DEFAULT NULL,
  `removed_by` varchar(255) DEFAULT NULL,
  `removed_at` datetime DEFAULT NULL,
  `removed_reason` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_member` (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Goodies (non-expiring member points, redeemable for DCW goodies)
--
-- member_id is the Member ID from the members table: one letter and 8 digits
-- (for example A48213977), shared by every chapter a person holds, so points
-- follow the person. It is VARCHAR(40) with no foreign key because members
-- has one row per chapter under the same ID. Same utf8mb4_unicode_ci
-- collation as members, so joining on member_id is safe.
--
-- Points are never edited. points_ledger is append-only: the balance
-- is SUM(points) per member, and corrections are new rows.
-- Timestamps are stored in UTC and shown in IST.
-- ============================================================

CREATE TABLE IF NOT EXISTS `activity_types` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(160) NOT NULL,
  `category` enum('learn','contribute','community','organisation') NOT NULL,
  `points` int(10) UNSIGNED NOT NULL,
  `needs_evidence` tinyint(1) NOT NULL DEFAULT 0,
  `one_time` tinyint(1) NOT NULL DEFAULT 0,        -- can be awarded to a member only once
  `member_claimable` tinyint(1) NOT NULL DEFAULT 0,  -- members may claim it (reviewers decide); never the built-in ones
  `cooldown_days` smallint(5) UNSIGNED DEFAULT NULL,   -- a member can claim it again only after this many days (a repeating claim)
  -- Used from Phase 2 (event finalise): a meetup under the minimum pays below_min_points.
  `min_attendees` int(10) UNSIGNED DEFAULT NULL,
  `below_min_points` int(10) UNSIGNED DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`),
  UNIQUE KEY `uniq_activity_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Used from Phase 2. Created now so point_awards can reference it.
CREATE TABLE IF NOT EXISTS `events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event_ref` varchar(40) NOT NULL,                 -- 'ch-2026-11', 'mehfil-2026-11', 'taw-2026-11'
  `event_type` enum('conversation_hour','mehfil','taw','club_session','other') NOT NULL,
  `title` varchar(160) NOT NULL,
  `held_on` date NOT NULL,
  `status` enum('Planned','Held','Finalised','Cancelled') NOT NULL DEFAULT 'Planned',
  `finalised_by_email` varchar(255) DEFAULT NULL,
  `finalised_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `event_ref` (`event_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `event_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event_id` int(11) NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `role` enum('attendee','host','cohost','guest','organiser','logistics','trainer') NOT NULL DEFAULT 'attendee',
  `days_attended` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_event_member` (`event_id`,`member_id`),
  CONSTRAINT `fk_event_attendance_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Everything that can become points passes through here first.
-- Under SECOND_APPROVAL_AT (150, see PointsModel) the creating reviewer's action is the approval.
-- At or over it, a different reviewer must approve before a ledger row exists.
CREATE TABLE IF NOT EXISTS `point_awards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` varchar(40) NOT NULL,
  `activity_type_id` int(11) NOT NULL,
  `event_id` int(11) DEFAULT NULL,
  `source_ref` varchar(60) DEFAULT NULL,         -- where an automatic award came from, e.g. 'ch-session-14'
  `points` int(10) UNSIGNED NOT NULL,               -- the activity's points; revised when an organiser changes them
  `tier` enum('standard','below_min') NOT NULL DEFAULT 'standard',   -- below_min: a host award under the minimum attendance
  `evidence_url` varchar(500) DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `status` enum('Needs Second Approval','Approved','Rejected') NOT NULL,
  `created_by_email` varchar(255) NOT NULL,
  `first_reviewer_email` varchar(255) NOT NULL,
  `second_reviewer_email` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  -- Event awards can't be doubled up. (Manual awards have a NULL event_id, which MySQL treats as distinct.)
  UNIQUE KEY `uniq_award_event` (`member_id`,`activity_type_id`,`event_id`),
  -- One award per member, activity and source, so "Award now" for a session can be re-run safely.
  UNIQUE KEY `uniq_award_source` (`member_id`,`activity_type_id`,`source_ref`),
  KEY `idx_award_status` (`status`),
  KEY `activity_type_id` (`activity_type_id`),
  KEY `event_id` (`event_id`),
  CONSTRAINT `fk_point_awards_activity` FOREIGN KEY (`activity_type_id`) REFERENCES `activity_types` (`id`),
  CONSTRAINT `fk_point_awards_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `goodies` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `points_cost` int(10) UNSIGNED NOT NULL,
  `variants_json` JSON DEFAULT NULL,                -- e.g. ["S","M","L","XL"]; NULL = no choice needed
  `stock_json` text DEFAULT NULL,
  `images_json` text DEFAULT NULL,                  -- [{"file":"7f3a9c1e5b2d4a60.jpg","alt":"..."}]; first is the cover; NULL = no pictures
  `max_per_order` tinyint(3) UNSIGNED DEFAULT NULL,   -- most units of this goody in one order, across all sizes; NULL = no limit
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_goody_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- delivery_method .. email_sent_at record how an order was sent when it is marked Shipped:
--   delivery_method   'courier' (courier + consignment/AWB number, optional tracking link)
--                     or 'hand'  (handed over personally: who, where, when, in handover_note)
--   dispatched_by     the reviewer, dispatched_at the time (UTC, shown in IST)
--   email_sent_at     when the member was emailed; NULL = not emailed yet ("Send email again" is offered)
-- None of this is personal data like the address is, so it stays after shipping_json is scrubbed.
CREATE TABLE IF NOT EXISTS `redemptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(12) NOT NULL,               -- e.g. 'GD-7K4N9XQ2', unrelated to id
  `member_id` varchar(40) NOT NULL,
  `goody_id` int(11) DEFAULT NULL,                   -- unused by new orders (see redemption_items); kept for orders made before carts
  `variant` varchar(60) DEFAULT NULL,
  `points_spent` int(10) UNSIGNED NOT NULL,         -- snapshot of the price at redemption
  `shipping_json` JSON DEFAULT NULL,                -- scrubbed after delivery: PointsModel::scrubShipping()
  `status` enum('Requested','Ordered','Shipped','Delivered','Cancelled') NOT NULL DEFAULT 'Requested',
  `delivery_method` enum('courier','hand') DEFAULT NULL,   -- courier: courier + AWB; hand: handed over personally (details in handover_note)
  `courier` varchar(60) DEFAULT NULL,
  `awb` varchar(80) DEFAULT NULL,                   -- the courier's consignment number; not the GD- tracking ID
  `tracking_url` varchar(500) DEFAULT NULL,         -- optional link pasted from the courier's site
  `handover_note` varchar(255) DEFAULT NULL,        -- hand delivery: who, where, when
  `dispatched_by` varchar(255) DEFAULT NULL,        -- the reviewer
  `dispatched_at` datetime DEFAULT NULL,            -- UTC, shown in IST
  `email_sent_at` datetime DEFAULT NULL,            -- NULL = member not emailed yet ("Send email again" is offered)
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  KEY `idx_redemption_member` (`member_id`),
  KEY `idx_redemption_status` (`status`),
  KEY `goody_id` (`goody_id`),
  CONSTRAINT `fk_redemptions_goody` FOREIGN KEY (`goody_id`) REFERENCES `goodies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An order (one row in redemptions, one GD- tracking ID) holds its goodies as items.
CREATE TABLE IF NOT EXISTS `redemption_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `redemption_id` int(11) NOT NULL,
  `goody_id` int(11) NOT NULL,
  `variant` varchar(60) DEFAULT NULL,
  `qty` smallint(5) UNSIGNED NOT NULL DEFAULT 1,
  `qty_refunded` smallint(5) UNSIGNED NOT NULL DEFAULT 0,   -- units refunded so far; qty - qty_refunded still ships
  `points_each` int(10) UNSIGNED NOT NULL,                  -- the price at order time
  PRIMARY KEY (`id`),
  KEY `idx_item_redemption` (`redemption_id`),
  KEY `idx_item_goody` (`goody_id`),
  CONSTRAINT `fk_items_redemption` FOREIGN KEY (`redemption_id`) REFERENCES `redemptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_items_goody` FOREIGN KEY (`goody_id`) REFERENCES `goodies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per refund action (a whole order, or some units of one line). Each has its own ledger row.
CREATE TABLE IF NOT EXISTS `redemption_refunds` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `redemption_id` int(11) NOT NULL,
  `item_id` int(11) NOT NULL,
  `qty` smallint(5) UNSIGNED NOT NULL,
  `points` int(10) UNSIGNED NOT NULL,
  `reason` varchar(255) NOT NULL,                           -- shown to the member on My orders
  `restocked` tinyint(1) NOT NULL DEFAULT 0,
  `refunded_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_refund_redemption` (`redemption_id`),
  KEY `idx_refund_item` (`item_id`),
  CONSTRAINT `fk_refunds_redemption` FOREIGN KEY (`redemption_id`) REFERENCES `redemptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_refunds_item` FOREIGN KEY (`item_id`) REFERENCES `redemption_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only. The application only inserts and reads here.
CREATE TABLE IF NOT EXISTS `points_ledger` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` varchar(40) NOT NULL,
  `points` int(11) NOT NULL,                        -- + award or refund, - redemption or reversal
  `entry_type` enum('award','redemption','refund','reversal','revaluation') NOT NULL,   -- revaluation: an activity's points were changed
  `award_id` int(11) DEFAULT NULL,
  `redemption_id` int(11) DEFAULT NULL,
  `refund_id` int(11) NOT NULL DEFAULT 0,           -- 0 for an award or an order's debit; the redemption_refunds id for a refund
  `reason` varchar(255) NOT NULL,
  `actor_email` varchar(255) NOT NULL,              -- snapshot, like audit_log.actor_email
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ledger_award` (`award_id`),                          -- one ledger row per approved award
  UNIQUE KEY `uniq_ledger_redemption` (`redemption_id`,`entry_type`,`refund_id`),   -- one debit per order, and one row per refund
  KEY `idx_ledger_member` (`member_id`),
  CONSTRAINT `fk_points_ledger_award` FOREIGN KEY (`award_id`) REFERENCES `point_awards` (`id`),
  CONSTRAINT `fk_points_ledger_redemption` FOREIGN KEY (`redemption_id`) REFERENCES `redemptions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who hosted each Conversation Hour session (ch_sessions has no host), so hosts can be awarded points.
-- Kept apart from the Community records tables: logging attendance and awarding points are different roles.
CREATE TABLE IF NOT EXISTS `ch_session_hosts` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `added_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_session_host` (`session_id`,`member_id`),
  CONSTRAINT `fk_ch_host_session` FOREIGN KEY (`session_id`) REFERENCES `ch_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Goodies: members can claim points
--
-- A claim is a member's request for points for something DCW does not log
-- itself (a first edit, mentoring a newcomer, ...). A reviewer approves it,
-- which creates an ordinary point_awards row with source_ref 'claim-<id>'
-- (so the second-approval rule, strikes, audit log and the unique keys that
-- stop double awards apply exactly as for any other award), or rejects it,
-- or asks for more information. Timestamps are UTC, shown in IST.
-- ============================================================

CREATE TABLE IF NOT EXISTS `point_claims` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tracking_id` varchar(12) NOT NULL,               -- e.g. 'PC-7K4N9XQ2'
  `member_id` varchar(40) NOT NULL,
  `activity_type_id` int(11) NOT NULL,
  `event_date` date NOT NULL,                       -- when the member did it (claims close 90 days after)
  `evidence_url` varchar(500) DEFAULT NULL,
  `note` varchar(1000) DEFAULT NULL,                -- the member's own words
  `status` enum('Submitted','Needs info','Approved','Rejected','Withdrawn') NOT NULL DEFAULT 'Submitted',
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(1000) DEFAULT NULL,       -- the reason, shown to the member
  `award_id` int(11) DEFAULT NULL,                  -- the award an approval created
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tracking_id` (`tracking_id`),
  KEY `idx_claim_member` (`member_id`,`status`),
  KEY `idx_claim_status` (`status`),
  KEY `activity_type_id` (`activity_type_id`),
  KEY `award_id` (`award_id`),
  CONSTRAINT `fk_point_claims_activity` FOREIGN KEY (`activity_type_id`) REFERENCES `activity_types` (`id`),
  CONSTRAINT `fk_point_claims_award` FOREIGN KEY (`award_id`) REFERENCES `point_awards` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The conversation on a claim ("Needs info" and the member's reply).
CREATE TABLE IF NOT EXISTS `point_claim_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `claim_id` int(11) NOT NULL,
  `sender` enum('reviewer','member') NOT NULL,
  `author` varchar(255) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_claim` (`claim_id`,`id`),
  CONSTRAINT `fk_claim_msg_claim` FOREIGN KEY (`claim_id`) REFERENCES `point_claims` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Event cards (printed participation cards, e.g. Train a Wikipedian)
--
-- An organizer or owner creates an event, adds its people (mentees imported
-- from CONFIRMED scholarship awardees, organisers and facilitators added by
-- hand or by CSV) and downloads a print file. See EventCardModel.
--
-- Separate from the Goodies "events" table above on purpose: that one records
-- who attended for points; these tables exist only to print and verify cards.
-- The card_ prefix keeps the two apart.
--
--   card_participants.token           random 32 characters; the QR code on the back opens
--                                     /event-card/<token>. The token says nothing about the person.
--                                     Re-issuing a card overwrites it, so the old QR stops working;
--                                     removing a person deletes the row, which does the same.
--   card_participants.application_id  the scholarship application a mentee was imported from. The UNIQUE
--                                     key stops one application being imported twice into one event.
--                                     NULL for organisers and facilitators (several NULLs are allowed).
--   card_participants.name            the name exactly as printed; editable before printing
--   card_participants.affiliation     empty means "Deoband Community Wikimedia" on the card
--   card_events.logo_key              file name without extension in assets/chapters/ (png or svg)
--
-- Deleting an event deletes its participants (ON DELETE CASCADE), which is the retention rule:
-- delete the event once the cards are no longer needed.
-- ============================================================

CREATE TABLE IF NOT EXISTS `card_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `edition` varchar(80) NOT NULL DEFAULT '',
  `logo_key` varchar(60) DEFAULT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `card_participants` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event_id` int(11) NOT NULL,
  `application_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `role` varchar(32) NOT NULL,                      -- Mentee, Organiser, Facilitator (see EventCardModel::ROLES)
  `affiliation` varchar(120) NOT NULL DEFAULT '',
  `token` char(32) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_card_participants_token` (`token`),
  UNIQUE KEY `uq_card_participants_event_app` (`event_id`,`application_id`),
  KEY `idx_card_participants_event` (`event_id`),
  CONSTRAINT `fk_card_participants_event` FOREIGN KEY (`event_id`) REFERENCES `card_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_card_participants_application` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Default settings rows
--
-- internet_settings and reimbursement_settings each hold a single row
-- (id = 1) that the app reads. Nothing else creates it, so a fresh install
-- would otherwise have both programmes stuck closed with no way to switch
-- them on. Both rows start SWITCHED OFF (is_active = 0); an organizer turns
-- them on from the admin workspace. INSERT IGNORE leaves any existing row
-- untouched.
-- ============================================================

INSERT IGNORE INTO `internet_settings` (`id`, `is_active`, `max_amount_paise`)
VALUES (1, 0, 100000);

INSERT IGNORE INTO `reimbursement_settings` (`id`, `is_active`, `cash_threshold_paise`, `expense_categories`, `instructions`)
VALUES (1, 0, 80000, JSON_ARRAY('Travel', 'Accommodation', 'Food', 'Other'), NULL);

-- Goodies starter data: a draft to adjust, not a decision. Goodies are seeded
-- INACTIVE so nothing shows to members until a support reviewer has set real
-- prices and switched them on. INSERT IGNORE (activity_types.code and
-- goodies.name are unique) means a re-run never duplicates or overwrites rows.
INSERT IGNORE INTO `activity_types` (`code`,`name`,`category`,`points`,`needs_evidence`,`min_attendees`,`below_min_points`,`one_time`) VALUES
  ('ch_attend',            'Attend a Conversation Hour',                'learn',      20,  0, NULL, NULL, 0),
  ('ch_host',              'Host a Conversation Hour',                  'community',  100, 0, 3,    50, 0),
  ('mehfil_attend',        'Attend a Mehfil-e-Wiki',                    'learn',      30,  0, 6,    15, 0),
  ('mehfil_host',          'Host a Mehfil-e-Wiki',                      'community',  120, 0, 6,    60, 0),
  ('taw_graduate',         'Train a Wikipedian: graduated (April 2026 onwards)', 'learn', 140, 1, NULL, NULL, 1),
  ('first_edit',           'First verified edit (one-time)',            'contribute', 30,  1, NULL, NULL, 1),
  ('mentor_first_edit',    'Mentor a newcomer to their first edit',     'community',  100, 1, NULL, NULL, 0),
  ('mentor_first_article', 'Mentor a newcomer to their first article',  'community',  150, 1, NULL, NULL, 0);

INSERT IGNORE INTO `goodies` (`name`,`description`,`points_cost`,`variants_json`,`max_per_order`,`is_active`) VALUES
  ('Sticker pack', 'DCW stickers.',       50,  NULL, NULL, 0),
  ('Notebook',     'DCW kraft notebook.', 150, NULL, 2,    0),
  ('Mug',          'DCW mug.',            300, NULL, 1,    0),
  ('T-shirt',      'DCW T-shirt.',        500, JSON_ARRAY('S','M','L','XL','XXL'), 1, 0);

-- A sensible starting set of claimable activities; reviewers can change it
-- from the Activities and points tab. Safe to re-run.
UPDATE `activity_types` SET `member_claimable` = 1
 WHERE `code` IN ('first_edit','mentor_first_edit','mentor_first_article');

INSERT IGNORE INTO `activity_types`
  (`code`,`name`,`category`,`points`,`needs_evidence`,`one_time`,`member_claimable`,`cooldown_days`,`is_active`)
VALUES ('edits_100_30d','Made 100+ edits in the last 30 days','contribute',100,1,0,1,30,0);
-- Used when contest results are published. Inactive, so it can't be awarded or claimed by hand.
INSERT IGNORE INTO `activity_types` (`code`,`name`,`category`,`points`,`is_active`)
VALUES ('contest_prize','Contest prize','contribute',1,0);

-- ============================================================
-- Gadgets (assets): inventory, borrow requests, loans, quarterly reports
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
--   visibility   'public' = listed on /asset_register. New gadgets start 'hidden'. Retiring sets it back to 'hidden'.
--   status       In stock -> Reserved (a request is pending) -> Issued -> Return requested -> In stock,
--                or Under repair / Retired / Lost.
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
--   recall_*             set when staff recall the gadget. Return is by recorded handover; return_method
--                        'courier' is allowed only for gadget types that permit shipping (none today; never laptops).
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
  `handover_proposal` varchar(300) DEFAULT NULL,
  `picker_member_id` varchar(40) DEFAULT NULL,
  `pickup_note` varchar(300) DEFAULT NULL,
  `pickup_set_at` datetime DEFAULT NULL,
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

-- One row per recall. Cancel a recall and start another and you get two rows, so a chat never leaks across them.
--   status     Open -> Completed (the gadget was received) or Cancelled.
--   closed_at  set when it stops being Open. The retention job deletes the chat 30 days after this.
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

-- One row per collector DCW asks. Reassigning closes the old row and makes a new one, so history is kept.
--   status  Assigned -> Accepted -> Collected -> Delivered (DCW received it from the picker)
--           or Declined, Cleared (staff removed the picker), Reversed (staff undid a wrong "collected").
--   handed_over_at   the holder said "I handed it over" (informational; only the picker's tap moves custody)
--   collected_*      the picker's confirmation, with the condition they saw and the agreement version they accepted
--   Open rows: at most one per recall (open_recall_id is the recall id while the row is Assigned/Accepted/Collected).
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

-- The chat. Belongs to a recall.
--   sender       staff = the DCW team (shown to members as "DCW team"); holder; picker; system = lines like "Pickup arranged".
--                'member' is the old name for holder, kept only so existing rows stay valid; AssetModel treats it as holder.
--   pickup_id    NULL = written before any picker was assigned: visible to the holder and DCW only.
--                Set = shared thread of that pickup: visible to the holder, that picker and DCW. A later picker never sees earlier pickups' messages.
--   is_internal  1 = staff-only note. Never returned to a member.
--   hidden_*     staff moderation. A hidden message is shown to members as "Removed by the DCW team".
--   author       raw Member ID or staff email. Staff only. Members are shown a display name computed by AssetModel.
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

-- Read and notification state, one row per member per recall (holder and picker).
--   last_read_message_id  drives the unread badge.
--   last_notified_at      throttles the generic "you have a new message" email (one per 6 hours while unread).
--                         Set only after the email was really sent, so a failed send is tried again.
CREATE TABLE IF NOT EXISTS `asset_message_reads` (
  `recall_id` int(11) NOT NULL,
  `member_id` varchar(40) NOT NULL,
  `last_read_message_id` int(11) NOT NULL DEFAULT 0,
  `last_notified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`recall_id`,`member_id`),
  CONSTRAINT `fk_asset_reads_recall` FOREIGN KEY (`recall_id`) REFERENCES `asset_recalls` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- asset_reminders.kind additionally holds (comment only, the column is a varchar):
--   'recall_notice', 'recall_due_soon', 'recall_late', 'recall_final',
--   'pickup_unanswered', 'holder_unanswered', 'pickup_uncollected'   (staff escalations, one per recall)

-- Overdue recalls and "default" (see migrations/051_assets_default.sql). One row per loan at most.
--   Flagged   the daily job found the recalled gadget still with its holder 3 days after the due date (agreement v3+ only)
--   Defaulted a staff member confirmed it: blocks new loans, approvals and pickups; noted on the member's profile
--   Dismissed staff decided it was not a default
--   Cleared   staff lifted a default after the member wrote to DCW Support. A default never expires by itself.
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
--         'recall_notice', 'recall_due_soon', 'recall_late', 'recall_final'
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

-- ============================================================
-- Wikimedia activity (members with a verified Wikimedia username)
--
-- Filled by cron/fetch_wiki_activity.php; pages only read it.
-- Days are UTC. Rows are deleted once a member is no longer eligible.
-- ============================================================

CREATE TABLE IF NOT EXISTS `wiki_activity_members` (
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `global_edits` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `complete` tinyint(1) NOT NULL DEFAULT 0,   -- 0 = at least one wiki failed on the last run
  `fetched_at` datetime NOT NULL,
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Edit count per wiki at the last successful fetch: unchanged means nothing new to fetch.
CREATE TABLE IF NOT EXISTS `wiki_activity_wikis` (
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(64) NOT NULL,
  `editcount` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`member_id`,`wiki`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_activity_daily` (
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(64) NOT NULL,
  `day` date NOT NULL,
  `edits` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`member_id`,`wiki`,`day`),
  KEY `idx_wad_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Contests (members join, edits are fetched from Wikimedia, a jury
-- accepts or rejects each page). All times are UTC.
-- Filled by /admin/contests, /member/contests and cron/fetch_contests.php.
-- ============================================================

CREATE TABLE IF NOT EXISTS `contests` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` varchar(60) NOT NULL,
  `name` varchar(160) NOT NULL,
  `rules` text NOT NULL,
  `wikis` varchar(500) NOT NULL,               -- ONE domain, fixed by the organiser (e.g. ur.wikipedia.org)
  `jurors` varchar(1000) NOT NULL DEFAULT '',  -- Wikimedia usernames, one per line; jury cannot enter
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `min_new_words` int(10) UNSIGNED NOT NULL,
  `min_expand_words` int(10) UNSIGNED NOT NULL,
  `points_new` smallint(5) UNSIGNED NOT NULL,
  `points_expand` smallint(5) UNSIGNED NOT NULL,
  `status` enum('draft','open','closed') NOT NULL DEFAULT 'draft',
  `created_by` varchar(255) NOT NULL,
  `type` enum('article','photo') NOT NULL DEFAULT 'article',
  `wiki_page` varchar(255) NOT NULL DEFAULT '',   -- event page on dcwwiki.org, if any
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contest_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_participants` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `fetched_at` datetime DEFAULT NULL,
  `notify_email` varbinary(512) DEFAULT NULL,     -- encrypted; cleared when results are published
  PRIMARY KEY (`contest_id`,`member_id`),
  CONSTRAINT `fk_cp_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_pages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `wiki` varchar(80) NOT NULL,
  `page_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(500) NOT NULL,
  `is_new` tinyint(1) NOT NULL,
  `words` int(11) NOT NULL,
  `refs` int(10) UNSIGNED DEFAULT NULL,        -- references added; NULL = not checked yet
  `decision` enum('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  `comment` varchar(500) DEFAULT NULL,
  `reviewed_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contest_page` (`contest_id`,`member_id`,`wiki`,`page_id`),
  CONSTRAINT `fk_cpg_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Higher score levels. The first level is contests.min_*_words / points_*.
CREATE TABLE IF NOT EXISTS `contest_score_tiers` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `is_new` tinyint(1) NOT NULL,
  `min_words` int(10) UNSIGNED NOT NULL,
  `score` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`contest_id`,`is_new`,`min_words`),
  CONSTRAINT `fk_cst_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Project ledger (finance and owner)
CREATE TABLE IF NOT EXISTS `finance_categories` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(100) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `requestable` tinyint(1) NOT NULL DEFAULT 1,
  UNIQUE KEY `uq_fc_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_projects` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(200) NOT NULL,
  `wmf_ref` varchar(100) NOT NULL DEFAULT '',
  `iiith_ref` varchar(100) NOT NULL DEFAULT '',
  `drive_url` varchar(500) NOT NULL DEFAULT '',
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `original_ends_on` date NOT NULL,
  `approved_total_paise` bigint(20) DEFAULT NULL,  -- NULL: the approved budget lines are added up instead
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What DCW asked for and what WMF approved (NULL until decided), per category and component.
CREATE TABLE IF NOT EXISTS `finance_budget_lines` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `component` enum('project','staff') NOT NULL,
  `requested_paise` bigint(20) NOT NULL DEFAULT 0,
  `approved_paise` bigint(20) DEFAULT NULL,
  UNIQUE KEY `uq_fbl` (`project_id`,`category_id`,`component`),
  CONSTRAINT `fk_fbl_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`),
  CONSTRAINT `fk_fbl_category` FOREIGN KEY (`category_id`) REFERENCES `finance_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_budget_moves` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `from_line` int(10) UNSIGNED NOT NULL,
  `to_line` int(10) UNSIGNED NOT NULL,
  `amount_paise` bigint(20) NOT NULL,
  `moved_on` date NOT NULL,
  `reason` varchar(500) NOT NULL,
  `attachment` varchar(255) NOT NULL DEFAULT '',
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  CONSTRAINT `fk_fbm_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_date_changes` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `old_end` date NOT NULL,
  `new_end` date NOT NULL,
  `reason` varchar(500) NOT NULL,
  `attachment` varchar(255) NOT NULL DEFAULT '',
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  CONSTRAINT `fk_fdc_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_releases` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `released_on` date NOT NULL,
  `component` enum('project','staff','interest') NOT NULL,
  `gross_paise` bigint(20) NOT NULL,
  `tds_paise` bigint(20) NOT NULL,
  `net_paise` bigint(20) NOT NULL,
  `bank_ref` varchar(100) NOT NULL DEFAULT '',
  `attachment` varchar(255) NOT NULL DEFAULT '',
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(255) DEFAULT NULL,
  `void_reason` varchar(500) DEFAULT NULL,
  CONSTRAINT `fk_fr_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_fund_requests` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `name` varchar(200) NOT NULL,
  `amount_paise` bigint(20) NOT NULL,
  `planned_on` date NOT NULL,
  `details` varchar(1000) NOT NULL DEFAULT '',
  `requested_by` varchar(255) NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('Pending','Reserved','Declined') NOT NULL DEFAULT 'Pending',
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(500) NOT NULL DEFAULT '',
  `reserved_paise` bigint(20) DEFAULT NULL,
  KEY `idx_ffr_project` (`project_id`,`status`),
  CONSTRAINT `fk_ffr_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`),
  CONSTRAINT `fk_ffr_category` FOREIGN KEY (`category_id`) REFERENCES `finance_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `finance_reservations` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `name` varchar(200) NOT NULL,
  `category_id` int(10) UNSIGNED DEFAULT NULL,
  `component` enum('project','staff') DEFAULT NULL,
  `amount_paise` bigint(20) NOT NULL,
  `planned_on` date NOT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `closed_at` datetime DEFAULT NULL,
  `closed_by` varchar(255) DEFAULT NULL,
  KEY `idx_fres_project` (`project_id`),
  CONSTRAINT `fk_fres_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `finance_expenses` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `seq` int(10) UNSIGNED NOT NULL,
  `spent_on` date NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `component` enum('project','staff') NOT NULL,
  `description` varchar(500) NOT NULL,
  `location` varchar(200) NOT NULL DEFAULT '',
  `units` decimal(10,2) NOT NULL,
  `unit_paise` bigint(20) NOT NULL,
  `total_paise` bigint(20) NOT NULL,
  `inr_per_usd` decimal(10,4) NOT NULL,
  `vendor` varchar(200) NOT NULL DEFAULT '',
  `payment_mode` varchar(30) NOT NULL DEFAULT '',
  `txn_ref` varchar(100) NOT NULL DEFAULT '',
  `receipt_no` varchar(100) NOT NULL DEFAULT '',
  `receipt_status` varchar(50) NOT NULL DEFAULT '',
  `receipt_file` varchar(255) NOT NULL DEFAULT '',
  `fingerprint` char(64) NOT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(255) DEFAULT NULL,
  `void_reason` varchar(500) DEFAULT NULL,
  `reservation_id` int(10) UNSIGNED DEFAULT NULL,
  UNIQUE KEY `uq_fe_seq` (`project_id`,`seq`),
  KEY `idx_fe_fingerprint` (`project_id`,`fingerprint`),
  CONSTRAINT `fk_fe_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`),
  CONSTRAINT `fk_fe_category` FOREIGN KEY (`category_id`) REFERENCES `finance_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `finance_categories` (`name`) VALUES
  ('Travel and accommodation'),
  ('Food and beverages'),
  ('Internet and services'),
  ('Communications and materials'),
  ('Logistics and space'),
  ('Equipment and tools'),
  ('Merchandise'),
  ('Administration and fees'),
  ('Prizes and awards'),
  ('CA fees'),
  ('Staff related expenses'),
  ('Other');
UPDATE `finance_categories` SET `requestable` = 0 WHERE `name` IN ('CA fees', 'Administration and fees', 'Staff related expenses');

-- People stopped from a writing contest. contest_id NULL: every writing contest not yet over when it was made.
-- Lifting keeps the row, so who did what stays on record.
CREATE TABLE IF NOT EXISTS `contest_blocks` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `contest_id` int(10) UNSIGNED DEFAULT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `blocked_by` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL,              -- UTC, like the contest dates
  `lifted_by` varchar(255) DEFAULT NULL,
  `lifted_at` datetime DEFAULT NULL,
  KEY `idx_cb_person` (`member_id`),
  KEY `idx_cb_name` (`username`),
  CONSTRAINT `fk_cb_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Questions sent to participants through Engage. The address itself is never stored here.
CREATE TABLE IF NOT EXISTS `contest_messages` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `subject` varchar(150) NOT NULL,
  `body` text NOT NULL,
  `sent_by` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL,
  KEY `idx_cm_person` (`contest_id`,`member_id`),
  CONSTRAINT `fk_cm_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Word count of a revision never changes, so each one is fetched only once.
CREATE TABLE IF NOT EXISTS `contest_revision_words` (
  `wiki` varchar(80) NOT NULL,
  `rev_id` bigint UNSIGNED NOT NULL,
  `words` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`wiki`,`rev_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Contest rewards: what each place wins.
CREATE TABLE IF NOT EXISTS `contest_rewards` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `position` tinyint UNSIGNED NOT NULL,
  `label` varchar(60) NOT NULL,
  `amount_paise` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `prize_type` enum('none','voucher','cash') NOT NULL DEFAULT 'none',
  `points` int(10) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`contest_id`,`position`),
  CONSTRAINT `fk_cr_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A frozen copy of the reward at publishing time. No cascade: payment records stay.
CREATE TABLE IF NOT EXISTS `contest_winners` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `position` tinyint UNSIGNED NOT NULL,
  `label` varchar(60) NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `amount_paise` int(10) UNSIGNED NOT NULL,
  `prize_type` enum('none','voucher','cash') NOT NULL,
  `points` int(10) UNSIGNED NOT NULL,
  `status` enum('awaiting_details','ready','paid','no_payment') NOT NULL,
  `upi_id` varchar(100) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,           -- voucher email; kept for the receipt
  `reference` varchar(255) DEFAULT NULL,
  `paid_by` varchar(255) DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `photo_id` int(10) UNSIGNED DEFAULT NULL,
  `notify_email` varbinary(512) DEFAULT NULL,     -- encrypted; cleared when paid
  `claim_token_hash` char(64) DEFAULT NULL,
  `claim_expires_at` datetime DEFAULT NULL,
  `notified_at` datetime DEFAULT NULL,
  `voucher_brand` varchar(40) DEFAULT NULL,
  `upi_masked` varchar(120) DEFAULT NULL,       -- kept for the receipt after upi_id is cleared
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_winner_place` (`contest_id`,`position`),
  UNIQUE KEY `uq_winner_member` (`contest_id`,`member_id`),
  CONSTRAINT `fk_cw_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Photo contests
CREATE TABLE IF NOT EXISTS `photo_contest_settings` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `category` varchar(255) NOT NULL,
  `min_bytes` int(10) UNSIGNED NOT NULL DEFAULT 2000000,
  PRIMARY KEY (`contest_id`),
  CONSTRAINT `fk_pcs_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contest_photos` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `page_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `uploader` varchar(255) NOT NULL,
  `uploaded_at` datetime NOT NULL,          -- first upload, UTC
  `bytes` int(10) UNSIGNED NOT NULL,        -- version as it stood at the deadline
  `width` int(10) UNSIGNED NOT NULL,
  `height` int(10) UNSIGNED NOT NULL,
  `thumb_url` varchar(1000) NOT NULL,
  `page_url` varchar(1000) NOT NULL,
  `flag` varchar(100) DEFAULT NULL,         -- why screening flagged it
  `decision` enum('auto','removed','kept') NOT NULL DEFAULT 'auto',
  `decided_by` varchar(255) DEFAULT NULL,
  `licence` varchar(80) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contest_photo` (`contest_id`,`page_id`),
  CONSTRAINT `fk_cph_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `photo_rounds` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `type` enum('yesno','rating','ranking') NOT NULL,
  `advance` int(10) UNSIGNED NOT NULL DEFAULT 0,   -- how many go through; unused for ranking (the final)
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  PRIMARY KEY (`id`),
  KEY `idx_pr_contest` (`contest_id`),
  CONSTRAINT `fk_pr_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `photo_round_entries` (
  `round_id` int(10) UNSIGNED NOT NULL,
  `photo_id` int(10) UNSIGNED NOT NULL,
  `score` decimal(6,3) DEFAULT NULL,               -- set when the round closes
  `advanced` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`round_id`,`photo_id`),
  CONSTRAINT `fk_pre_round` FOREIGN KEY (`round_id`) REFERENCES `photo_rounds` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pre_photo` FOREIGN KEY (`photo_id`) REFERENCES `contest_photos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `photo_votes` (
  `round_id` int(10) UNSIGNED NOT NULL,
  `photo_id` int(10) UNSIGNED NOT NULL,
  `juror` varchar(255) NOT NULL,                   -- ContestModel::userKey of the Wikimedia username
  `value` tinyint UNSIGNED NOT NULL,               -- yesno 0/1, rating 1-5, ranking = place (1 is best)
  PRIMARY KEY (`round_id`,`photo_id`,`juror`),
  CONSTRAINT `fk_pv_entry` FOREIGN KEY (`round_id`,`photo_id`) REFERENCES `photo_round_entries` (`round_id`,`photo_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Bulk email to members: one row per message, one row per recipient. Sent slowly by cron/send_member_bulk.php.
CREATE TABLE IF NOT EXISTS `member_bulk_emails` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `subject` varchar(150) NOT NULL,
  `body` text NOT NULL,
  `audience` varchar(20) NOT NULL,
  `created_by` varchar(190) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` enum('queued','done','cancelled') NOT NULL DEFAULT 'queued',
  `total` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `attachment_path` varchar(255) DEFAULT NULL,        -- uploads/bulk_email/..., deleted when the message is done or cancelled
  `attachment_size` int(10) UNSIGNED DEFAULT NULL,
  `attachment_sha` char(12) DEFAULT NULL,
  `doc_type` varchar(20) NOT NULL DEFAULT '',         -- names the PDF each member gets (key of MemberMessageMail::documentTypes())
  `doc_other` varchar(60) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_bulk_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Members who unsubscribed from bulk announcements (includes/unsubscribe.php).
CREATE TABLE IF NOT EXISTS `member_bulk_optout` (
  `member_id` varchar(20) NOT NULL,
  `opted_out_at` datetime NOT NULL,
  `source` varchar(20) NOT NULL DEFAULT 'link',   -- link, one-click or staff
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_bulk_recipients` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bulk_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `email` varchar(190) NOT NULL,
  `name` varchar(190) NOT NULL DEFAULT '',
  `status` enum('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bulk_email` (`bulk_id`,`email`),
  KEY `idx_bulk_status` (`bulk_id`,`status`),
  CONSTRAINT `member_bulk_recipients_ibfk_1` FOREIGN KEY (`bulk_id`) REFERENCES `member_bulk_emails` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which files in migrations/ have been applied (bin/migrate.php).
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `filename` varchar(190) NOT NULL,
  `applied_at` datetime NOT NULL,
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which team accounts accepted the confidentiality agreement, and when (UTC). See models/TeamAgreementModel.php.
CREATE TABLE IF NOT EXISTS `admin_agreements` (
  `admin_id` int(10) UNSIGNED NOT NULL,
  `version` smallint(5) UNSIGNED NOT NULL,
  `email` varchar(190) NOT NULL,
  `accepted_at` datetime NOT NULL,
  PRIMARY KEY (`admin_id`,`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
