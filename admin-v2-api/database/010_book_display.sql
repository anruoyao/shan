-- Apply only to the explicitly configured Admin V2 database, not to the old site.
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

INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action)
VALUES ('books.display.manage', '管理作品置顶、推荐及头条', 'books', 'display.manage');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT id, 'books.display.manage', UTC_TIMESTAMP(6) FROM ay_v2_roles WHERE code = 'super_admin';
