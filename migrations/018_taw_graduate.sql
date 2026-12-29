-- Goodies: Train a Wikipedian becomes one "graduate" award (#196).

UPDATE `activity_types`
   SET `code` = 'taw_graduate', `name` = 'Train a Wikipedian: graduated (April 2026 onwards)',
       `points` = 140, `needs_evidence` = 1
 WHERE `code` = 'taw_day';

-- Only for a database that never had taw_day (does nothing once the row exists).
INSERT IGNORE INTO `activity_types` (`code`,`name`,`category`,`points`,`needs_evidence`,`min_attendees`,`below_min_points`) VALUES
  ('taw_graduate', 'Train a Wikipedian: graduated (April 2026 onwards)', 'learn', 140, 1, NULL, NULL);
