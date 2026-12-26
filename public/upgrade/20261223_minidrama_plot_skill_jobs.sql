-- 依赖 20261223_minidrama_plot_skill_admin.sql。复用平台分析权限，任务按环境和管理员隔离。
CREATE TABLE IF NOT EXISTS la_minidrama_plot_analysis_job (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 environment varchar(16) NOT NULL,
 admin_id int unsigned NOT NULL,
 request_id varchar(64) NOT NULL,
 source_url varchar(500) COLLATE utf8mb4_bin NOT NULL,
 caption varchar(500) NOT NULL DEFAULT '',
 status varchar(16) NOT NULL DEFAULT 'queued',
 title varchar(40) NOT NULL DEFAULT '',
 result json DEFAULT NULL,
 error varchar(320) NOT NULL DEFAULT '',
 create_time int unsigned NOT NULL,
 update_time int unsigned NOT NULL,
 PRIMARY KEY (id),
 UNIQUE KEY by_request (environment,admin_id,request_id),
 KEY by_owner (environment,admin_id,id),
 KEY by_state (environment,status,update_time),
 KEY by_queue (environment,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台爆款剧情分析任务，成功后保留 Skill 草稿';
