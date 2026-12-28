-- 先执行 20261223_minidrama_plot_skill.sql。0 表示使用默认背景，用户剧情不关联平台背景。
SET @plot_card_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name='la_minidrama_plot_skill' AND column_name='card_background_file_id'), 'SELECT 1',
 'ALTER TABLE la_minidrama_plot_skill ADD COLUMN card_background_file_id int unsigned NOT NULL DEFAULT 0');
PREPARE plot_card_stmt FROM @plot_card_ddl;
EXECUTE plot_card_stmt;
DEALLOCATE PREPARE plot_card_stmt;
