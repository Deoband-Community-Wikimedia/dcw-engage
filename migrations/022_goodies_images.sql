-- Goodies: pictures for catalogue items.

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'goodies' AND COLUMN_NAME = 'images_json'
);

SET @sql := IF(@has_col = 0,
  'ALTER TABLE `goodies` ADD COLUMN `images_json` text DEFAULT NULL AFTER `stock_json`',
  'SELECT ''goodies.images_json already exists, nothing to do'' AS info');

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
