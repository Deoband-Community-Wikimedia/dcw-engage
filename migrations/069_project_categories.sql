-- Each project has its own category list. finance_categories keeps the names; standard = 1 ones start in every new project.
ALTER TABLE `finance_categories` ADD COLUMN IF NOT EXISTS `standard` tinyint(1) NOT NULL DEFAULT 1;
CREATE TABLE IF NOT EXISTS `finance_project_categories` (
  `project_id` int(10) UNSIGNED NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `requestable` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`project_id`,`category_id`),
  CONSTRAINT `fk_fpc_project` FOREIGN KEY (`project_id`) REFERENCES `finance_projects` (`id`),
  CONSTRAINT `fk_fpc_category` FOREIGN KEY (`category_id`) REFERENCES `finance_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Existing projects keep the categories they had. Organisers cannot request communications money.
INSERT IGNORE INTO `finance_project_categories` (`project_id`, `category_id`, `active`, `requestable`)
  SELECT p.id, c.id, c.active, IF(c.name = 'Communications and materials', 0, c.requestable)
    FROM `finance_projects` p CROSS JOIN `finance_categories` c WHERE c.standard = 1;
UPDATE `finance_categories` SET `requestable` = 0 WHERE `name` = 'Communications and materials';
