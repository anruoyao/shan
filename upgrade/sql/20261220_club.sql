-- 书友圈增量迁移（MySQL 8.4）。在已选定的站点数据库中执行，不使用 mysql --force。
-- 维护窗口内暂停后台菜单/角色编辑；旧 ay_menu/ay_role_level 可能不是事务表。
SET NAMES utf8mb4;
SET @club_schema = DATABASE();
SET @club_menu_url = '/admin/ClubModeration/index';
SET @club_menu_owner = 'upgrade_club_20261220';

-- 核对旧 ID 的宽度；只以数值引用，不加跨业务表外键。
SELECT COUNT(*) INTO @club_source_ids
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @club_schema
  AND TABLE_NAME IN ('ay_member', 'ay_content', 'ay_user')
  AND COLUMN_NAME = 'id' AND COLUMN_KEY = 'PRI'
  AND DATA_TYPE = 'int' AND COLUMN_TYPE LIKE '% unsigned';

-- 只挂在实际可渲染的二级菜单位置，不把「内容管理」等其他组认作会员组。
SELECT COUNT(*), MIN(parent.mcode) INTO @club_parent_count, @club_parent_code
FROM ay_menu AS parent
WHERE parent.pcode = '0' AND parent.status = 1 AND parent.url <> '' AND parent.mcode <> 'M130'
  AND (parent.name = '会员管理' OR (
    parent.name = '会员中心' AND EXISTS (
      SELECT 1 FROM ay_menu AS child
      WHERE CAST(child.pcode AS BINARY) = CAST(parent.mcode AS BINARY) AND child.status = 1
        AND child.url IN ('/Member/index', '/admin/Member/index')
    )
  ));

SELECT COUNT(*), COALESCE(SUM(
    CAST(url AS BINARY) = CAST(@club_menu_url AS BINARY)
    AND CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY)
    AND CAST(pcode AS BINARY) = CAST(@club_parent_code AS BINARY)
    AND name = '书友圈管理' AND status = 1
), 0) INTO @club_menu_count, @club_owned_menu_count
FROM ay_menu
WHERE LOWER(TRIM(TRAILING '/' FROM TRIM(url))) IN ('/clubmoderation/index', '/admin/clubmoderation/index')
   OR CAST(create_user AS BINARY) = CAST(@club_menu_owner AS BINARY);

SELECT CONCAT('M', COALESCE(MAX(CAST(SUBSTRING(mcode, 2) AS DECIMAL(20, 0))), 0) + 1)
INTO @club_next_menu_code
FROM ay_menu WHERE REGEXP_LIKE(mcode, '^M[0-9]+$', 'i');

