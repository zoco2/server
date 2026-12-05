ALTER TABLE `la_publish_task_material_assignment`
  ADD COLUMN `kuaishou_publish_status` varchar(16) NOT NULL DEFAULT '' COMMENT '快手提交状态',
  ADD COLUMN `kuaishou_photo_id` varchar(128) NOT NULL DEFAULT '' COMMENT '快手作品标识';
