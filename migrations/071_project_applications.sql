-- Project applications to WMF: the budget and targets asked for, and what was approved.
CREATE TABLE IF NOT EXISTS `project_applications` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(200) NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `inr_per_usd` decimal(10,4) DEFAULT NULL,
  `ca_fee_paise` bigint(20) NOT NULL DEFAULT 0,
  `ca_fee_approved_paise` bigint(20) DEFAULT NULL,
  `status` enum('Draft','Submitted','Approved','Not funded') NOT NULL DEFAULT 'Draft',
  `project_id` int(10) UNSIGNED DEFAULT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `submitted_at` datetime DEFAULT NULL,
  `decided_by` varchar(255) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  UNIQUE KEY `uq_pa_project` (`project_id`),
  CONSTRAINT `fk_pa_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `project_application_items` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `application_id` int(10) UNSIGNED NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `details` varchar(500) NOT NULL DEFAULT '',
  `units` decimal(10,2) NOT NULL,
  `unit_paise` bigint(20) NOT NULL,
  `approved_paise` bigint(20) DEFAULT NULL,
  CONSTRAINT `fk_pai_application` FOREIGN KEY (`application_id`) REFERENCES `project_applications` (`id`),
  CONSTRAINT `fk_pai_category` FOREIGN KEY (`category_id`) REFERENCES `finance_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- metric is a key of the metrics page, or '' for an open field such as Partnerships.
CREATE TABLE IF NOT EXISTS `project_application_targets` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `application_id` int(10) UNSIGNED NOT NULL,
  `metric` varchar(40) NOT NULL DEFAULT '',
  `label` varchar(150) NOT NULL DEFAULT '',
  `target` varchar(1000) NOT NULL,
  `result` varchar(1000) NOT NULL DEFAULT '',
  CONSTRAINT `fk_pat_application` FOREIGN KEY (`application_id`) REFERENCES `project_applications` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
