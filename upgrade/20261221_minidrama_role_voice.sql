-- 仅保存个人角色与租户音频的关联，预览地址按需签发。
CREATE TABLE IF NOT EXISTS `la_minidrama_role_voice` (
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `file_id` int unsigned NOT NULL COMMENT '当前用户的租户音频文件 ID',
  `duration_ms` int unsigned NOT NULL COMMENT '试听时长（毫秒）',
  `source` varchar(16) NOT NULL COMMENT 'upload 或 generated',
  `direction` varchar(300) NOT NULL DEFAULT '' COMMENT '声音要求',
  `audition_text` varchar(80) NOT NULL DEFAULT '' COMMENT '试音台词',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`tenant_id`,`user_id`,`role_id`),
  KEY `idx_minidrama_voice_file` (`tenant_id`,`user_id`,`file_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧带货个人角色声音';
