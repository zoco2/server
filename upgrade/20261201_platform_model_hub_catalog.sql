-- 平台算力商城的 Model Hub 目录及手动同步权限。
INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT mall.`id`,'C','Model Hub 目录','el-icon-Connection',94,'power.model_hub/catalog','model-hub',
    'power_mall/model_hub',1,'core','core_platform_model_hub_catalog',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` mall
WHERE mall.`source_menu_key`='core_power_mall'
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu` item WHERE item.`source_menu_key`='core_platform_model_hub_catalog'
  );

INSERT INTO `la_system_menu`
    (`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT catalog.`id`,'A','同步模型与 SKU','power.model_hub/sync',0,'core','core_platform_model_hub_catalog_sync',
    1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` catalog
WHERE catalog.`source_menu_key`='core_platform_model_hub_catalog'
  AND NOT EXISTS (
      SELECT 1 FROM `la_system_menu` item WHERE item.`source_menu_key`='core_platform_model_hub_catalog_sync'
  );
