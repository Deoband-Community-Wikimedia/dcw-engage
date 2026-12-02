-- Application review: a history of decisions on each application (issue #283).
--
-- One row per decision a reviewer makes on /admin/application-review: under review, accepted, rejected,
-- asked for more information (the message is kept in `reason`), new link emailed, discarded, restored.
-- "Email a new link" reads the latest info_requested row so the applicant is reminded what was asked.
--
-- Safe to run more than once. Nothing existing changes. Until it is run the review page works as before
-- (history is simply not recorded or shown, and the send-back message is not reused).
--
-- The last three values (dispatched, marked_declined, letter_resent) are reserved for later; nothing
-- writes them yet.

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
