-- Shan Admin V2. Run only against the explicitly configured database.
-- Uses conservative utf8mb4 collation for MySQL/MariaDB compatibility.
CREATE TABLE IF NOT EXISTS ay_v2_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(64) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    legacy_member_ucode VARCHAR(20) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_username (username),
    KEY ix_v2_user_active (active, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    data_scope ENUM('all', 'self', 'assigned') NOT NULL DEFAULT 'self',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_role_code (code),
    KEY ix_v2_role_active (active, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_permissions (
    code VARCHAR(100) NOT NULL,
    label VARCHAR(160) NOT NULL,
    resource VARCHAR(64) NOT NULL,
    action VARCHAR(64) NOT NULL,
    PRIMARY KEY (code),
    KEY ix_v2_permission_resource (resource, action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_user_roles (
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id, role_id),
    KEY ix_v2_user_roles_role (role_id, user_id),
    CONSTRAINT fk_v2_user_roles_user FOREIGN KEY (user_id) REFERENCES ay_v2_users(id),
    CONSTRAINT fk_v2_user_roles_role FOREIGN KEY (role_id) REFERENCES ay_v2_roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_role_permissions (
    role_id BIGINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (role_id, permission_code),
    KEY ix_v2_role_permissions_permission (permission_code, role_id),
    CONSTRAINT fk_v2_role_permissions_role FOREIGN KEY (role_id) REFERENCES ay_v2_roles(id),
    CONSTRAINT fk_v2_role_permissions_permission FOREIGN KEY (permission_code) REFERENCES ay_v2_permissions(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_role_scopes (
    role_id BIGINT UNSIGNED NOT NULL,
    resource_type VARCHAR(32) NOT NULL,
    resource_value VARCHAR(100) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (role_id, resource_type, resource_value),
    KEY ix_v2_scope_resource (resource_type, resource_value, role_id),
    CONSTRAINT fk_v2_role_scopes_role FOREIGN KEY (role_id) REFERENCES ay_v2_roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    last_used_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_token_hash (token_hash),
    KEY ix_v2_token_user_expiry (user_id, expires_at, revoked_at),
    CONSTRAINT fk_v2_tokens_user FOREIGN KEY (user_id) REFERENCES ay_v2_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username_hash CHAR(64) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    succeeded TINYINT(1) NOT NULL,
    attempted_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY ix_v2_login_throttle (username_hash, ip_address, succeeded, attempted_at),
    KEY ix_v2_login_ip_throttle (ip_address, succeeded, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_audit_chain (
    id TINYINT UNSIGNED NOT NULL,
    last_event_id BIGINT UNSIGNED NULL,
    last_hash CHAR(64) NOT NULL DEFAULT '0000000000000000000000000000000000000000000000000000000000000000',
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ay_v2_audit_chain (id, last_event_id, last_hash, updated_at)
VALUES (1, NULL, '0000000000000000000000000000000000000000000000000000000000000000', UTC_TIMESTAMP(6));

CREATE TABLE IF NOT EXISTS ay_v2_audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id CHAR(32) NOT NULL,
    occurred_at DATETIME(6) NOT NULL,
    actor_type VARCHAR(24) NOT NULL,
    actor_id VARCHAR(64) NOT NULL DEFAULT '',
    actor_label VARCHAR(160) NOT NULL,
    actor_roles LONGTEXT NOT NULL,
    action VARCHAR(100) NOT NULL,
    object_type VARCHAR(64) NOT NULL DEFAULT '',
    object_id VARCHAR(100) NOT NULL DEFAULT '',
    object_label VARCHAR(255) NOT NULL DEFAULT '',
    author_id VARCHAR(100) NOT NULL DEFAULT '',
    author_label VARCHAR(160) NOT NULL DEFAULT '',
    book_id VARCHAR(100) NOT NULL DEFAULT '',
    book_label VARCHAR(255) NOT NULL DEFAULT '',
    source VARCHAR(32) NOT NULL,
    result VARCHAR(16) NOT NULL,
    description VARCHAR(1000) NOT NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    detail_json LONGTEXT NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    user_agent VARCHAR(500) NOT NULL DEFAULT '',
    request_id CHAR(32) NOT NULL,
    previous_hash CHAR(64) NOT NULL,
    event_hash CHAR(64) NOT NULL,
    channel_class TINYINT GENERATED ALWAYS AS (
        CASE
            WHEN action = 'channel.api.request' AND source = 'channel_api' AND object_type = 'channel_api' THEN 1
            WHEN action = 'channel.api.request' OR source = 'channel_api' OR object_type = 'channel_api' THEN 2
            ELSE 0
        END
    ) VIRTUAL,
    channel_response_kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin GENERATED ALWAYS AS (
        CASE
            WHEN action = 'channel.api.request' AND source = 'channel_api' AND object_type = 'channel_api' THEN
                CASE WHEN JSON_VALID(detail_json) THEN
                    CASE WHEN CAST(RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE 'null' END, '$.response_kind'))) AS BINARY) IN
                        (CAST('success' AS BINARY), CAST('empty' AS BINARY), CAST('error' AS BINARY), CAST('non_json' AS BINARY), CAST('unknown' AS BINARY))
                        THEN CONVERT(RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE 'null' END, '$.response_kind'))) USING ascii)
                        ELSE NULL END
                    ELSE NULL END
            ELSE NULL
        END
    ) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_audit_event_id (event_id),
    UNIQUE KEY uq_v2_audit_event_hash (event_hash),
    KEY ix_v2_audit_time_id (occurred_at, id),
    KEY ix_v2_audit_actor_time (actor_id, occurred_at, id),
    KEY ix_v2_audit_action_time (action, occurred_at, id),
    KEY ix_v2_audit_source_time (source, occurred_at, id),
    KEY ix_v2_audit_object_time (object_type, object_id, occurred_at, id),
    KEY ix_v2_audit_author_time (author_id, occurred_at, id),
    KEY ix_v2_audit_book_time (book_id, occurred_at, id),
    KEY ix_v2_audit_channel_class_time (channel_class, occurred_at, id, result),
    KEY ix_v2_audit_channel_kind_time (channel_class, channel_response_kind, object_id, actor_id, occurred_at, id, result)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_audit_archives (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    period_start DATETIME(6) NOT NULL,
    period_end DATETIME(6) NOT NULL,
    event_count BIGINT UNSIGNED NOT NULL,
    first_event_id BIGINT UNSIGNED NOT NULL,
    last_event_id BIGINT UNSIGNED NOT NULL,
    first_previous_hash CHAR(64) NOT NULL,
    last_event_hash CHAR(64) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_archive_period (period_start, period_end),
    KEY ix_v2_archive_end (period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_author_status_operations (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    author_ucode VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    legacy_member_id BIGINT UNSIGNED NOT NULL,
    expected_status TINYINT UNSIGNED NOT NULL,
    target_status TINYINT UNSIGNED NOT NULL,
    state ENUM('pending', 'applied', 'conflict', 'uncertain', 'reconciled') NOT NULL,
    observed_status TINYINT UNSIGNED NULL,
    intent_event_id BIGINT UNSIGNED NULL,
    outcome_event_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (operation_id),
    KEY ix_v2_author_status_actor (actor_id, created_at),
    KEY ix_v2_author_status_pending (state, updated_at),
    KEY ix_v2_author_status_author (author_ucode, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ay_v2_book_display_operations (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    book_id BIGINT UNSIGNED NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    display_flag ENUM('pinned', 'recommended', 'headline') NOT NULL,
    expected_value TINYINT UNSIGNED NOT NULL,
    target_value TINYINT UNSIGNED NOT NULL,
    state ENUM('pending', 'applied', 'conflict', 'uncertain', 'reconciled') NOT NULL,
    observed_value TINYINT UNSIGNED NULL,
    intent_event_id BIGINT UNSIGNED NULL,
    outcome_event_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (operation_id),
    KEY ix_v2_book_display_actor (actor_id, created_at),
    KEY ix_v2_book_display_pending (state, updated_at),
    KEY ix_v2_book_display_book (book_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('dashboard.read', '查看管理总览', 'dashboard', 'read'),
('audit.read', '查询最近三个月审计记录', 'audit', 'read'),
('audit.channel.read', '查询渠道接口审计摘要', 'audit.channel', 'read'),
('audit.archive.read', '查看历史审计归档', 'audit.archive', 'read'),
('authors.read', '查看作者资料', 'authors', 'read'),
('authors.status.manage', '启用和停用作者的会员账号', 'authors', 'status.manage'),
('books.read', '查看作品信息', 'books', 'read'),
('books.display.manage', '管理作品置顶、推荐及头条', 'books', 'display.manage'),
('chapters.read', '查看权限范围内的章节目录', 'chapters', 'read'),
('chapters.review.read', '预览权限范围内的章节审核结果', 'chapters', 'review.read'),
('accounts.read', '查看新后台账号', 'accounts', 'read'),
('accounts.manage', '创建和维护新后台账号', 'accounts', 'manage'),
('roles.read', '查看角色权限', 'roles', 'read'),
('roles.manage', '维护角色权限', 'roles', 'manage');

INSERT IGNORE INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
VALUES ('super_admin', '超级管理员', '独立后台初始化的最高权限角色', 'all', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT r.id, p.code, UTC_TIMESTAMP(6)
FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code = 'super_admin';
