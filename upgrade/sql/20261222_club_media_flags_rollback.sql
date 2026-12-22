-- Destructive rollback: removes attached image references and all pin/featured states.
SET @club_schema = DATABASE();

DROP TABLE IF EXISTS ay_club_topic_image;

SELECT COUNT(*) INTO @has_flag_after
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_moderation_log' AND COLUMN_NAME = 'flag_after';
SET @club_sql = IF(@has_flag_after = 1,
    'ALTER TABLE ay_club_moderation_log DROP COLUMN flag_after',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_flag_before
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_moderation_log' AND COLUMN_NAME = 'flag_before';
SET @club_sql = IF(@has_flag_before = 1,
    'ALTER TABLE ay_club_moderation_log DROP COLUMN flag_before',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_pin_index
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND INDEX_NAME = 'idx_club_topic_pinned';
SET @club_sql = IF(@has_pin_index > 0,
    'ALTER TABLE ay_club_topic DROP INDEX idx_club_topic_pinned',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_is_featured
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND COLUMN_NAME = 'is_featured';
SET @club_sql = IF(@has_is_featured = 1,
    'ALTER TABLE ay_club_topic DROP COLUMN is_featured',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_is_pinned
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND COLUMN_NAME = 'is_pinned';
SET @club_sql = IF(@has_is_pinned = 1,
    'ALTER TABLE ay_club_topic DROP COLUMN is_pinned',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;
