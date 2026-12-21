-- App work-channel migration.  Run once before deploying the App catalogue
-- code.  The metadata guards make this safe to run repeatedly on MySQL 5.5+
-- (which does not support ALTER TABLE ... ADD COLUMN IF NOT EXISTS).
SET NAMES utf8mb4;

SET @app_channel_column_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ay_content'
      AND COLUMN_NAME = 'app_channel'
);
SET @app_channel_column_sql := IF(
    @app_channel_column_exists = 0,
    'ALTER TABLE `ay_content` ADD COLUMN `app_channel` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''App频道：0未分配，1男频，2女频'' AFTER `scode`',
    'SELECT 1'
);
PREPARE app_channel_column_stmt FROM @app_channel_column_sql;
EXECUTE app_channel_column_stmt;
DEALLOCATE PREPARE app_channel_column_stmt;

SET @app_channel_index_exists := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ay_content'
      AND INDEX_NAME = 'idx_ay_content_app_channel'
);
SET @app_channel_index_sql := IF(
    @app_channel_index_exists = 0,
    'ALTER TABLE `ay_content` ADD KEY `idx_ay_content_app_channel` (`app_channel`,`status`,`scode`,`id`)',
    'SELECT 1'
);
PREPARE app_channel_index_stmt FROM @app_channel_index_sql;
EXECUTE app_channel_index_stmt;
DEALLOCATE PREPARE app_channel_index_stmt;

-- Preserve an existing explicit assignment.  Legacy rows are mapped from the
-- same category configuration used by WAP (wap_cat_<scode>_channel); when no
-- explicit config exists, the historical female-category name markers are
-- recognized.  Unknown categories intentionally remain 0 and are excluded by
-- both App channels until an editor assigns them in the admin form.
UPDATE `ay_content` AS c
LEFT JOIN `ay_config` AS cfg
    ON cfg.`name` = CONCAT('wap_cat_', c.`scode`, '_channel')
LEFT JOIN `ay_content_sort` AS s
    ON s.`scode` = c.`scode`
SET c.`app_channel` = CASE
    WHEN c.`app_channel` IN (1, 2) THEN c.`app_channel`
    WHEN cfg.`value` = 'boy' THEN 1
    WHEN cfg.`value` = 'girl' THEN 2
    WHEN s.`name` REGEXP '女频|女生|言情|耽美|纯爱' THEN 2
    WHEN s.`name` REGEXP '历史|军事|玄幻|奇幻|都市|游戏|科幻|悬疑|仙侠|武侠' THEN 1
    ELSE 0
END
WHERE c.`mcode` = 18 AND (c.`app_channel` NOT IN (1, 2) OR c.`app_channel` IS NULL);

-- Only novel rows participate in the App book channels.
UPDATE `ay_content` SET `app_channel` = 0
WHERE `mcode` <> 18 AND (`app_channel` <> 0 OR `app_channel` IS NULL);

SELECT `app_channel`, COUNT(*) AS `works`
FROM `ay_content`
WHERE `mcode` = 18
GROUP BY `app_channel`
ORDER BY `app_channel`;
