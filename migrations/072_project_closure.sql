-- The report's own exchange rate, and the financial and procedural closing of a project.
ALTER TABLE `finance_projects` ADD COLUMN `inr_per_usd` decimal(10,4) DEFAULT NULL;
CREATE TABLE IF NOT EXISTS `project_closures` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `kind` enum('financial','procedural') NOT NULL,
  `closed_on` date NOT NULL,
  `drive_url` varchar(500) NOT NULL DEFAULT '',
  `snapshot` longtext DEFAULT NULL,
  `closed_by` varchar(255) NOT NULL,
  `closed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reopened_by` varchar(255) DEFAULT NULL,
  `reopened_at` datetime DEFAULT NULL,
  `reopen_reason` varchar(500) NOT NULL DEFAULT '',
  KEY `idx_pc_project` (`project_id`,`kind`),
  CONSTRAINT `fk_pc_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
