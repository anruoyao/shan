SELECT COUNT(*) INTO @writing_date FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_article' AND COLUMN_NAME='writing_submitted_at';
SELECT COUNT(*) INTO @writing_words FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_article' AND COLUMN_NAME='writing_words';
SET @writing_ddl = CASE
    WHEN @writing_date=0 AND @writing_words=0 THEN 'ALTER TABLE ay_article ADD COLUMN writing_submitted_at DATETIME NULL, ADD COLUMN writing_words INT UNSIGNED NULL'
    WHEN @writing_date=0 THEN 'ALTER TABLE ay_article ADD COLUMN writing_submitted_at DATETIME NULL'
    WHEN @writing_words=0 THEN 'ALTER TABLE ay_article ADD COLUMN writing_words INT UNSIGNED NULL'
    ELSE 'SELECT 1' END;
PREPARE writing_stmt FROM @writing_ddl;
EXECUTE writing_stmt;
DEALLOCATE PREPARE writing_stmt;
