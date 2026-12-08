CREATE TABLE IF NOT EXISTS `la_minidrama_auto_edit_plan` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `project_id` bigint unsigned NOT NULL,
  `request_key` char(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'waiting',
  `options` json NOT NULL,
  `task_ids` json NOT NULL,
  `error_message` varchar(255) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_auto_edit_request` (`tenant_id`, `user_id`, `request_key`),
  KEY `idx_auto_edit_project` (`tenant_id`, `user_id`, `project_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
