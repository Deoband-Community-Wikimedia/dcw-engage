-- Goodies: activities and their points are managed in the workspace (#208).

ALTER TABLE `activity_types`
  ADD COLUMN IF NOT EXISTS `one_time` tinyint(1) NOT NULL DEFAULT 0 AFTER `needs_evidence`,
  ADD UNIQUE KEY IF NOT EXISTS `uniq_activity_name` (`name`);

-- Keep today's behaviour: these two were one-time in the code.
UPDATE `activity_types` SET `one_time` = 1 WHERE `code` IN ('first_edit', 'taw_graduate');

ALTER TABLE `point_awards`
  ADD COLUMN IF NOT EXISTS `tier` enum('standard','below_min') NOT NULL DEFAULT 'standard' AFTER `points`;

-- Host awards already made under the minimum attendance.
UPDATE `point_awards` a JOIN `activity_types` t ON t.id = a.activity_type_id
   SET a.tier = 'below_min'
 WHERE a.source_ref IS NOT NULL AND t.below_min_points IS NOT NULL
   AND t.below_min_points <> t.points AND a.points = t.below_min_points;

ALTER TABLE `points_ledger`
  MODIFY `entry_type` enum('award','redemption','refund','reversal','revaluation') NOT NULL;
