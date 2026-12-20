-- 书友圈保留数据回滚。先停写、关入口并停止新版治理，冻结后台菜单/角色编辑。
-- 在选定的数据库中执行，不用 mysql --force，不修改旧菜单/权限，也不删业务表。
SET NAMES utf8mb4;
SET @club_menu_url = '/admin/ClubModeration/index';
SET @club_menu_owner = 'upgrade_club_20261220';

SELECT COUNT(*), MAX(CASE WHEN CAST(url AS BINARY) = CAST(@club_menu_url AS BINARY)
                      AND CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY) THEN id END),
       MAX(CASE WHEN CAST(url AS BINARY) = CAST(@club_menu_url AS BINARY)
                 AND CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY) THEN mcode END)
INTO @club_menu_count, @club_owned_menu_id, @club_owned_menu_code
FROM ay_menu
WHERE LOWER(TRIM(TRAILING '/' FROM TRIM(url))) IN ('/clubmoderation/index', '/admin/clubmoderation/index')
   OR CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY);

SET @club_rollback = CONCAT_WS('; ',
    IF(@club_menu_count > 1 OR (@club_menu_count = 1 AND @club_owned_menu_id IS NULL),
       'Unverified club menu ownership; inspect ay_menu', NULL),
    IF(EXISTS (SELECT 1 FROM ay_menu WHERE pcode = @club_owned_menu_code)
       OR EXISTS (SELECT 1 FROM ay_menu_action WHERE mcode = @club_owned_menu_code),
       'Unexpected child menu or action references; inspect ay_menu and ay_menu_action', NULL),
    IF(EXISTS (
      SELECT 1 FROM ay_role_level
      WHERE LOWER(TRIM(TRAILING '/' FROM TRIM(level))) IN ('/clubmoderation/index', '/admin/clubmoderation/index')
        AND (@club_owned_menu_id IS NULL OR CAST(level AS BINARY) <> CAST(@club_menu_url AS BINARY))
    ), 'Orphan or noncanonical club permission; inspect ay_role_level', NULL)
);

SELECT IF(@club_rollback = '', 'OK', @club_rollback) AS club_rollback_preflight;
CREATE TEMPORARY TABLE IF NOT EXISTS tmp_20261220_club_rollback_guard (
    diagnostic VARCHAR(100) PRIMARY KEY
) ENGINE=InnoDB;
INSERT IGNORE INTO tmp_20261220_club_rollback_guard VALUES ('20261220 club rollback blocked: see club_rollback_preflight');
INSERT INTO tmp_20261220_club_rollback_guard
SELECT '20261220 club rollback blocked: see club_rollback_preflight' WHERE @club_rollback <> '';

DELETE FROM ay_role_level
WHERE @club_rollback = '' AND @club_owned_menu_id IS NOT NULL
  AND CAST(level AS BINARY) = CAST(@club_menu_url AS BINARY);

DELETE FROM ay_menu
WHERE @club_rollback = '' AND id = @club_owned_menu_id
  AND CAST(url AS BINARY) = CAST(@club_menu_url AS BINARY)
  AND CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY);

SELECT (SELECT COUNT(*) FROM ay_menu WHERE url = @club_menu_url) AS remaining_club_menus,
       (SELECT COUNT(*) FROM ay_role_level WHERE level = @club_menu_url) AS remaining_club_grants;

SELECT 'ay_club_topic' AS retained_table, COUNT(*) AS retained_rows FROM ay_club_topic
UNION ALL SELECT 'ay_club_reply', COUNT(*) FROM ay_club_reply
UNION ALL SELECT 'ay_club_topic_book', COUNT(*) FROM ay_club_topic_book
UNION ALL SELECT 'ay_club_report', COUNT(*) FROM ay_club_report
UNION ALL SELECT 'ay_club_moderation_log', COUNT(*) FROM ay_club_moderation_log
UNION ALL SELECT 'ay_club_rate_limit', COUNT(*) FROM ay_club_rate_limit
UNION ALL SELECT 'ay_club_repost', COUNT(*) FROM ay_club_repost
UNION ALL SELECT 'ay_club_repost_reply', COUNT(*) FROM ay_club_repost_reply
UNION ALL SELECT 'ay_club_like', COUNT(*) FROM ay_club_like
UNION ALL SELECT 'ay_club_like_request', COUNT(*) FROM ay_club_like_request
UNION ALL SELECT 'ay_club_notification', COUNT(*) FROM ay_club_notification;
