-- 已有短剧模板管理页的权限增量。兼容通过组件路径注册的原有菜单，角色授权保持原样。
INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`perms`,`is_show`,`source_menu_key`,`create_time`,`update_time`)
SELECT page.`id`,'A',permission.`label`,CONCAT('minidrama.templateApproval/',permission.`action`),0,
    CONCAT('core_platform_minidrama_template_approval_',permission.`action`),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (
    SELECT COALESCE(MIN(CASE WHEN `source_menu_key`='core_platform_minidrama_template_approval' THEN `id` END),MIN(`id`)) AS `id`
    FROM `la_system_menu`
    WHERE `type`='C' AND (`source_menu_key`='core_platform_minidrama_template_approval' OR `component`='minidrama/template_approval')
) page
CROSS JOIN (
    SELECT 'catalogSave' `action`,'编辑共享模板' `label`
    UNION ALL SELECT 'catalogStatus','上下架共享模板'
    UNION ALL SELECT 'catalogCategories','查看共享模板分类'
    UNION ALL SELECT 'catalogCategorySave','管理共享模板分类'
) permission
WHERE page.`id` IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu`
      WHERE `source_menu_key`=CONCAT('core_platform_minidrama_template_approval_',permission.`action`)
        OR (`type`='A' AND `perms`=CONCAT('minidrama.templateApproval/',permission.`action`))
  );

INSERT INTO `la_tenant_system_menu`
    (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source_menu_key`,`create_time`,`update_time`)
SELECT page.`tenant_id`,page.`id`,'A',permission.`label`,CONCAT('minidrama.templateApproval/',permission.`action`),0,
    CONCAT('core_tenant_minidrama_template_approval_',permission.`action`),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (
    SELECT `tenant_id`,COALESCE(MIN(CASE WHEN `source_menu_key`='core_tenant_minidrama_template_approval' THEN `id` END),MIN(`id`)) AS `id`
    FROM `la_tenant_system_menu`
    WHERE `type`='C' AND (`source_menu_key`='core_tenant_minidrama_template_approval' OR `component`='minidrama/template_approval')
    GROUP BY `tenant_id`
) page
CROSS JOIN (
    SELECT 'catalogSave' `action`,'编辑共享模板' `label`
    UNION ALL SELECT 'catalogStatus','上下架共享模板'
    UNION ALL SELECT 'catalogCategories','查看共享模板分类'
    UNION ALL SELECT 'catalogCategorySave','管理共享模板分类'
) permission
WHERE NOT EXISTS (
    SELECT 1 FROM `la_tenant_system_menu`
    WHERE `tenant_id`=page.`tenant_id`
      AND (
          `source_menu_key`=CONCAT('core_tenant_minidrama_template_approval_',permission.`action`)
          OR (`type`='A' AND `perms`=CONCAT('minidrama.templateApproval/',permission.`action`))
      )
);
