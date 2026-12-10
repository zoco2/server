ALTER TABLE `la_publish_task_material_assignment`
    MODIFY COLUMN `run_id` bigint unsigned DEFAULT NULL COMMENT '员工任务执行轮次，门店领取为空',
    MODIFY COLUMN `staff_id` int unsigned DEFAULT NULL COMMENT '员工 ID，门店领取为空',
    ADD COLUMN `storefront_claim` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD UNIQUE KEY `uk_storefront_claim` (`tenant_id`, `user_id`, `platform`, `storefront_claim`);
