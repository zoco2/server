-- 短剧 V1 单镜头视频。适用于已安装人物商品库、独立剧本和分镜的 MySQL 8 数据库。
-- 只扩展原表和新增模板表。历史人物任务不补造原先没有保存的提交输入。

SET @minidrama_video_job_columns = (
    SELECT JSON_OBJECTAGG(COLUMN_NAME, IS_NULLABLE)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_job'
);
SET @minidrama_video_job_base = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_job' AND EXTRA = ''
      AND ((COLUMN_NAME IN ('role_id', 'model_hub_call_id') AND COLUMN_TYPE = 'bigint unsigned')
        OR (COLLATION_NAME = 'ascii_bin' AND (
             (COLUMN_NAME IN ('provider', 'size') AND COLUMN_TYPE = 'varchar(64)')
             OR (COLUMN_NAME = 'model' AND COLUMN_TYPE = 'varchar(160)'))))
);
SET @minidrama_video_job_indices = (
    SELECT JSON_ARRAYAGG(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_job'
);
SET @minidrama_video_asset_columns = (
    SELECT JSON_OBJECTAGG(COLUMN_NAME, COLUMN_COMMENT)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_asset'
);
SET @minidrama_video_asset_indices = (
    SELECT JSON_ARRAYAGG(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_asset'
);
SET @minidrama_video_old_asset_check = (
    SELECT tc.CONSTRAINT_NAME
    FROM information_schema.TABLE_CONSTRAINTS AS tc
    JOIN information_schema.CHECK_CONSTRAINTS AS cc
      ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
    WHERE tc.TABLE_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'la_minidrama_asset'
      AND tc.CONSTRAINT_TYPE = 'CHECK'
      AND LOWER(REGEXP_REPLACE(cc.CHECK_CLAUSE, '[`()[:space:]]', '')) = 'file_idisnotnull<>job_idisnotnull'
    LIMIT 1
);
SET @minidrama_video_asset_check = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS AS tc
    JOIN information_schema.CHECK_CONSTRAINTS AS cc
      ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
    WHERE tc.TABLE_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'la_minidrama_asset'
      AND tc.CONSTRAINT_NAME = 'la_minidrama_asset_source' AND tc.ENFORCED = 'YES'
      AND LOWER(REGEXP_REPLACE(cc.CHECK_CLAUSE, '[`()[:space:]]', '')) = 'file_idisnotnullorgateway_resource_idisnotnullorjob_idisnotnull'
);

-- 旧设计稿的项目任务和素材可能有另一套字段与索引。遇到这种结构时停止，保留原数据供核对。
SET @minidrama_video_sql = IF(
    @minidrama_video_job_base = 5
      AND JSON_EXTRACT(@minidrama_video_job_columns, '$.gateway_video_id') IS NULL
      AND JSON_EXTRACT(@minidrama_video_asset_columns, '$.kind') IS NULL
      AND JSON_CONTAINS(@minidrama_video_job_indices, JSON_QUOTE('uk_minidrama_job_call'))
      AND JSON_CONTAINS(@minidrama_video_job_indices, JSON_QUOTE('uk_minidrama_job_request'))
      AND (@minidrama_video_old_asset_check IS NOT NULL OR @minidrama_video_asset_check = 1),
    'SELECT 1', 'SELECT `migration_requires_current_minidrama_v1_library_schema`'
);
PREPARE minidrama_video_upgrade FROM @minidrama_video_sql;
EXECUTE minidrama_video_upgrade;
DEALLOCATE PREPARE minidrama_video_upgrade;

SET @minidrama_video_job_alter = CONCAT_WS(', ',
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_job_columns, '$.role_id')) = 'NO',
        'MODIFY COLUMN `role_id` bigint unsigned DEFAULT NULL COMMENT ''本次生成图片的人物 ID''', NULL),
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_job_columns, '$.model_hub_call_id')) = 'NO',
        'MODIFY COLUMN `model_hub_call_id` bigint unsigned DEFAULT NULL COMMENT ''Model Hub 调用及计费记录 ID，本地任务为空''', NULL),
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_job_columns, '$.provider')) = 'NO',
        'MODIFY COLUMN `provider` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT ''提交时的供应商''', NULL),
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_job_columns, '$.model')) = 'NO',
        'MODIFY COLUMN `model` varchar(160) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT ''提交时的模型''', NULL),
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_job_columns, '$.size')) = 'NO',
        'MODIFY COLUMN `size` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT ''提交时的尺寸''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.action') IS NULL,
        'ADD COLUMN `action` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''role_image'' COMMENT ''任务类型，如 role_image、shot_video 或 compose''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.project_id') IS NULL,
        'ADD COLUMN `project_id` bigint unsigned DEFAULT NULL COMMENT ''所属项目 ID，独立人物和商品任务可为空''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.shot_id') IS NULL,
        'ADD COLUMN `shot_id` bigint unsigned DEFAULT NULL COMMENT ''所属镜头 ID，项目级任务为空''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.product_id') IS NULL,
        'ADD COLUMN `product_id` bigint unsigned DEFAULT NULL COMMENT ''所属商品 ID''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.input_json') IS NULL,
        'ADD COLUMN `input_json` JSON NULL COMMENT ''提交时冻结的提示词、素材及生成参数''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.batch_id') IS NULL,
        'ADD COLUMN `batch_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT ''同一批提交的任务编号''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.next_run_at') IS NULL,
        'ADD COLUMN `next_run_at` int unsigned NOT NULL DEFAULT 0 COMMENT ''下次查询或处理时间，Unix 秒''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_job_columns, '$.lease_until') IS NULL,
        'ADD COLUMN `lease_until` int unsigned NOT NULL DEFAULT 0 COMMENT ''任务认领到期时间，Unix 秒''', NULL),
    IF(NOT JSON_CONTAINS(@minidrama_video_job_indices, JSON_QUOTE('idx_minidrama_job_project')),
        'ADD INDEX `idx_minidrama_job_project` (`tenant_id`,`user_id`,`project_id`,`id`)', NULL),
    IF(NOT JSON_CONTAINS(@minidrama_video_job_indices, JSON_QUOTE('idx_minidrama_job_shot')),
        'ADD INDEX `idx_minidrama_job_shot` (`tenant_id`,`user_id`,`shot_id`,`id`)', NULL)
);
SET @minidrama_video_sql = IF(@minidrama_video_job_alter = '', 'SELECT 1',
    CONCAT('ALTER TABLE `la_minidrama_job` ', @minidrama_video_job_alter, ', COMMENT = ''短剧带货生成和合成任务'''));
