CREATE TABLE IF NOT EXISTS `la_default_work_group` (
  `tenant_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `type` ENUM('video', 'finished_image', 'copy', 'topic') NOT NULL,
  `max_uses` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`tenant_id`, `user_id`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
