-- Destructive rollback: back up ay_content first.  This removes manual App
-- channel assignments; restoring the migration later will require a fresh
-- category backfill and editor review.

SET NAMES utf8mb4;
SET @app_channel_column_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ay_content'
      AND COLUMN_NAME = 'app_channel'
);
SET @app_channel_index_exists := (
    SELECT EXISTS(
      SELECT 1
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ay_content'
      AND INDEX_NAME = 'idx_ay_content_app_channel'
    )
);
SET @app_channel_rollback_sql := IF(
    @app_channel_column_exists = 1,
    IF(@app_channel_index_exists = 1,
       'ALTER TABLE `ay_content` DROP INDEX `idx_ay_content_app_channel`, DROP COLUMN `app_channel`',
       'ALTER TABLE `ay_content` DROP COLUMN `app_channel`'),
    'SELECT 1'
);
PREPARE app_channel_rollback_stmt FROM @app_channel_rollback_sql;
EXECUTE app_channel_rollback_stmt;
DEALLOCATE PREPARE app_channel_rollback_stmt;

SELECT COUNT(*) AS `app_channel_column_remaining`
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'ay_content'
  AND COLUMN_NAME = 'app_channel';
