SET @minidrama_category_sort_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_template_category' AND COLUMN_NAME = 'sort'
), 'SELECT 1', 'ALTER TABLE `la_minidrama_template_category` ADD COLUMN `sort` INT NOT NULL DEFAULT 0 COMMENT ''排序'' AFTER `name`');
PREPARE minidrama_category_sort FROM @minidrama_category_sort_sql;
EXECUTE minidrama_category_sort;
DEALLOCATE PREPARE minidrama_category_sort;
