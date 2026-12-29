-- Money in the bank held back for planned activities. An expense may draw on one reservation.
CREATE TABLE IF NOT EXISTS `finance_reservations` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `project_id` int(10) UNSIGNED NOT NULL,
  `name` varchar(200) NOT NULL,
  `amount_paise` bigint(20) NOT NULL,
  `planned_on` date NOT NULL,
  `created_by` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `closed_at` datetime DEFAULT NULL,
  `closed_by` varchar(255) DEFAULT NULL,
  KEY `idx_fres_project` (`project_id`),
  CONSTRAINT `fk_fres_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE `finance_expenses` ADD COLUMN IF NOT EXISTS `reservation_id` int(10) UNSIGNED DEFAULT NULL;
-- Organisers ask for money for an activity; finance reserves it or declines.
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
ALTER TABLE `finance_categories` ADD COLUMN IF NOT EXISTS `requestable` tinyint(1) NOT NULL DEFAULT 1;
UPDATE `finance_categories` SET `requestable` = 0 WHERE `name` IN ('CA fees', 'Administration and fees', 'Staff related expenses');
