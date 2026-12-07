CREATE TABLE IF NOT EXISTS `la_infinite_canvas_board` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `board_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `name` text NOT NULL,
  `document` longtext NOT NULL,
  `revision` int unsigned NOT NULL,
  `writer` varchar(128) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `owner_board` (`tenant_id`, `user_id`, `board_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_infinite_canvas_media_chunk` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `board_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `asset_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `part` smallint unsigned NOT NULL,
  `parts` smallint unsigned NOT NULL,
  `mime` varchar(128) NOT NULL,
  `content` mediumblob NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `owner_media_part` (`tenant_id`, `user_id`, `board_id`, `asset_id`, `part`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
