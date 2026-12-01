-- likeadmin:tenant-menu-migration-v1
INSERT INTO `la_tenant_system_menu`
    (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT tenants.tenant_id,0,'C','邀请码','el-icon-Tickets',690,'merchant.invite_code/lists','invite-code','invite-code/index','','',0,1,0,'','core','core_tenant_invite_code',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (SELECT DISTINCT tenant_id FROM `la_tenant_system_menu`) tenants
WHERE NOT EXISTS (
    SELECT 1 FROM `la_tenant_system_menu` existing
    WHERE existing.tenant_id=tenants.tenant_id AND existing.source_menu_key='core_tenant_invite_code'
);
