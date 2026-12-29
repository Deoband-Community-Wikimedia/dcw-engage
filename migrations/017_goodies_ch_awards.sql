-- Goodies phase 2: Conversation Hour awards (#196).

ALTER TABLE `point_awards`
  ADD COLUMN IF NOT EXISTS `source_ref` varchar(60) DEFAULT NULL AFTER `event_id`,
  ADD UNIQUE KEY IF NOT EXISTS `uniq_award_source` (`member_id`,`activity_type_id`,`source_ref`);

CREATE TABLE IF NOT EXISTS `ch_session_hosts` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` int(10) UNSIGNED NOT NULL,
  `member_id` varchar(20) NOT NULL,
  `added_by` varchar(255) NOT NULL,
  `added_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_session_host` (`session_id`,`member_id`),
  CONSTRAINT `fk_ch_host_session` FOREIGN KEY (`session_id`) REFERENCES `ch_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