PREPARE minidrama_video_upgrade FROM @minidrama_video_sql;
EXECUTE minidrama_video_upgrade;
DEALLOCATE PREPARE minidrama_video_upgrade;

SET @minidrama_video_asset_alter = CONCAT_WS(', ',
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_asset_columns, '$.target_kind')) = '素材所属资料类型，role 或 product',
        'MODIFY COLUMN `target_kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT ''素材所属类型，role、product、template、project 或 shot''', NULL),
    IF(JSON_UNQUOTE(JSON_EXTRACT(@minidrama_video_asset_columns, '$.target_id')) = '所属人物或商品 ID',
        'MODIFY COLUMN `target_id` bigint unsigned NOT NULL COMMENT ''素材所属对象 ID''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_asset_columns, '$.media_kind') IS NULL,
        'ADD COLUMN `media_kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''image'' COMMENT ''媒体类型，image、video 或 audio''', NULL),
    IF(JSON_EXTRACT(@minidrama_video_asset_columns, '$.output_no') IS NULL,
        'ADD COLUMN `output_no` smallint unsigned NOT NULL DEFAULT 1 COMMENT ''来源任务中的产物序号，从 1 开始''', NULL),
    IF(JSON_CONTAINS(@minidrama_video_asset_indices, JSON_QUOTE('uk_minidrama_asset_job')),
        'DROP INDEX `uk_minidrama_asset_job`', NULL),
    IF(NOT JSON_CONTAINS(@minidrama_video_asset_indices, JSON_QUOTE('uk_minidrama_asset_job_output')),
        'ADD UNIQUE INDEX `uk_minidrama_asset_job_output` (`job_id`,`output_no`)', NULL),
    IF(@minidrama_video_old_asset_check IS NOT NULL,
        CONCAT('DROP CHECK `', REPLACE(@minidrama_video_old_asset_check, '`', '``'), '`'), NULL),
    IF(@minidrama_video_asset_check = 0,
        'ADD CONSTRAINT `la_minidrama_asset_source` CHECK (`file_id` IS NOT NULL OR `gateway_resource_id` IS NOT NULL OR `job_id` IS NOT NULL)', NULL)
);
SET @minidrama_video_sql = IF(@minidrama_video_asset_alter = '', 'SELECT 1',
    CONCAT('ALTER TABLE `la_minidrama_asset` ', @minidrama_video_asset_alter, ', COMMENT = ''短剧带货素材'''));
PREPARE minidrama_video_upgrade FROM @minidrama_video_sql;
EXECUTE minidrama_video_upgrade;
DEALLOCATE PREPARE minidrama_video_upgrade;

CREATE TABLE IF NOT EXISTS `la_minidrama_template` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '模板 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '模板所有者用户 ID',
  `name` varchar(120) NOT NULL COMMENT '模板名称',
  `description` varchar(500) NOT NULL DEFAULT '' COMMENT '模板用途说明',
  `script_template` mediumtext NULL COMMENT '可引用表单字段的剧本正文',
  `form_schema_json` JSON NOT NULL COMMENT '可替换字段及其类型、校验和默认值',
  `shots_json` JSON NOT NULL COMMENT '预设分镜的稳定 key、顺序、提示词、素材绑定和默认模型设置',
  `canvas_layout_json` JSON NULL COMMENT '模板画布的默认节点坐标和视口',
  `enabled` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '模板启用状态，1 启用，0 停用',
  `create_time` int unsigned NOT NULL COMMENT '创建时间，Unix 秒',
  `update_time` int unsigned NOT NULL COMMENT '更新时间，Unix 秒',
  `delete_time` int unsigned DEFAULT NULL COMMENT '逻辑删除时间，空表示可访问',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_template_owner` (`tenant_id`,`user_id`,`delete_time`,`enabled`,`update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货模板';
