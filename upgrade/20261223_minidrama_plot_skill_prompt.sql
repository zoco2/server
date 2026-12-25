-- 在 20261223_minidrama_plot_skill_jobs.sql 后执行。版本 0 是代码内置默认值，无需写入数据。
CREATE TABLE IF NOT EXISTS la_minidrama_plot_prompt_version (
 version int unsigned NOT NULL COMMENT '从 1 起递增，同一旧版本只能生成一个新版本',
 prompt mediumtext NOT NULL,
 admin_id int unsigned NOT NULL,
 editor varchar(255) NOT NULL COMMENT '保存时的管理员名称',
 update_time int unsigned NOT NULL,
 PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台爆款剧情提炼指令历史';

-- 旧任务的提炼规则未知，保留 NULL，不回填当前版本。
SET @plot_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name='la_minidrama_plot_analysis_job' AND column_name='prompt_version'), 'SELECT 1',
 'ALTER TABLE la_minidrama_plot_analysis_job ADD COLUMN prompt_version int unsigned NULL');
PREPARE plot_stmt FROM @plot_ddl;
EXECUTE plot_stmt;
DEALLOCATE PREPARE plot_stmt;

SET @plot_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name='la_minidrama_plot_analysis_job' AND column_name='prompt_rules'), 'SELECT 1',
 'ALTER TABLE la_minidrama_plot_analysis_job ADD COLUMN prompt_rules mediumtext NULL');
PREPARE plot_stmt FROM @plot_ddl;
EXECUTE plot_stmt;
DEALLOCATE PREPARE plot_stmt;

INSERT INTO la_system_menu (pid,type,name,perms,is_show,source_menu_key,create_time,update_time)
SELECT page.id,'A',a.label,CONCAT('minidrama.plotSkill/',a.action),0,CONCAT('core_platform_minidrama_plot_skill_',a.action),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (
 SELECT id FROM la_system_menu WHERE type='C' AND component='minidrama/plot_skill'
 ORDER BY (source_menu_key='core_platform_minidrama_plot_skill') DESC,id LIMIT 1
) page CROSS JOIN (
 SELECT 'extractPrompt' action,'查看提炼指令' label UNION ALL SELECT 'savePrompt','保存提炼指令'
) a WHERE NOT EXISTS(SELECT 1 FROM la_system_menu m WHERE m.perms=CONCAT('minidrama.plotSkill/',a.action));
