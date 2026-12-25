-- 在 20261223_minidrama_plot_skill.sql 之后执行。存量平台预设保持全员可用，私人剧情仍只属于原用户。
SET @plot_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name='la_minidrama_plot_skill' AND column_name='audience'), 'SELECT 1',
 'ALTER TABLE la_minidrama_plot_skill ADD COLUMN audience varchar(12) NOT NULL DEFAULT ''all'' AFTER enabled');
PREPARE plot_stmt FROM @plot_ddl;
EXECUTE plot_stmt;
DEALLOCATE PREPARE plot_stmt;

CREATE TABLE IF NOT EXISTS la_minidrama_plot_recipient (
 skill_id bigint unsigned NOT NULL, tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL,
 PRIMARY KEY(skill_id,tenant_id,user_id), KEY by_user(tenant_id,user_id,skill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS la_minidrama_plot_recent (
 admin_id int unsigned NOT NULL, recipients json NOT NULL, update_time int unsigned NOT NULL,
 PRIMARY KEY(admin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 兼容旧站点手工配置的短剧模板目录。
INSERT INTO la_system_menu (pid,type,name,icon,sort,paths,source_menu_key,create_time,update_time)
SELECT 0,'M','短剧模板','el-icon-Film',61,'minidrama','core_platform_minidrama',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM la_system_menu WHERE type='M'
 AND (source_menu_key='core_platform_minidrama' OR paths='minidrama'));

INSERT INTO la_system_menu (pid,type,name,icon,sort,perms,paths,component,source_menu_key,create_time,update_time)
SELECT p.id,'C','爆款剧情','el-icon-MagicStick',15,'minidrama.plotSkill/lists','plot_skill','minidrama/plot_skill',
 'core_platform_minidrama_plot_skill',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM la_system_menu p
WHERE p.type='M' AND (p.source_menu_key='core_platform_minidrama' OR p.paths='minidrama')
 AND NOT EXISTS(SELECT 1 FROM la_system_menu WHERE component='minidrama/plot_skill' OR source_menu_key='core_platform_minidrama_plot_skill')
ORDER BY (p.source_menu_key='core_platform_minidrama') DESC,p.id LIMIT 1;

INSERT INTO la_system_menu (pid,type,name,perms,is_show,source_menu_key,create_time,update_time)
SELECT page.id,'A',a.label,CONCAT('minidrama.plotSkill/',a.action),0,CONCAT('core_platform_minidrama_plot_skill_',a.action),UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM la_system_menu page CROSS JOIN (
 SELECT 'detail' action,'查看剧情指令' label UNION ALL SELECT 'save','保存剧情预设'
 UNION ALL SELECT 'status','上下架剧情' UNION ALL SELECT 'delete','删除剧情预设'
 UNION ALL SELECT 'records','查看用户分析记录' UNION ALL SELECT 'analyze','平台分析爆款'
 UNION ALL SELECT 'recipients','选择开放用户'
) a WHERE page.component='minidrama/plot_skill'
 AND NOT EXISTS(SELECT 1 FROM la_system_menu m WHERE m.perms=CONCAT('minidrama.plotSkill/',a.action));
