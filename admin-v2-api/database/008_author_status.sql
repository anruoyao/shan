-- Apply to the explicitly configured Admin V2 database as its schema owner.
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

INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action)
VALUES ('authors.status.manage', '启用和停用作者的会员账号', 'authors', 'status.manage');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT id, 'authors.status.manage', UTC_TIMESTAMP(6) FROM ay_v2_roles WHERE code = 'super_admin';
