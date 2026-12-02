CREATE TABLE IF NOT EXISTS `la_minidrama_shot` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '镜头 ID',
  `tenant_id` INT UNSIGNED NOT NULL COMMENT '所属租户 ID',
  `user_id` INT UNSIGNED NOT NULL COMMENT '项目所有者用户 ID',
  `project_id` BIGINT UNSIGNED NOT NULL COMMENT '所属项目 ID',
  `sort_no` INT UNSIGNED NOT NULL COMMENT '镜头顺序，相同序号按 ID 排序',
  `name` VARCHAR(120) NOT NULL COMMENT '分镜名称',
  `prompt_template` TEXT NOT NULL COMMENT '当前提示词模板，支持引用项目表单字段',
  `dialogue` TEXT NULL COMMENT '分镜台词',
  `bindings_json` JSON NOT NULL COMMENT '首帧和角色等素材用到的表单字段路径或固定素材 ID，画布连线从绑定读取',
  `duration_ms` INT UNSIGNED NOT NULL COMMENT '该镜头的目标时长，毫秒',
  `provider` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '当前选用的 Model Hub 供应商标识',
  `model` VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '当前选用的 Model Hub 官方模型 ID',
  `model_options_json` JSON NOT NULL COMMENT '该镜头的生成选项，例如分辨率',
  `selected_video_asset_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '当前选用的单镜视频素材 ID',
  `create_time` INT UNSIGNED NOT NULL COMMENT '创建时间，Unix 秒',
  `update_time` INT UNSIGNED NOT NULL COMMENT '更新时间，Unix 秒',
  `delete_time` INT UNSIGNED DEFAULT NULL COMMENT '逻辑删除时间，空表示可访问',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_shot_project` (`tenant_id`, `user_id`, `project_id`, `delete_time`, `sort_no`, `id`),
  CHECK (`duration_ms` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='项目中的可编辑分镜';

-- 早期设计稿的分镜表没有独立台词字段。保留已有分镜，只补充该字段。
SET @minidrama_shot_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_shot' AND COLUMN_NAME = 'dialogue'
), 'SELECT 1', 'ALTER TABLE `la_minidrama_shot` ADD COLUMN `dialogue` TEXT NULL COMMENT ''分镜台词'' AFTER `prompt_template`');
PREPARE minidrama_shot_upgrade FROM @minidrama_shot_sql;
EXECUTE minidrama_shot_upgrade;
DEALLOCATE PREPARE minidrama_shot_upgrade;
