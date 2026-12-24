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
    PRIMARY KEY (id),
    UNIQUE KEY uq_v2_audit_event_id (event_id),
    UNIQUE KEY uq_v2_audit_event_hash (event_hash),
    KEY ix_v2_audit_time_id (occurred_at, id),
    KEY ix_v2_audit_actor_time (actor_id, occurred_at, id),
    KEY ix_v2_audit_action_time (action, occurred_at, id),
    KEY ix_v2_audit_source_time (source, occurred_at, id),
    KEY ix_v2_audit_object_time (object_type, object_id, occurred_at, id),
    KEY ix_v2_audit_author_time (author_id, occurred_at, id),
    KEY ix_v2_audit_book_time (book_id, occurred_at, id)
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

INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('dashboard.read', '查看管理总览', 'dashboard', 'read'),
('audit.read', '查询最近三个月审计记录', 'audit', 'read'),
('audit.archive.read', '查看历史审计归档', 'audit.archive', 'read'),
('authors.read', '查看作者资料', 'authors', 'read'),
('books.read', '查看作品信息', 'books', 'read'),
('roles.read', '查看角色权限', 'roles', 'read'),
('roles.manage', '维护角色权限', 'roles', 'manage');

INSERT IGNORE INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
VALUES ('super_admin', '超级管理员', '独立后台初始化的最高权限角色', 'all', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT r.id, p.code, UTC_TIMESTAMP(6)
FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code = 'super_admin';
