-- Application review: a history of decisions on each application (issue #283).

CREATE TABLE IF NOT EXISTS `application_history` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `application_id` int(11) NOT NULL,
  `decision` enum('under_review','approved','rejected','info_requested','link_resent','discarded','restored','dispatched','marked_declined','letter_resent') NOT NULL,
  `reason` text DEFAULT NULL,
  `decided_by` varchar(190) NOT NULL,
  `decided_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_app_decision` (`application_id`, `decision`, `id`),
  CONSTRAINT `application_history_ibfk_1` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
