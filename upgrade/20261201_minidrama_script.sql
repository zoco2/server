CREATE TABLE IF NOT EXISTS `la_minidrama_project` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '项目 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '项目所有者用户 ID',
  `template_id` bigint unsigned DEFAULT NULL COMMENT '选用的模板 ID，独立剧本为空',
  `name` varchar(120) NOT NULL COMMENT '项目或剧本名称',
  `form_schema_json` JSON NOT NULL COMMENT '项目表单定义',
  `form_values_json` JSON NOT NULL COMMENT '项目表单值，包括人物和商品关联',
  `canvas_layout_json` JSON NULL COMMENT '项目画布的节点坐标和视口',
  `script_text` mediumtext NULL COMMENT '剧本正文',
  `final_asset_id` bigint unsigned DEFAULT NULL COMMENT '当前选用的成片素材 ID',
  `create_time` int unsigned NOT NULL COMMENT '创建时间，Unix 秒',
  `update_time` int unsigned NOT NULL COMMENT '更新时间，Unix 秒',
  `delete_time` int unsigned DEFAULT NULL COMMENT '逻辑删除时间，空表示可访问',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_project_owner` (`tenant_id`,`user_id`,`delete_time`,`update_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货项目和剧本';

-- 早期设计稿要求必须有模板。独立剧本允许不关联模板，已有项目的模板值继续保留。
SET @minidrama_script_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_project'
      AND COLUMN_NAME = 'template_id' AND IS_NULLABLE = 'NO'
), 'ALTER TABLE `la_minidrama_project` MODIFY COLUMN `template_id` bigint unsigned DEFAULT NULL COMMENT ''选用的模板 ID，独立剧本为空''', 'SELECT 1');
PREPARE minidrama_script_upgrade FROM @minidrama_script_sql;
EXECUTE minidrama_script_upgrade;
DEALLOCATE PREPARE minidrama_script_upgrade;
