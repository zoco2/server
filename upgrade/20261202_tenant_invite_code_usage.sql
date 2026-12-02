ALTER TABLE `la_tenant_invite_code`
  ADD COLUMN `used_tenant_id` int unsigned DEFAULT NULL COMMENT '创建的租户ID',
  ADD COLUMN `used_admin_id` int unsigned DEFAULT NULL COMMENT '使用邀请码的租户管理员ID',
  ADD COLUMN `used_at` int unsigned DEFAULT NULL COMMENT '使用时间';
