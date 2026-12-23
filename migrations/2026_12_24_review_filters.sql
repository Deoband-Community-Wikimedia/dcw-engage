-- Named review-queue filters, one set per staff account. Run once with:  php bin/migrate.php up
CREATE TABLE IF NOT EXISTS `admin_review_filters` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `name` varchar(60) NOT NULL,
  `query` varchar(1000) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_admin_name` (`admin_id`,`name`),
  CONSTRAINT `fk_review_filters_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
