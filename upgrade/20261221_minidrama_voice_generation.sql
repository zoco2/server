-- V1 个人角色试音回执。声音保存到角色前，仅关联当前用户自己的音频文件。
CREATE TABLE IF NOT EXISTS `la_minidrama_voice_generation` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `asset_id` bigint unsigned NOT NULL,
  `request_key` char(64) NOT NULL,
  `input_hash` char(64) NOT NULL,
  `status` varchar(16) NOT NULL,
  `direction` varchar(300) NOT NULL DEFAULT '',
  `text` varchar(80) NOT NULL,
  `file_id` bigint unsigned DEFAULT NULL,
  `duration` decimal(10,4) unsigned DEFAULT NULL,
  `error` varchar(255) NOT NULL DEFAULT '',
  `receipt` json DEFAULT NULL,
  `create_time` int unsigned NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_voice_generation_request` (`tenant_id`,`user_id`,`request_key`),
  KEY `idx_voice_generation_role` (`tenant_id`,`user_id`,`role_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
