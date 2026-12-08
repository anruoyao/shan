-- App、PC、WAP 共用的账号阅读进度。幂等增量迁移，使用 64 位 PHP。
CREATE TABLE IF NOT EXISTS `ay_reading_progress` (
  `ucode` INT UNSIGNED NOT NULL,
  `book_id` INT UNSIGNED NOT NULL COMMENT '0 表示账号的整份历史清理标记',
  `chapter_id` INT UNSIGNED DEFAULT NULL COMMENT '0 表示封面，NULL 表示清理标记',
  `text_offset` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '正文 UTF-16 偏移',
  `updated_at` BIGINT UNSIGNED NOT NULL COMMENT 'UTC Unix 毫秒',
  PRIMARY KEY (`ucode`, `book_id`),
  KEY `idx_recent` (`ucode`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='账号阅读进度';
