-- 新短剧带货人物和商品库。
CREATE TABLE IF NOT EXISTS `la_minidrama_role` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '人物 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '所有者用户 ID',
  `name` varchar(120) NOT NULL COMMENT '人物名称',
  `description` text NOT NULL COMMENT '人物描述，作为文生图提示词',
  `cover_asset_id` bigint unsigned DEFAULT NULL COMMENT '当前选用的人物图片素材 ID',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间',
  `update_time` int unsigned NOT NULL DEFAULT 0 COMMENT '更新时间',
  `delete_time` int unsigned DEFAULT NULL COMMENT '删除时间，空表示可用',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_role_owner` (`tenant_id`,`user_id`,`delete_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货人物库';

CREATE TABLE IF NOT EXISTS `la_minidrama_product` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '商品 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '所有者用户 ID',
  `name` varchar(120) NOT NULL COMMENT '商品名称',
  `description` text NOT NULL COMMENT '商品外观和用途',
  `brand` varchar(120) NOT NULL DEFAULT '' COMMENT '商品品牌',
  `specification` varchar(200) NOT NULL DEFAULT '' COMMENT '规格',
  `selling_points` text NOT NULL COMMENT '卖点',
  `demo_action` text NOT NULL COMMENT '短剧中的商品展示动作',
  `cover_asset_id` bigint unsigned DEFAULT NULL COMMENT '当前选用的商品主图素材 ID',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间',
  `update_time` int unsigned NOT NULL DEFAULT 0 COMMENT '更新时间',
  `delete_time` int unsigned DEFAULT NULL COMMENT '删除时间，空表示可用',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_product_owner` (`tenant_id`,`user_id`,`delete_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货商品库';

CREATE TABLE IF NOT EXISTS `la_minidrama_asset` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '素材 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '素材所有者用户 ID',
  `target_kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '素材所属资料类型，role 或 product',
  `target_id` bigint unsigned NOT NULL COMMENT '所属人物或商品 ID',
  `file_id` int unsigned DEFAULT NULL COMMENT '上传图片的租户文件 ID',
  `job_id` bigint unsigned DEFAULT NULL COMMENT '生成该素材的任务 ID',
  `gateway_resource_id` varchar(80) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '已归档的网关资源 ID',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间',
  `update_time` int unsigned NOT NULL DEFAULT 0 COMMENT '更新时间',
  `delete_time` int unsigned DEFAULT NULL COMMENT '删除时间，空表示可用',
  PRIMARY KEY (`id`),
  KEY `idx_minidrama_asset_target` (`tenant_id`,`user_id`,`target_kind`,`target_id`,`delete_time`,`id`),
  UNIQUE KEY `uk_minidrama_asset_file` (`tenant_id`,`user_id`,`target_kind`,`target_id`,`file_id`),
  UNIQUE KEY `uk_minidrama_asset_job` (`job_id`),
  CHECK ((`file_id` IS NOT NULL) <> (`job_id` IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货资料图片';

CREATE TABLE IF NOT EXISTS `la_minidrama_job` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '本地任务 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '所属租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '提交任务的用户 ID',
  `role_id` bigint unsigned NOT NULL COMMENT '本次生成图片的人物 ID',
  `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '按租户、用户和请求号生成的幂等键',
  `model_hub_call_id` bigint unsigned NOT NULL COMMENT 'Model Hub 调用及计费记录 ID',
  `provider` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '提交时的供应商',
  `model` varchar(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '提交时的模型',
  `size` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '提交时的尺寸',
  `gateway_task_id` varchar(80) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '网关异步任务 ID',
  `status` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'queued' COMMENT '任务状态',
  `reason` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT '便于定位的失败或待核对原因',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间',
  `update_time` int unsigned NOT NULL DEFAULT 0 COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_minidrama_job_request` (`request_key`),
  UNIQUE KEY `uk_minidrama_job_call` (`model_hub_call_id`),
  KEY `idx_minidrama_job_role` (`tenant_id`,`user_id`,`role_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货人物生图任务';
