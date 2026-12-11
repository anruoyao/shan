SET @author_publication_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_article' AND COLUMN_NAME = 'first_published_at'),
    'SELECT 1',
    'ALTER TABLE ay_article ADD COLUMN first_published_at DATETIME NULL DEFAULT NULL'
);
PREPARE author_publication_stmt FROM @author_publication_ddl;
EXECUTE author_publication_stmt;
DEALLOCATE PREPARE author_publication_stmt;
