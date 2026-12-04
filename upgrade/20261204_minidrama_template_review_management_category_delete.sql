-- 限定分类引用检查的行锁范围，并支持按分类统计全部模板。
SET @minidrama_category_delete_index_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_template' AND INDEX_NAME = 'idx_minidrama_template_category_id'
), 'SELECT 1', 'ALTER TABLE `la_minidrama_template` ADD INDEX `idx_minidrama_template_category_id` (`category_id`)');
PREPARE minidrama_category_delete_index FROM @minidrama_category_delete_index_sql;
EXECUTE minidrama_category_delete_index;
DEALLOCATE PREPARE minidrama_category_delete_index;

-- 删除平台模板分类的独立权限。使用已有管理页，兼容按组件路径手工注册的菜单。
INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`perms`,`is_show`,`source_menu_key`,`create_time`,`update_time`)
SELECT page.`id`,'A','删除共享模板分类','minidrama.templateApproval/catalogCategoryDelete',0,
    'core_platform_minidrama_template_approval_catalogCategoryDelete',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (
    SELECT COALESCE(MIN(CASE WHEN `source_menu_key`='core_platform_minidrama_template_approval' THEN `id` END),MIN(`id`)) AS `id`
    FROM `la_system_menu`
    WHERE `type`='C' AND (`source_menu_key`='core_platform_minidrama_template_approval' OR `component`='minidrama/template_approval')
) page
WHERE page.`id` IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu`
      WHERE `source_menu_key`='core_platform_minidrama_template_approval_catalogCategoryDelete'
        OR (`type`='A' AND `perms`='minidrama.templateApproval/catalogCategoryDelete')
  );
