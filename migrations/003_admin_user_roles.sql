-- Multiple roles per organizer account.

CREATE TABLE IF NOT EXISTS `admin_user_roles` (
  `admin_id` int(11) NOT NULL,
  `role` varchar(50) NOT NULL,
  PRIMARY KEY (`admin_id`,`role`),
  KEY `idx_role` (`role`),
  CONSTRAINT `fk_admin_user_roles_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
