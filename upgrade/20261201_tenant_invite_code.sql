-- Shared platform inventory and tenant assignment.
CREATE TABLE IF NOT EXISTS `la_tenant_invite_code` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` char(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `batch_no` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `tenant_id` int unsigned DEFAULT NULL,
  `created_admin_id` int unsigned NOT NULL,
  `tenant_assigned_admin_id` int unsigned DEFAULT NULL,
  `tenant_assigned_at` int unsigned DEFAULT NULL,
  `create_time` int unsigned NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_invite_code` (`code`),
  KEY `idx_batch` (`batch_no`, `id`),
  KEY `idx_tenant` (`tenant_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台租户邀请码';

INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'C','邀请码','el-icon-Tickets',91,'merchant.invite_code/lists','invite-code','tenant/invite-code/index','','',0,1,0,'','core','core_platform_tenant_invite_code',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
WHERE p.pid=0 AND p.type='M' AND p.paths='tenant'
  AND NOT EXISTS (SELECT 1 FROM `la_system_menu` e WHERE e.source_menu_key='core_platform_tenant_invite_code');

INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'A',a.label,'',0,CONCAT('merchant.invite_code/',a.action_name),'','','','',0,0,0,'','core',CONCAT('core_platform_tenant_invite_code_',a.action_name),1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
CROSS JOIN (SELECT 'generate' AS action_name, '批量生成' AS label UNION ALL SELECT 'assignTenant','分配给租户') a
WHERE p.source_menu_key='core_platform_tenant_invite_code'
  AND NOT EXISTS (SELECT 1 FROM `la_system_menu` e WHERE e.perms=CONCAT('merchant.invite_code/',a.action_name));
