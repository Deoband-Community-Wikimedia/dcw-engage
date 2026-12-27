-- Which team accounts accepted the confidentiality agreement, and when (UTC). See models/TeamAgreementModel.php.
CREATE TABLE IF NOT EXISTS `admin_agreements` (
  `admin_id` int(10) UNSIGNED NOT NULL,
  `version` smallint(5) UNSIGNED NOT NULL,
  `email` varchar(190) NOT NULL,
  `accepted_at` datetime NOT NULL,
  PRIMARY KEY (`admin_id`,`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
