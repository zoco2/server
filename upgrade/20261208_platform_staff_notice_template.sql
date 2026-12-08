INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'A','同步员工通知模板','',0,'channel.official_account_setting/syncStaffTemplate','','','','',0,0,0,'','core','core_platform_official_account_syncStaffTemplate',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
WHERE p.source_menu_key='core_platform_official_account'
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu` e WHERE e.perms='channel.official_account_setting/syncStaffTemplate'
  );
