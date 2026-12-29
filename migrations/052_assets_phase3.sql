-- Gadgets, Phase 3: one new column.

ALTER TABLE `asset_loans`
  ADD COLUMN `handover_proposal` varchar(300) DEFAULT NULL AFTER `return_tracking`;
