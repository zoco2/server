ALTER TABLE `la_user_file_cate`
    ADD COLUMN `max_uses` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '每条素材最多使用次数，0表示不限' AFTER `name`;
