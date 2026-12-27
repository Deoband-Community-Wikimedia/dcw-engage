-- Gadgets, Phase 3: one new column.
-- Run ONCE on an install that already ran assets_tables.sql (Phase 1). A fresh install gets it from database.sql.
-- (MySQL has no ADD COLUMN IF NOT EXISTS: running this twice gives "Duplicate column name", which is harmless.)

ALTER TABLE `asset_loans`
  ADD COLUMN `handover_proposal` varchar(300) DEFAULT NULL AFTER `return_tracking`;
