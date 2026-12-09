CREATE TABLE IF NOT EXISTS `la_material_usage` (
    `tenant_id` INT UNSIGNED NOT NULL COMMENT '所属租户 ID',
    `user_id` INT UNSIGNED NOT NULL COMMENT '素材所属用户 ID',
    `asset_ref` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL COMMENT '与素材库 asset_ref 一致',
    `work_ref` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '使用该素材的成片稳定标识',
    `create_time` INT UNSIGNED NOT NULL COMMENT '业务成功使用素材的 Unix 时间戳，单位为秒',
    PRIMARY KEY (`tenant_id`, `user_id`, `asset_ref`, `work_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='素材与成功成片的使用关系';
