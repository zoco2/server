-- 平台和租户后台的短剧模板目录及独立审核权限。
INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`icon`,`sort`,`paths`,`source_menu_key`,`create_time`,`update_time`)
SELECT 0,'M','短剧模板','el-icon-Film',61,'minidrama','core_platform_minidrama',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
WHERE NOT EXISTS (
    SELECT 1 FROM `la_system_menu` WHERE `source_menu_key`='core_platform_minidrama'
);

INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`sort`,`perms`,`paths`,`component`,`source_menu_key`,`create_time`,`update_time`)
SELECT parent.`id`,'C','模板管理',10,'minidrama.templateApproval/lists','template_approval','minidrama/template_approval',
    'core_platform_minidrama_template_approval',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` parent
WHERE parent.`source_menu_key`='core_platform_minidrama'
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu` WHERE `source_menu_key`='core_platform_minidrama_template_approval'
  );

INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`perms`,`is_show`,`source_menu_key`,`create_time`,`update_time`)
SELECT page.`id`,'A',permission.`label`,CONCAT('minidrama.templateApproval/',permission.`action`),0,
    CONCAT('core_platform_minidrama_template_approval_',permission.`action`),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` page
CROSS JOIN (
    SELECT 'detail' `action`,'查看申请' `label`
    UNION ALL SELECT 'review','审批模板'
    UNION ALL SELECT 'catalog','查看共享模板目录'
    UNION ALL SELECT 'catalogDetail','查看共享模板详情'
) permission
WHERE page.`source_menu_key`='core_platform_minidrama_template_approval'
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu`
      WHERE `source_menu_key`=CONCAT('core_platform_minidrama_template_approval_',permission.`action`)
  );

-- tenant_id=0 是新租户的核心菜单模板。现有租户同时安装各自的菜单。
INSERT INTO `la_tenant_system_menu`
    (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`paths`,`source_menu_key`,`create_time`,`update_time`)
SELECT tenant.`id`,0,'M','短剧模板','el-icon-Film',61,'minidrama','core_tenant_minidrama',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (SELECT 0 `id` UNION SELECT `id` FROM `la_tenant` WHERE COALESCE(`delete_time`,0)=0) tenant
WHERE NOT EXISTS (
    SELECT 1 FROM `la_tenant_system_menu`
    WHERE `tenant_id`=tenant.`id` AND `source_menu_key`='core_tenant_minidrama'
);

INSERT INTO `la_tenant_system_menu`
    (`tenant_id`,`pid`,`type`,`name`,`sort`,`perms`,`paths`,`component`,`source_menu_key`,`create_time`,`update_time`)
SELECT parent.`tenant_id`,parent.`id`,'C','模板管理',10,'minidrama.templateApproval/lists','template_approval','minidrama/template_approval',
    'core_tenant_minidrama_template_approval',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` parent
WHERE parent.`source_menu_key`='core_tenant_minidrama'
  AND NOT EXISTS (
      SELECT 1 FROM `la_tenant_system_menu`
      WHERE `tenant_id`=parent.`tenant_id` AND `source_menu_key`='core_tenant_minidrama_template_approval'
  );

INSERT INTO `la_tenant_system_menu`
    (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source_menu_key`,`create_time`,`update_time`)
SELECT page.`tenant_id`,page.`id`,'A',permission.`label`,CONCAT('minidrama.templateApproval/',permission.`action`),0,
    CONCAT('core_tenant_minidrama_template_approval_',permission.`action`),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` page
CROSS JOIN (
    SELECT 'detail' `action`,'查看申请' `label`
    UNION ALL SELECT 'review','审批模板'
    UNION ALL SELECT 'catalog','查看共享模板目录'
    UNION ALL SELECT 'catalogDetail','查看共享模板详情'
) permission
WHERE page.`source_menu_key`='core_tenant_minidrama_template_approval'
  AND NOT EXISTS (
      SELECT 1 FROM `la_tenant_system_menu`
      WHERE `tenant_id`=page.`tenant_id`
        AND `source_menu_key`=CONCAT('core_tenant_minidrama_template_approval_',permission.`action`)
  );
