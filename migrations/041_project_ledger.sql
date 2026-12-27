-- Project ledger for finance and owner. Safe to re-run.
CREATE TABLE IF NOT EXISTS `finance_categories` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(100) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  UNIQUE KEY `uq_fc_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_projects` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(200) NOT NULL,
  `wmf_ref` varchar(100) NOT NULL DEFAULT '',
  `iiith_ref` varchar(100) NOT NULL DEFAULT '',
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `original_ends_on` date NOT NULL,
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
  `component` enum('project','staff') NOT NULL,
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
