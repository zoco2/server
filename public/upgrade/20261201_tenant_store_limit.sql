SET @tenant_store_limit_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_tenant' AND COLUMN_NAME = 'max_store_count'
    ),
    'SELECT 1',
    'ALTER TABLE `la_tenant` ADD COLUMN `max_store_count` int NOT NULL DEFAULT 50 COMMENT ''门店最大数量'''
);
PREPARE tenant_store_limit_stmt FROM @tenant_store_limit_sql;
EXECUTE tenant_store_limit_stmt;
DEALLOCATE PREPARE tenant_store_limit_stmt;
