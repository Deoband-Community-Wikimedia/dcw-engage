-- Which uploaded files belong to which application.
CREATE TABLE IF NOT EXISTS `application_files` (
  `application_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  PRIMARY KEY (`application_id`,`file_path`),
  KEY `idx_application_files_path` (`file_path`),
  CONSTRAINT `application_files_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
