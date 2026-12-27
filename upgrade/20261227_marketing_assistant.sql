-- 工作台与经营台共用。使用非 la_ 表前缀时按部署配置替换。InnoDB，MySQL 5.7+。
CREATE TABLE IF NOT EXISTS la_assistant_thread (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    client VARCHAR(12) NOT NULL,
    brand_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    member_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    store_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    actor_role VARCHAR(16) NOT NULL,
    title VARCHAR(80) NOT NULL,
    created_at INT UNSIGNED NOT NULL,
    updated_at INT UNSIGNED NOT NULL,
    archived_at INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY actor (tenant_id,user_id,client,brand_id,member_id,store_id,actor_role,archived_at,updated_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS la_assistant_turn (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    thread_id BIGINT UNSIGNED NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    question TEXT NOT NULL,
    answer MEDIUMTEXT NOT NULL,
    operation VARCHAR(32) NOT NULL DEFAULT '',
    snapshot MEDIUMTEXT NOT NULL,
    state VARCHAR(16) NOT NULL,
    expires_at INT UNSIGNED NOT NULL DEFAULT 0,
    decided_at INT UNSIGNED NOT NULL DEFAULT 0,
    feedback TINYINT DEFAULT NULL,
    created_at INT UNSIGNED NOT NULL,
    updated_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY once_only (request_hash),
    KEY conversation (thread_id,id),
    KEY pending (thread_id,state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS la_assistant_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    thread_id BIGINT UNSIGNED NOT NULL,
    turn_id BIGINT UNSIGNED NOT NULL,
    operation VARCHAR(32) NOT NULL,
    event VARCHAR(32) NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY by_actor (tenant_id,user_id,member_id,created_at),
    KEY by_turn (turn_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS la_assistant_rate (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket),
    KEY expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
