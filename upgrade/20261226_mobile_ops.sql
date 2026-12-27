-- 美拓经营台。全部为按 tenant_id、user_id、brand_id 隔离的共用表。
-- 原有 merchant_staff 仍是人员主档，openid/appid 只代表服务号绑定。
CREATE TABLE IF NOT EXISTS la_mobile_member (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL,
  store_id bigint unsigned NOT NULL,
  staff_id bigint unsigned NOT NULL,
  phone varchar(16) NOT NULL,
  job varchar(32) NOT NULL,
  role varchar(12) NOT NULL,
  enabled tinyint unsigned NOT NULL DEFAULT 0,
  ai tinyint unsigned NOT NULL DEFAULT 0,
  activated_at int unsigned NOT NULL DEFAULT 0,
  secret_hash varchar(255) NOT NULL DEFAULT '',
  invitation char(64) NOT NULL DEFAULT '',
  invite_until int unsigned NOT NULL DEFAULT 0,
  revision int unsigned NOT NULL DEFAULT 1,
  created_at int unsigned NOT NULL,
  updated_at int unsigned NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_staff(tenant_id,user_id,staff_id),
  KEY ix_phone(tenant_id,phone,enabled), KEY ix_store(tenant_id,user_id,brand_id,store_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_session (
  token_hash char(64) NOT NULL,
  tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL,
  member_id bigint unsigned NOT NULL DEFAULT 0,
  fingerprint char(64) NOT NULL,
  purpose varchar(12) NOT NULL,
  expires_at int unsigned NOT NULL,
  PRIMARY KEY (token_hash), KEY ix_exp(expires_at), KEY ix_member(tenant_id,member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_limit (
  bucket char(64) NOT NULL PRIMARY KEY, n int unsigned NOT NULL,
  expires_at int unsigned NOT NULL, KEY ix_exp(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_asset (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL,
  store_id bigint unsigned NOT NULL DEFAULT 0,
  author bigint unsigned NOT NULL,
  type varchar(16) NOT NULL,
  title varchar(80) NOT NULL,
  body text NOT NULL,
  visibility varchar(16) NOT NULL,
  file_key varchar(72) NOT NULL DEFAULT '',
  request_key varchar(80) DEFAULT NULL,
  revision int unsigned NOT NULL DEFAULT 1,
  created_at int unsigned NOT NULL,
  updated_at int unsigned NOT NULL,
  deleted_at int unsigned DEFAULT NULL,
  UNIQUE KEY uq_request(tenant_id,user_id,brand_id,author,request_key),
  KEY ix_scope(tenant_id,user_id,brand_id,visibility,store_id,updated_at),
  KEY ix_author(tenant_id,user_id,brand_id,author,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_task (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL,
  store_id bigint unsigned NOT NULL DEFAULT 0,
  author bigint unsigned NOT NULL,
  title varchar(80) NOT NULL,
  brief text NOT NULL,
  platform varchar(24) NOT NULL,
  due_at int unsigned NOT NULL,
  needs_review tinyint unsigned NOT NULL DEFAULT 0,
  request_key varchar(80) NOT NULL,
  cancelled_at int unsigned NOT NULL DEFAULT 0,
  created_at int unsigned NOT NULL,
  UNIQUE KEY uq_request(tenant_id,user_id,brand_id,author,request_key),
  KEY ix_date(tenant_id,user_id,brand_id,due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_recipient (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL,
  store_id bigint unsigned NOT NULL,
  member_id bigint unsigned NOT NULL,
  task_id bigint unsigned NOT NULL,
  kind varchar(12) NOT NULL DEFAULT 'person',
  opened_at int unsigned NOT NULL DEFAULT 0,
  submitted_at int unsigned NOT NULL DEFAULT 0,
  reviewer bigint unsigned DEFAULT NULL,
  feedback varchar(300) NOT NULL DEFAULT '',
  attempts int unsigned NOT NULL DEFAULT 0,
  done_at int unsigned NOT NULL DEFAULT 0,
  report varchar(500) NOT NULL DEFAULT '',
  UNIQUE KEY uq_recipient(task_id,store_id,member_id),
  KEY ix_scope(tenant_id,user_id,brand_id,store_id,member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_attachment (
  task_id bigint unsigned NOT NULL, asset_id bigint unsigned NOT NULL,
  PRIMARY KEY(task_id,asset_id), KEY ix_asset(asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_audit (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, tenant_id int unsigned NOT NULL,
  user_id int unsigned NOT NULL, brand_id bigint unsigned NOT NULL, actor bigint unsigned NOT NULL,
  action varchar(40) NOT NULL, target bigint unsigned NOT NULL, created_at int unsigned NOT NULL,
  KEY ix_scope(tenant_id,user_id,brand_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS la_mobile_cover (
  tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL, store_id bigint unsigned NOT NULL, asset_id bigint unsigned NOT NULL,
  PRIMARY KEY(tenant_id,user_id,brand_id,store_id), KEY ix_asset(asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 通过同一个操作编号重试，不能重复派活或重复建立微信发布计划。
CREATE TABLE IF NOT EXISTS la_mobile_submission (
  tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL,
  brand_id bigint unsigned NOT NULL, actor bigint unsigned NOT NULL,
  action varchar(24) NOT NULL, request_key varchar(80) NOT NULL,
  digest char(64) NOT NULL, result_id bigint unsigned NOT NULL DEFAULT 0,
  created_at int unsigned NOT NULL,
  PRIMARY KEY(tenant_id,user_id,brand_id,actor,action,request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 每次提交独立留档，改派或退回不覆盖前一份凭证。未撤销时只向本店管理者及总部开放。
CREATE TABLE IF NOT EXISTS la_mobile_receipt (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, brand_id bigint unsigned NOT NULL,
  task_id bigint unsigned NOT NULL, recipient_id bigint unsigned NOT NULL, store_id bigint unsigned NOT NULL,
  member_id bigint unsigned NOT NULL, attempt int unsigned NOT NULL,
  report varchar(500) NOT NULL DEFAULT '', asset_id bigint unsigned NOT NULL DEFAULT 0,
  submitted_at int unsigned NOT NULL, reviewer bigint unsigned DEFAULT NULL,
  decision varchar(16) NOT NULL, feedback varchar(300) NOT NULL DEFAULT '', reviewed_at int unsigned DEFAULT NULL,
  UNIQUE KEY uq_version(recipient_id,attempt),
  KEY ix_history(tenant_id,user_id,brand_id,task_id,store_id), KEY ix_proof(asset_id,task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
