-- Public members directory (/members).

CREATE TABLE IF NOT EXISTS `member_directory_optout` (
  `member_id` varchar(32) NOT NULL,
  `hidden_at` datetime NOT NULL,
  `hidden_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `legacy_members` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `chapter` varchar(20) NOT NULL DEFAULT '',          -- generic | amu | jamia | photographers | '' (club not known)
  `added_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_legacy_user_chapter` (`username`,`chapter`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
