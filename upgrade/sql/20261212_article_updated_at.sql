-- 章节最后更新时间；仅新增可空字段，不修改既有章节内容或渠道字段。
SET @article_updated_at_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_article' AND COLUMN_NAME = 'updated_at'),
    'SELECT 1',
    'ALTER TABLE ay_article ADD COLUMN updated_at DATETIME NULL DEFAULT NULL COMMENT ''章节最后更新时间'''
);
PREPARE article_updated_at_stmt FROM @article_updated_at_ddl;
EXECUTE article_updated_at_stmt;
DEALLOCATE PREPARE article_updated_at_stmt;
