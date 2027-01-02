-- When underspend held from a past project was spent, on what, and who approved it.
CREATE TABLE IF NOT EXISTS `finance_underspend_uses` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,            -- the project the money was left over from
  `spent_on` date NOT NULL,
  `amount_paise` bigint(20) NOT NULL,
  `activity` varchar(255) NOT NULL,
  `approved_by` varchar(150) NOT NULL,               -- the program officer
  `reported_project_id` int(10) UNSIGNED DEFAULT NULL, -- set: already part of that project's total spent
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `voided_by` varchar(255) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  CONSTRAINT `fk_fuu_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`),
  CONSTRAINT `fk_fuu_reported` FOREIGN KEY (`reported_project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
