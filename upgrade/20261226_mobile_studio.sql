-- 独立增量。先安装 20261226_mobile_ops.sql。自定义前缀部署需同步替换 la_。
CREATE TABLE IF NOT EXISTS la_mobile_movie (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, brand_id bigint unsigned NOT NULL,
 actor bigint unsigned NOT NULL, store_id bigint unsigned NOT NULL DEFAULT 0,
 kind varchar(12) NOT NULL, title varchar(80) NOT NULL,
 spec json NOT NULL, revision int unsigned NOT NULL DEFAULT 1,
 state varchar(16) NOT NULL DEFAULT 'draft', engine varchar(8) NOT NULL DEFAULT '',
 offer_hash char(64) NOT NULL DEFAULT '', offer_at int unsigned NOT NULL DEFAULT 0,
 charge_plan char(64) NOT NULL DEFAULT '', reserved decimal(16,2) NOT NULL DEFAULT 0, charged decimal(16,2) DEFAULT NULL,
 call_id bigint unsigned NOT NULL DEFAULT 0, asset_id bigint unsigned NOT NULL DEFAULT 0,
 message varchar(220) NOT NULL DEFAULT '', claim char(32) NOT NULL DEFAULT '',
 attempts int unsigned NOT NULL DEFAULT 0, run_at int unsigned NOT NULL DEFAULT 0,
 created_at int unsigned NOT NULL, updated_at int unsigned NOT NULL, submitted_at int unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY (id), KEY author_movies (tenant_id,user_id,brand_id,actor,store_id,updated_at,id),
 KEY worker_pick (state,run_at,id), KEY owner_calls (tenant_id,user_id,call_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_recording (
 id bigint unsigned NOT NULL AUTO_INCREMENT, tenant_id int unsigned NOT NULL,
 user_id int unsigned NOT NULL, brand_id bigint unsigned NOT NULL, actor bigint unsigned NOT NULL,
 store_id bigint unsigned NOT NULL DEFAULT 0, file_key varchar(64) NOT NULL,
 duration int unsigned NOT NULL, created_at int unsigned NOT NULL,
 PRIMARY KEY(id), KEY author_audio(tenant_id,user_id,brand_id,actor,store_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 短时外发凭据仅保存摘要，绑定到单条已授权素材和项目版本。
CREATE TABLE IF NOT EXISTS la_mobile_movie_ref (
 ticket_hash char(64) CHARACTER SET ascii NOT NULL, tenant_id int unsigned NOT NULL,
 movie_id bigint unsigned NOT NULL, revision int unsigned NOT NULL, position smallint unsigned NOT NULL,
 expires_at int unsigned NOT NULL,
 PRIMARY KEY(ticket_hash), KEY expires_at(expires_at), KEY movie_id(tenant_id,movie_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_movie_worker (
 id int unsigned NOT NULL, beat int unsigned NOT NULL, render_ok tinyint unsigned NOT NULL,
 PRIMARY KEY(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 只记录当前品牌已明确导入的 PC 图片与原件校验值，不保存云存储签名或访问令牌。
CREATE TABLE IF NOT EXISTS la_mobile_pc_image (
 asset_id bigint unsigned NOT NULL, tenant_id int unsigned NOT NULL,
 user_id int unsigned NOT NULL, brand_id bigint unsigned NOT NULL,
 source_kind varchar(16) NOT NULL, source_id bigint unsigned NOT NULL,
 source_updated bigint unsigned NOT NULL, file_key varchar(64) CHARACTER SET ascii NOT NULL,
 original_hash char(64) CHARACTER SET ascii NOT NULL,
 PRIMARY KEY(asset_id), KEY owner_images(tenant_id,user_id,brand_id,asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
