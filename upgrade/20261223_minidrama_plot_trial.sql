-- 在爆款剧情平台分析任务表之后执行。只记平台试写，不写入租户作品。
CREATE TABLE IF NOT EXISTS la_minidrama_plot_trial (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 environment varchar(16) NOT NULL,
 admin_id int unsigned NOT NULL,
 job_id bigint unsigned NOT NULL,
 request_id varchar(64) COLLATE utf8mb4_bin NOT NULL,
 brief varchar(1000) NOT NULL,
 seconds tinyint unsigned NOT NULL,
 ratio varchar(8) NOT NULL,
 status varchar(20) NOT NULL,
 result json DEFAULT NULL,
 error varchar(320) NOT NULL DEFAULT '',
 create_time int unsigned NOT NULL,
 update_time int unsigned NOT NULL,
 PRIMARY KEY (id),
 UNIQUE KEY by_request (environment,admin_id,request_id),
 KEY by_job (environment,admin_id,job_id,id),
 KEY by_queue (environment,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台爆款剧情分镜剧本试写记录';

INSERT INTO la_system_menu (pid,type,name,perms,is_show,source_menu_key,create_time,update_time)
SELECT page.id,'A','测试生成','minidrama.plotSkill/trial',0,'core_platform_minidrama_plot_skill_trial',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (
 SELECT id FROM la_system_menu WHERE type='C' AND component='minidrama/plot_skill'
 ORDER BY (source_menu_key='core_platform_minidrama_plot_skill') DESC,id LIMIT 1
) page WHERE NOT EXISTS(SELECT 1 FROM la_system_menu m WHERE m.perms='minidrama.plotSkill/trial');