-- CREATE TABLE IF NOT EXISTS 不检查现有定义，先对照列、默认值、排序规则和索引。
-- 列：名称:类型:可空:默认值:EXTRA:排序规则；索引每列：名称:NON_UNIQUE:列名。
SET @club_previous_concat_limit = @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len = CAST(GREATEST(@club_previous_concat_limit, 8192) AS UNSIGNED);
WITH expected AS (
  SELECT 'ay_club_topic' AS table_name,
    CONCAT('id:bigint unsigned:NO:-:auto_increment:-,author_id:int unsigned:NO:-::-,'
           'type:varchar(16):NO:-::ascii_bin,title:varchar(80):NO:-::utf8mb4_0900_ai_ci,'
           'body:text:NO:-::utf8mb4_0900_ai_ci,status:varchar(16):NO:visible::ascii_bin,'
           'version:int unsigned:NO:1::-,request_key:char(32):NO:-::ascii_bin,'
           'created_at:datetime(6):NO:-::-,updated_at:datetime(6):NO:-::-') AS columns_spec,
    CONCAT('PRIMARY:0:id,idx_club_topic_public:1:status,idx_club_topic_public:1:created_at,idx_club_topic_public:1:id,'
           'idx_club_topic_status_id:1:status,idx_club_topic_status_id:1:id,'
           'idx_club_topic_type:1:status,idx_club_topic_type:1:type,idx_club_topic_type:1:created_at,idx_club_topic_type:1:id,'
           'uq_club_topic_request:0:author_id,uq_club_topic_request:0:request_key') AS indexes_spec
  UNION ALL SELECT 'ay_club_reply',
    CONCAT('id:bigint unsigned:NO:-:auto_increment:-,topic_id:bigint unsigned:NO:-::-,author_id:int unsigned:NO:-::-,'
           'body:text:NO:-::utf8mb4_0900_ai_ci,status:varchar(16):NO:visible::ascii_bin,'
           'version:int unsigned:NO:1::-,request_key:char(32):NO:-::ascii_bin,'
           'created_at:datetime(6):NO:-::-,updated_at:datetime(6):NO:-::-'),
    CONCAT('PRIMARY:0:id,idx_club_reply_status_id:1:status,idx_club_reply_status_id:1:id,'
           'idx_club_reply_topic:1:topic_id,idx_club_reply_topic:1:status,idx_club_reply_topic:1:id,'
           'uq_club_reply_request:0:author_id,uq_club_reply_request:0:request_key')
  UNION ALL SELECT 'ay_club_topic_book',
    'topic_id:bigint unsigned:NO:-::-,book_id:int unsigned:NO:-::-,position:tinyint unsigned:NO:-::-',
    'PRIMARY:0:topic_id,PRIMARY:0:book_id,uq_club_topic_book_position:0:topic_id,uq_club_topic_book_position:0:position'
  UNION ALL SELECT 'ay_club_report',
    CONCAT('id:bigint unsigned:NO:-:auto_increment:-,reporter_id:int unsigned:NO:-::-,target_type:varchar(16):NO:-::ascii_bin,'
           'target_id:bigint unsigned:NO:-::-,target_version:int unsigned:NO:-::-,reason:varchar(200):NO:-::utf8mb4_0900_ai_ci,'
           'note:varchar(200):YES:-::utf8mb4_0900_ai_ci,status:varchar(16):NO:open::ascii_bin,'
           'created_at:datetime(6):NO:-::-,resolved_at:datetime(6):YES:-::-'),
    CONCAT('PRIMARY:0:id,idx_club_report_queue:1:status,idx_club_report_queue:1:id,'
           'uq_club_report_target:0:reporter_id,uq_club_report_target:0:target_type,uq_club_report_target:0:target_id')
  UNION ALL SELECT 'ay_club_moderation_log',
    CONCAT('id:bigint unsigned:NO:-:auto_increment:-,admin_id:int unsigned:NO:-::-,target_type:varchar(16):NO:-::ascii_bin,'
           'target_id:bigint unsigned:NO:-::-,report_id:bigint unsigned:YES:-::-,action:varchar(16):NO:-::ascii_bin,'
           'content_status_before:varchar(16):YES:-::ascii_bin,content_status_after:varchar(16):YES:-::ascii_bin,'
           'report_status_before:varchar(16):YES:-::ascii_bin,report_status_after:varchar(16):YES:-::ascii_bin,'
           'reason:varchar(200):NO:-::utf8mb4_0900_ai_ci,created_at:datetime(6):NO:-::-'),
    'PRIMARY:0:id,idx_club_moderation_target:1:target_type,idx_club_moderation_target:1:target_id,idx_club_moderation_target:1:id'
  UNION ALL SELECT 'ay_club_rate_limit',
    'member_id:int unsigned:NO:-::-,action:varchar(16):NO:-::ascii_bin,next_allowed_at:datetime(6):NO:-::-',
    'PRIMARY:0:member_id,PRIMARY:0:action'
  UNION ALL SELECT 'ay_club_repost',
    CONCAT('id:bigint unsigned:NO:-:auto_increment:-,author_id:int unsigned:NO:-::-,source_topic_id:bigint unsigned:NO:-::-,',
           'body:text:NO:-::utf8mb4_0900_ai_ci,status:varchar(16):NO:visible::ascii_bin,',
           'version:int unsigned:NO:1::-,request_key:char(32):NO:-::ascii_bin,',
           'created_at:datetime(6):NO:-::-,updated_at:datetime(6):NO:-::-'),
    CONCAT('PRIMARY:0:id,idx_club_repost_source:1:source_topic_id,idx_club_repost_source:1:status,idx_club_repost_source:1:id,',
           'idx_club_repost_status_id:1:status,idx_club_repost_status_id:1:id,',
           'uq_club_repost_request:0:author_id,uq_club_repost_request:0:request_key')
  UNION ALL SELECT 'ay_club_repost_reply',
     CONCAT('id:bigint unsigned:NO:-:auto_increment:-,repost_id:bigint unsigned:NO:-::-,author_id:int unsigned:NO:-::-,',
            'body:text:NO:-::utf8mb4_0900_ai_ci,status:varchar(16):NO:visible::ascii_bin,',
            'version:int unsigned:NO:1::-,request_key:char(32):NO:-::ascii_bin,',
            'created_at:datetime(6):NO:-::-,updated_at:datetime(6):NO:-::-'),
     CONCAT('PRIMARY:0:id,idx_club_repost_reply_parent:1:repost_id,idx_club_repost_reply_parent:1:status,idx_club_repost_reply_parent:1:id,',
            'idx_club_repost_reply_status_id:1:status,idx_club_repost_reply_status_id:1:id,',
            'uq_club_repost_reply_request:0:author_id,uq_club_repost_reply_request:0:request_key')
  UNION ALL SELECT 'ay_club_like',
     CONCAT('id:bigint unsigned:NO:-:auto_increment:-,member_id:int unsigned:NO:-::-,target_type:varchar(16):NO:-::ascii_bin,',
            'target_id:bigint unsigned:NO:-::-,status:varchar(16):NO:active::ascii_bin,request_key:char(32):NO:-::ascii_bin,',
            'created_at:datetime(6):NO:-::-,updated_at:datetime(6):NO:-::-'),
     CONCAT('PRIMARY:0:id,idx_club_like_member_status:1:member_id,idx_club_like_member_status:1:status,',
            'idx_club_like_target_status:1:target_type,idx_club_like_target_status:1:target_id,idx_club_like_target_status:1:status,',
            'uq_club_like_target:0:member_id,uq_club_like_target:0:target_type,uq_club_like_target:0:target_id')
  UNION ALL SELECT 'ay_club_like_request',
     CONCAT('member_id:int unsigned:NO:-::-,request_key:char(32):NO:-::ascii_bin,target_type:varchar(16):NO:-::ascii_bin,',
            'target_id:bigint unsigned:NO:-::-,liked:tinyint unsigned:NO:0::-,created_at:datetime(6):NO:-::-'),
     'PRIMARY:0:member_id,PRIMARY:0:request_key,idx_club_like_request_target:1:target_type,idx_club_like_request_target:1:target_id,idx_club_like_request_target:1:created_at'
  UNION ALL SELECT 'ay_club_notification',
     CONCAT('id:bigint unsigned:NO:-:auto_increment:-,actor_id:int unsigned:NO:-::-,recipient_id:int unsigned:NO:-::-,',
            'type:varchar(16):NO:-::ascii_bin,target_type:varchar(16):NO:-::ascii_bin,target_id:bigint unsigned:NO:-::-,',
            'reference_type:varchar(16):NO:::ascii_bin,reference_id:bigint unsigned:NO:0::-,read_at:datetime(6):YES:-::-,',
            'created_at:datetime(6):NO:-::-'),
     CONCAT('PRIMARY:0:id,idx_club_notification_recipient:1:recipient_id,',
            'idx_club_notification_recipient:1:created_at,idx_club_notification_recipient:1:id,',
            'idx_club_notification_type:1:recipient_id,idx_club_notification_type:1:type,',
            'idx_club_notification_type:1:created_at,idx_club_notification_type:1:id,',
            'idx_club_notification_unread:1:recipient_id,idx_club_notification_unread:1:read_at,',
            'idx_club_notification_unread:1:created_at,idx_club_notification_unread:1:id,',
            'uq_club_notification_event:0:actor_id,uq_club_notification_event:0:recipient_id,',
            'uq_club_notification_event:0:type,uq_club_notification_event:0:target_type,',
            'uq_club_notification_event:0:target_id,uq_club_notification_event:0:reference_type,',
            'uq_club_notification_event:0:reference_id')
  ), actual_columns AS (
  SELECT c.TABLE_NAME, GROUP_CONCAT(CONCAT_WS(':', c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE,
      COALESCE(c.COLUMN_DEFAULT, '-'), c.EXTRA, COALESCE(c.COLLATION_NAME, '-'))
      ORDER BY c.ORDINAL_POSITION SEPARATOR ',') AS columns_spec
  FROM information_schema.COLUMNS AS c
  JOIN expected AS e ON CAST(LOWER(c.TABLE_NAME) AS BINARY) = CAST(e.table_name AS BINARY)
  WHERE c.TABLE_SCHEMA = @club_schema GROUP BY c.TABLE_NAME
), actual_indexes AS (
  SELECT i.TABLE_NAME, GROUP_CONCAT(
      CASE WHEN i.SUB_PART IS NULL AND i.COLLATION = 'A' AND i.INDEX_TYPE = 'BTREE' AND i.IS_VISIBLE = 'YES'
           THEN CONCAT_WS(':', i.INDEX_NAME, i.NON_UNIQUE, i.COLUMN_NAME) ELSE 'nonstandard index' END
      ORDER BY CAST(i.INDEX_NAME AS BINARY), i.SEQ_IN_INDEX SEPARATOR ',') AS indexes_spec
  FROM information_schema.STATISTICS AS i
  JOIN expected AS e ON CAST(LOWER(i.TABLE_NAME) AS BINARY) = CAST(e.table_name AS BINARY)
  WHERE i.TABLE_SCHEMA = @club_schema GROUP BY i.TABLE_NAME
)
SELECT COALESCE(GROUP_CONCAT(e.table_name ORDER BY e.table_name), '') INTO @club_schema_conflicts
FROM expected AS e
JOIN information_schema.TABLES AS t ON t.TABLE_SCHEMA = @club_schema
  AND CAST(LOWER(t.TABLE_NAME) AS BINARY) = CAST(e.table_name AS BINARY)
