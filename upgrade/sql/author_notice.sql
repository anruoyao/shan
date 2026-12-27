-- On the business database, before enabling the updated writers. No historical replay.
CREATE TABLE IF NOT EXISTS ay_author_notice (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_uid BIGINT UNSIGNED NOT NULL COMMENT 'ay_member.ucode, fixed at delivery',
    kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    book_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    book_title VARCHAR(255) NOT NULL DEFAULT '',
    sender_name VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    event_key VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL COMMENT 'Asia/Shanghai',
    read_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_author_notice_event (event_key),
    KEY ix_author_notice_page (author_uid, id),
    KEY ix_author_notice_unread (author_uid, read_at, kind, id),
    KEY ix_author_notice_kind (author_uid, kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
