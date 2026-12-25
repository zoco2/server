-- 爆款剧情多目标模型指令版本表（智能模式创作指令、应用上下文、运营建议指令）与智能模式试写支持。
CREATE TABLE IF NOT EXISTS `la_minidrama_plot_model_prompt` (
  `prompt_key` varchar(32) NOT NULL COMMENT '指令目标标识：smart_plot / application_context / operation_advice',
  `version` int unsigned NOT NULL COMMENT '从 1 起递增，同一目标同一旧版本只能生成一个新版本',
  `prompt` mediumtext NOT NULL COMMENT '管理员编辑保存的模型输入指令正文',
  `admin_id` int unsigned NOT NULL,
  `editor` varchar(255) NOT NULL COMMENT '保存时的管理员名称',
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`prompt_key`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台爆款剧情多目标模型输入指令历史';