LEFT JOIN actual_columns AS c ON c.TABLE_NAME = t.TABLE_NAME
LEFT JOIN actual_indexes AS i ON i.TABLE_NAME = t.TABLE_NAME
WHERE CAST(t.TABLE_NAME AS BINARY) <> CAST(e.table_name AS BINARY)
   OR t.TABLE_TYPE <> 'BASE TABLE' OR t.ENGINE <> 'InnoDB' OR t.TABLE_COLLATION <> 'utf8mb4_0900_ai_ci'
   OR NOT (CAST(c.columns_spec AS BINARY) <=> CAST(e.columns_spec AS BINARY))
   OR NOT (CAST(i.indexes_spec AS BINARY) <=> CAST(e.indexes_spec AS BINARY))
   OR EXISTS (
     SELECT 1 FROM information_schema.TABLE_CONSTRAINTS AS tc
     WHERE tc.TABLE_SCHEMA = @club_schema AND CAST(tc.TABLE_NAME AS BINARY) = CAST(e.table_name AS BINARY)
       AND tc.CONSTRAINT_TYPE IN ('CHECK', 'FOREIGN KEY')
   );
 SET SESSION group_concat_max_len = CAST(@club_previous_concat_limit AS UNSIGNED);

 SET @club_preflight = CONCAT_WS('; ',
    IF(@club_source_ids <> 3, 'Expected ay_member.id, ay_content.id and ay_user.id to be INT UNSIGNED primary keys', NULL),
    IF(@club_parent_count <> 1, 'Expected one enabled top-level member group (会员管理 or 会员中心 with a Member entry)', NULL),
    IF(@club_schema_conflicts <> '', CONCAT('Incompatible club table definitions: ', @club_schema_conflicts), NULL),
    IF(@club_menu_count > 1 OR @club_menu_count <> @club_owned_menu_count,
       'Conflicting club menu URL, marker or parent; inspect ay_menu', NULL),
    IF(@club_menu_count = 0 AND (CHAR_LENGTH(@club_next_menu_code) > 20
       OR EXISTS (SELECT 1 FROM ay_menu WHERE mcode = @club_next_menu_code OR pcode = @club_next_menu_code)
       OR EXISTS (SELECT 1 FROM ay_menu_action WHERE mcode = @club_next_menu_code)),
       'Cannot allocate an unused club menu code; inspect ay_menu and ay_menu_action', NULL),
    IF(EXISTS (
      SELECT 1 FROM ay_role_level
      WHERE LOWER(TRIM(TRAILING '/' FROM TRIM(level))) IN ('/clubmoderation/index', '/admin/clubmoderation/index')
        AND (@club_owned_menu_count <> 1 OR CAST(level AS BINARY) <> CAST(@club_menu_url AS BINARY))
    ), 'Orphan or noncanonical club permission; inspect ay_role_level', NULL)
);

