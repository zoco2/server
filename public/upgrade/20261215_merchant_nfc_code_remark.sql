ALTER TABLE `la_merchant_nfc_code` ADD COLUMN `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注';

INSERT INTO `la_system_menu`
  (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.id,'A','编辑备注','',0,'merchant.nfc_code/updateRemark','','','','',0,0,0,'','core','core_platform_merchant_nfc_code_updateRemark',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` p
WHERE p.source_menu_key='core_platform_merchant_nfc_code'
  AND NOT EXISTS (SELECT 1 FROM `la_system_menu` e WHERE e.perms='merchant.nfc_code/updateRemark');

INSERT INTO `la_tenant_system_menu`
  (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.tenant_id,p.id,'C','NFC 码牌','el-icon-Tickets',89,'merchant.nfc_code/lists','nfc-code','finance/nfc-code','','',0,1,0,'','core','core_tenant_merchant_nfc_code',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` p
WHERE p.pid=0 AND p.type='M' AND p.paths='finance'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` e WHERE e.tenant_id=p.tenant_id AND e.perms='merchant.nfc_code/lists');

INSERT INTO `la_tenant_system_menu`
  (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT p.tenant_id,p.id,'A','编辑备注','',0,'merchant.nfc_code/updateRemark','','','','',0,0,0,'','core','core_tenant_merchant_nfc_code_update_remark',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` p
WHERE p.type='C' AND p.perms='merchant.nfc_code/lists'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` e WHERE e.tenant_id=p.tenant_id AND e.perms='merchant.nfc_code/updateRemark');
