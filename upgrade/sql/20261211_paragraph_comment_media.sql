-- 段评图片与旧评论表通过主评 ID 关联，不要求旧表支持外键。
CREATE TABLE IF NOT EXISTS `ay_member_xidcmt_media` (
  `comment_id` int unsigned NOT NULL,
  `path` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `mime_type` varchar(32) CHARACTER SET ascii NOT NULL,
  `width` smallint unsigned NOT NULL,
  `height` smallint unsigned NOT NULL,
  `byte_size` int unsigned NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`comment_id`),
  UNIQUE KEY `uq_path` (`path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