SELECT IF(@club_preflight = '', 'OK', @club_preflight) AS club_preflight;
-- 使批处理客户端以非零退出，不需要 CREATE ROUTINE；临时表随连接消失。
CREATE TEMPORARY TABLE IF NOT EXISTS tmp_20261220_club_migration_guard (
    diagnostic VARCHAR(100) PRIMARY KEY
) ENGINE=InnoDB;
INSERT IGNORE INTO tmp_20261220_club_migration_guard VALUES ('20261220 club migration blocked: see club_preflight');
INSERT INTO tmp_20261220_club_migration_guard
SELECT '20261220 club migration blocked: see club_preflight' WHERE @club_preflight <> '';

CREATE TABLE IF NOT EXISTS ay_club_topic (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_id INT UNSIGNED NOT NULL,
    type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(80) NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'visible',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_topic_request (author_id, request_key),
    KEY idx_club_topic_public (status, created_at, id),
    KEY idx_club_topic_type (status, type, created_at, id),
    KEY idx_club_topic_status_id (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_reply (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    topic_id BIGINT UNSIGNED NOT NULL,
    author_id INT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'visible',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_reply_request (author_id, request_key),
    KEY idx_club_reply_topic (topic_id, status, id),
    KEY idx_club_reply_status_id (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_topic_book (
    topic_id BIGINT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (topic_id, book_id),
    UNIQUE KEY uq_club_topic_book_position (topic_id, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_report (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_id INT UNSIGNED NOT NULL,
    target_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    target_version INT UNSIGNED NOT NULL,
    reason VARCHAR(200) NOT NULL,
    note VARCHAR(200) DEFAULT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
    created_at DATETIME(6) NOT NULL,
    resolved_at DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_report_target (reporter_id, target_type, target_id),
    KEY idx_club_report_queue (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_moderation_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id INT UNSIGNED NOT NULL,
    target_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    report_id BIGINT UNSIGNED DEFAULT NULL,
    action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content_status_before VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    content_status_after VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    report_status_before VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    report_status_after VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    reason VARCHAR(200) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_club_moderation_target (target_type, target_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_rate_limit (
    member_id INT UNSIGNED NOT NULL,
    action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    next_allowed_at DATETIME(6) NOT NULL,
    PRIMARY KEY (member_id, action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_repost (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_id INT UNSIGNED NOT NULL,
    source_topic_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'visible',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_repost_request (author_id, request_key),
    KEY idx_club_repost_source (source_topic_id, status, id),
    KEY idx_club_repost_status_id (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_repost_reply (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    repost_id BIGINT UNSIGNED NOT NULL,
    author_id INT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'visible',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_repost_reply_request (author_id, request_key),
    KEY idx_club_repost_reply_parent (repost_id, status, id),
    KEY idx_club_repost_reply_status_id (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_like (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id INT UNSIGNED NOT NULL,
    target_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_like_target (member_id, target_type, target_id),
    KEY idx_club_like_target_status (target_type, target_id, status),
    KEY idx_club_like_member_status (member_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_like_request (
    member_id INT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    liked TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (member_id, request_key),
    KEY idx_club_like_request_target (target_type, target_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ay_club_notification (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    reference_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    read_at DATETIME(6) DEFAULT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_club_notification_event (actor_id, recipient_id, type, target_type, target_id, reference_type, reference_id),
    KEY idx_club_notification_recipient (recipient_id, created_at, id),
    KEY idx_club_notification_unread (recipient_id, read_at, created_at, id),
    KEY idx_club_notification_type (recipient_id, type, created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 菜单 URL 即角色权限项；不新增角色权限、父级权限或 ay_menu_action。
INSERT INTO ay_menu (mcode, pcode, name, url, sorting, status, shortcut, ico, create_user, update_user, create_time, update_time)
SELECT @club_next_menu_code, @club_parent_code, '书友圈管理', @club_menu_url,
       999, 1, '0', 'fa-comments-o', @club_menu_owner, @club_menu_owner, NOW(), NOW()
WHERE @club_preflight = '' AND @club_menu_count = 0
  AND NOT EXISTS (SELECT 1 FROM ay_menu WHERE url = @club_menu_url OR mcode = @club_next_menu_code);

SELECT mcode, pcode, name, url FROM ay_menu WHERE url = @club_menu_url;
