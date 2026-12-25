-- 种草卡抽奖独立于装修，未配置的门店默认关闭。按租户、商家及门店隔离。
CREATE TABLE IF NOT EXISTS `la_merchant_store_lottery` (
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `store_id` bigint unsigned NOT NULL,
  `enabled` tinyint unsigned NOT NULL DEFAULT 0,
  `prizes` text NOT NULL COMMENT '奖品名称及万分比概率 JSON',
  `revision` int unsigned NOT NULL DEFAULT 1,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`, `user_id`, `store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='门店种草卡抽奖设置';

CREATE TABLE IF NOT EXISTS `la_merchant_store_lottery_draw` (
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `store_id` bigint unsigned NOT NULL,
  `draw_day` date NOT NULL,
  `visitor_hash` char(64) CHARACTER SET ascii NOT NULL,
  `feature` varchar(32) NOT NULL COMMENT '顾客确认完成的卡片',
  `revision` int unsigned NOT NULL,
  `prizes` text NOT NULL COMMENT '当次奖品及万分比概率快照',
  `prize_index` smallint NOT NULL COMMENT '从 0 起，-1 为未中奖',
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`, `user_id`, `store_id`, `draw_day`, `visitor_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='门店种草卡每日抽奖记录';
