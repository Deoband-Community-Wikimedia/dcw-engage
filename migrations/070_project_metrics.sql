-- Project metrics: who took part, the targets, and what a fetch from the wikis found.
CREATE TABLE IF NOT EXISTS `project_metric_people` (
  `project_id` int(10) UNSIGNED NOT NULL,
  `username` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `is_organiser` tinyint(1) NOT NULL DEFAULT 0,
  `fetched_at` datetime DEFAULT NULL,
  `error` varchar(500) NOT NULL DEFAULT '',
  `pages` longtext DEFAULT NULL,
  PRIMARY KEY (`project_id`,`username`),
  CONSTRAINT `fk_pmp_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `project_metric_targets` (
  `project_id` int(10) UNSIGNED NOT NULL,
  `metric` varchar(40) NOT NULL,
  `target` int(10) UNSIGNED NOT NULL,
  PRIMARY KEY (`project_id`,`metric`),
  CONSTRAINT `fk_pmt_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
