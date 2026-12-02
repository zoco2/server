-- 先执行短剧模板建表迁移。本脚本将原来的模板分类文字迁入独立分类表，可以重复执行。
CREATE TABLE IF NOT EXISTS `la_minidrama_template_category` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '分类 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '分类所有者用户 ID',
  `name` varchar(60) NOT NULL COMMENT '分类名称',
  `create_time` int unsigned NOT NULL COMMENT '创建时间，Unix 秒',
  `update_time` int unsigned NOT NULL COMMENT '更新时间，Unix 秒',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_minidrama_template_category_owner_name` (`tenant_id`,`user_id`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='短剧带货模板分类';

SET @minidrama_category_column_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_template' AND COLUMN_NAME = 'category_id'
), 'SELECT 1', 'ALTER TABLE `la_minidrama_template` ADD COLUMN `category_id` bigint unsigned DEFAULT NULL COMMENT ''所属模板分类 ID，空表示未分类'' AFTER `user_id`');
PREPARE minidrama_category_upgrade FROM @minidrama_category_column_sql;
EXECUTE minidrama_category_upgrade;
DEALLOCATE PREPARE minidrama_category_upgrade;

SET @minidrama_category_index_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'la_minidrama_template' AND INDEX_NAME = 'idx_minidrama_template_category_owner'
), 'SELECT 1', 'ALTER TABLE `la_minidrama_template` ADD INDEX `idx_minidrama_template_category_owner` (`tenant_id`,`user_id`,`category_id`)');
PREPARE minidrama_category_upgrade FROM @minidrama_category_index_sql;
EXECUTE minidrama_category_upgrade;
DEALLOCATE PREPARE minidrama_category_upgrade;

DROP TEMPORARY TABLE IF EXISTS `tmp_minidrama_template_categories`;
CREATE TEMPORARY TABLE `tmp_minidrama_template_categories` (
  `template_id` bigint unsigned NOT NULL COMMENT '待迁移模板 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '模板所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '模板所有者用户 ID',
  `name` varchar(60) NOT NULL COMMENT '去掉首尾空白后的分类名称',
  `legacy_category` JSON NOT NULL COMMENT '读取时的原始分类值，用于更新前核对',
  PRIMARY KEY (`template_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

START TRANSACTION;

-- 收集尚未关联的有效字符串。空值、空白、非字符串、超过 60 字和无效 JSON 保留原样。
INSERT INTO `tmp_minidrama_template_categories` (`template_id`,`tenant_id`,`user_id`,`name`,`legacy_category`)
SELECT legacy.`id`, legacy.`tenant_id`, legacy.`user_id`, legacy.`name`, legacy.`legacy_category`
FROM (
    SELECT extracted.`id`, extracted.`tenant_id`, extracted.`user_id`, extracted.`legacy_category`,
           REGEXP_REPLACE(JSON_UNQUOTE(extracted.`legacy_category`), '^[[:space:]]+|[[:space:]]+$', '') AS `name`
    FROM (
        SELECT `id`, `tenant_id`, `user_id`,
               JSON_EXTRACT(IF(JSON_VALID(`form_schema_json`), `form_schema_json`, '{}'), '$.category') AS `legacy_category`
        FROM `la_minidrama_template`
        WHERE `category_id` IS NULL
    ) AS extracted
    WHERE JSON_TYPE(extracted.`legacy_category`) = 'STRING'
) AS legacy
WHERE CHAR_LENGTH(legacy.`name`) BETWEEN 1 AND 60;

SET @minidrama_category_timestamp = UNIX_TIMESTAMP();
INSERT INTO `la_minidrama_template_category` (`tenant_id`,`user_id`,`name`,`create_time`,`update_time`)
SELECT DISTINCT `tenant_id`, `user_id`, `name`, @minidrama_category_timestamp, @minidrama_category_timestamp
FROM `tmp_minidrama_template_categories`
ON DUPLICATE KEY UPDATE `id` = `la_minidrama_template_category`.`id`;

-- 关联与删除旧字段同时完成。保留其余 JSON 内容，重新核对原值防止覆盖迁移期间的改动。
UPDATE `la_minidrama_template` AS template
JOIN `tmp_minidrama_template_categories` AS pending
  ON template.`id` = pending.`template_id` AND template.`tenant_id` = pending.`tenant_id` AND template.`user_id` = pending.`user_id`
JOIN `la_minidrama_template_category` AS category
  ON category.`tenant_id` = pending.`tenant_id` AND category.`user_id` = pending.`user_id` AND category.`name` = pending.`name`
SET template.`category_id` = category.`id`,
    template.`form_schema_json` = JSON_REMOVE(template.`form_schema_json`, '$.category')
WHERE template.`category_id` IS NULL
  AND JSON_EXTRACT(IF(JSON_VALID(template.`form_schema_json`), template.`form_schema_json`, '{}'), '$.category') = pending.`legacy_category`;

COMMIT;
DROP TEMPORARY TABLE `tmp_minidrama_template_categories`;
