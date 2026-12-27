CREATE TABLE IF NOT EXISTS `contest_rewards` (
  `contest_id` int(10) UNSIGNED NOT NULL,
  `position` tinyint UNSIGNED NOT NULL,
  `label` varchar(60) NOT NULL,
  `amount_paise` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `prize_type` enum('none','voucher','cash') NOT NULL DEFAULT 'none',
  `points` int(10) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`contest_id`,`position`),
  CONSTRAINT `fk_cr_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A frozen copy of the reward at the time results were published. No cascade: payment records stay.
CREATE TABLE IF NOT EXISTS `contest_winners` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `contest_id` int(10) UNSIGNED NOT NULL,
  `position` tinyint UNSIGNED NOT NULL,
  `label` varchar(60) NOT NULL,
  `member_id` varchar(32) NOT NULL,
  `username` varchar(255) NOT NULL,
  `amount_paise` int(10) UNSIGNED NOT NULL,
  `prize_type` enum('none','voucher','cash') NOT NULL,
  `points` int(10) UNSIGNED NOT NULL,
  `status` enum('awaiting_details','ready','paid','no_payment') NOT NULL,
  `upi_id` varchar(100) DEFAULT NULL,
  `reference` varchar(255) DEFAULT NULL,
  `paid_by` varchar(255) DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_winner_place` (`contest_id`,`position`),
  UNIQUE KEY `uq_winner_member` (`contest_id`,`member_id`),
  CONSTRAINT `fk_cw_contest` FOREIGN KEY (`contest_id`) REFERENCES `contests` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `activity_types` (`code`,`name`,`category`,`points`,`is_active`)
VALUES ('contest_prize','Contest prize','contribute',1,0);
