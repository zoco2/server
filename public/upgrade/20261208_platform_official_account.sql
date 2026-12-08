INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'C','微信公众号','el-icon-Setting',0,'channel.official_account_setting/getConfig','official-account','setting/official-account/index','','',0,1,0,'','core','core_platform_official_account',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
WHERE p.pid=0 AND p.type='M' AND p.paths='setting'
  AND NOT EXISTS (SELECT 1 FROM `la_system_menu` e WHERE e.source_menu_key='core_platform_official_account');

INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'A',a.label,'',0,CONCAT('channel.official_account_setting/',a.action_name),'','','','',0,0,0,'','core',CONCAT('core_platform_official_account_',a.action_name),1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
CROSS JOIN (SELECT 'setConfig' AS action_name, '保存公众号' AS label UNION ALL SELECT 'generateCredential','生成公众号凭证') a
WHERE p.source_menu_key='core_platform_official_account'
  AND NOT EXISTS (SELECT 1 FROM `la_system_menu` e WHERE e.perms=CONCAT('channel.official_account_setting/',a.action_name));
