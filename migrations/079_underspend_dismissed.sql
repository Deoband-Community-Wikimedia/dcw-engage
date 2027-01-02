-- A leftover too small or impossible to use can be dismissed: it clears the project and is not spending.
ALTER TABLE `finance_underspend_uses` ADD COLUMN IF NOT EXISTS `dismissed` tinyint(1) NOT NULL DEFAULT 0;
