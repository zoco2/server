CREATE TABLE IF NOT EXISTS `la_model_hub_seed_card_job` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '任务 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '提交人 ID',
  `store_id` int unsigned NOT NULL COMMENT '门店 ID',
  `mode` varchar(8) NOT NULL COMMENT '生成类型，copy 文案或 topic 话题',
  `output_group_id` int unsigned NOT NULL DEFAULT 0 COMMENT '目标作品组 ID，0 表示不分组',
  `quantity` int unsigned NOT NULL COMMENT '请求生成数量',
  `processed` int unsigned NOT NULL DEFAULT 0 COMMENT '已处理的目标数量，用作下一批的偏移',
  `context` text NOT NULL COMMENT '提交时的门店资料和提示词',
  `items` text NOT NULL COMMENT '按生成顺序保存的文案或话题 ID JSON 列表',
  `error` varchar(255) NOT NULL DEFAULT '' COMMENT '可向用户展示的错误或生成提示',
  `status` varchar(12) NOT NULL DEFAULT 'pending' COMMENT '任务状态，pending 待处理、running 执行中、success 完成、failed 失败',
  `lease_until` int unsigned NOT NULL DEFAULT 0 COMMENT '本批认领过期时间戳，0 表示未认领',
  PRIMARY KEY (`id`),
  KEY `owner` (`tenant_id`, `user_id`, `store_id`, `mode`, `id`),
  KEY `queue` (`status`, `lease_until`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Model Hub 种草卡文案和话题生成任务';
