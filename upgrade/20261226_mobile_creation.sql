-- 追加在 mobile_studio 增量后。历史项目与原片保持不变。
CREATE TABLE IF NOT EXISTS la_mobile_movie_step (
 movie_id bigint unsigned NOT NULL, seq smallint unsigned NOT NULL,
 tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, revision int unsigned NOT NULL,
 kind varchar(12) NOT NULL, state varchar(16) NOT NULL DEFAULT 'pending',
 seconds smallint unsigned NOT NULL DEFAULT 0, reserved decimal(16,2) NOT NULL DEFAULT 0,
 charged decimal(16,2) DEFAULT NULL, digest char(64) NOT NULL DEFAULT '',
 remote_id bigint unsigned NOT NULL DEFAULT 0, asset_id bigint unsigned NOT NULL DEFAULT 0,
 result mediumtext DEFAULT NULL, attempts smallint unsigned NOT NULL DEFAULT 0,
 updated_at int unsigned NOT NULL,
 PRIMARY KEY (movie_id,seq), KEY owner_task(tenant_id,user_id,remote_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 只记录随机私有临时对象的路径，不记录用户凭据和签名 URL。
CREATE TABLE IF NOT EXISTS la_mobile_movie_delivery (
 object_key varchar(128) CHARACTER SET ascii NOT NULL, tenant_id int unsigned NOT NULL,
 movie_id bigint unsigned NOT NULL, revision int unsigned NOT NULL, expires_at int unsigned NOT NULL,
 destination char(64) NOT NULL,
 PRIMARY KEY (object_key), KEY cleanup(expires_at), KEY movie(movie_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
