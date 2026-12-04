-- 只记录模板共享申请，不改变现有模板、素材或任何资源的可见范围。
CREATE TABLE IF NOT EXISTS `la_minidrama_template_approval` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '申请 ID',
  `template_id` bigint unsigned NOT NULL COMMENT '原模板 ID',
  `tenant_id` int unsigned NOT NULL COMMENT '申请人的租户 ID',
  `user_id` int unsigned NOT NULL COMMENT '申请人的用户 ID',
  `target_scope` varchar(8) NOT NULL COMMENT 'platform 或 tenant',
  `target_tenant_id` int unsigned NOT NULL COMMENT '目标租户，0 表示平台',
  `status` varchar(8) NOT NULL DEFAULT 'pending' COMMENT 'pending、approved 或 rejected',
  `source_revision` char(64) NOT NULL COMMENT '提交时模板版本指纹',
  `source_snapshot_json` json NOT NULL COMMENT '提交时模板内容，仅供审批',
  `reason` varchar(500) NOT NULL DEFAULT '' COMMENT '审核说明',
  `review_admin_id` int unsigned DEFAULT NULL COMMENT '处理申请的管理员 ID',
  `review_time` int unsigned NOT NULL DEFAULT 0 COMMENT '审核时间，未审核为 0',
  `create_time` int unsigned NOT NULL COMMENT '申请时间',
  `update_time` int unsigned NOT NULL COMMENT '更新时间',
  `pending_template_id` bigint unsigned GENERATED ALWAYS AS (CASE WHEN `status` = 'pending' THEN `template_id` ELSE NULL END) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_minidrama_template_approval_pending` (`pending_template_id`),
  KEY `idx_minidrama_template_approval_owner` (`tenant_id`,`user_id`,`template_id`,`id`),
  KEY `idx_minidrama_template_approval_review` (`target_scope`,`target_tenant_id`,`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货模板共享申请';
