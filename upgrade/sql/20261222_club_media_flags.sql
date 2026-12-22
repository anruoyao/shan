-- 书友圈帖子图片、置顶与精华。先备份数据库，并在站点数据库中执行。
SET NAMES utf8mb4;
SET @club_schema = DATABASE();

-- Safe to re-run after a partial deployment.
SELECT COUNT(*) INTO @has_is_pinned
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND COLUMN_NAME = 'is_pinned';
SET @club_sql = IF(@has_is_pinned = 0,
    'ALTER TABLE ay_club_topic ADD COLUMN is_pinned TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER status',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_is_featured
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND COLUMN_NAME = 'is_featured';
SET @club_sql = IF(@has_is_featured = 0,
    'ALTER TABLE ay_club_topic ADD COLUMN is_featured TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER is_pinned',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_pin_index
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_topic' AND INDEX_NAME = 'idx_club_topic_pinned';
SET @club_sql = IF(@has_pin_index = 0,
    'ALTER TABLE ay_club_topic ADD KEY idx_club_topic_pinned (status,is_pinned,created_at,id)',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

CREATE TABLE IF NOT EXISTS ay_club_topic_image (
    topic_id BIGINT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    image_path VARCHAR(255) NOT NULL,
    PRIMARY KEY (topic_id, position),
    UNIQUE KEY uq_club_topic_image_path (topic_id, image_path),
    CONSTRAINT chk_club_topic_image_position CHECK (position BETWEEN 1 AND 9)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

SELECT COUNT(*) INTO @has_flag_before
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_moderation_log' AND COLUMN_NAME = 'flag_before';
SET @club_sql = IF(@has_flag_before = 0,
    'ALTER TABLE ay_club_moderation_log ADD COLUMN flag_before TINYINT UNSIGNED DEFAULT NULL AFTER report_status_after',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;

SELECT COUNT(*) INTO @has_flag_after
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema AND TABLE_NAME = 'ay_club_moderation_log' AND COLUMN_NAME = 'flag_after';
SET @club_sql = IF(@has_flag_after = 0,
    'ALTER TABLE ay_club_moderation_log ADD COLUMN flag_after TINYINT UNSIGNED DEFAULT NULL AFTER flag_before',
    'SELECT 1');
PREPARE club_stmt FROM @club_sql;
EXECUTE club_stmt;
DEALLOCATE PREPARE club_stmt;
