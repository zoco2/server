-- 在 20261223_minidrama_plot_trial.sql 之后执行。NULL 兼容未选择素材的旧试写。
SET @plot_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name='la_minidrama_plot_trial' AND column_name='materials'), 'SELECT 1',
 'ALTER TABLE la_minidrama_plot_trial ADD COLUMN materials JSON NULL COMMENT ''试写时的商品、角色、门店文字快照''');
PREPARE plot_stmt FROM @plot_ddl;
EXECUTE plot_stmt;
DEALLOCATE PREPARE plot_stmt;
