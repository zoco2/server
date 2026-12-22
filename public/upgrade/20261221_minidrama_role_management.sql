-- 移出仅影响“我的角色”展示。AI 图片副本通过本人已有的归档资产取图，不复制生成任务。
CREATE TABLE IF NOT EXISTS `la_minidrama_role_management` (
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `archived` tinyint unsigned NOT NULL DEFAULT 0,
  `copy_asset_id` bigint unsigned DEFAULT NULL,
  `source_asset_id` bigint unsigned DEFAULT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`,`user_id`,`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货个人角色管理';

-- 版本只记录资料和素材身份，预览时重新鉴权、签发地址。
CREATE TABLE IF NOT EXISTS `la_minidrama_role_version` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` text NOT NULL,
  `asset_id` bigint unsigned DEFAULT NULL,
  `voice_json` json DEFAULT NULL,
  `snapshot_hash` char(64) NOT NULL,
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_role_version` (`tenant_id`,`user_id`,`role_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货个人角色版本';
