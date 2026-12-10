CREATE TABLE IF NOT EXISTS `la_merchant_impersonation` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `tenant_id` int unsigned NOT NULL,
    `admin_id` int unsigned NOT NULL,
    `brand_id` int unsigned NOT NULL,
    `user_id` int unsigned NOT NULL,
    `redirect` varchar(32) NOT NULL,
    `ticket_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `proof_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `ticket_expires_at` int unsigned NOT NULL,
    `used_at` int unsigned NOT NULL DEFAULT 0,
    `session_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `session_expires_at` int unsigned NOT NULL DEFAULT 0,
    `create_time` int unsigned NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ticket_hash` (`ticket_hash`),
    UNIQUE KEY `uk_session_hash` (`session_hash`),
    KEY `idx_tenant_admin_time` (`tenant_id`, `admin_id`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='商家代运营票据和临时会话';
