CREATE TABLE IF NOT EXISTS ay_author_draft (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    uid INT UNSIGNED NOT NULL DEFAULT 0,
    book_id INT UNSIGNED NOT NULL DEFAULT 0,
    xid INT UNSIGNED NOT NULL DEFAULT 0,
    title VARCHAR(255) NOT NULL DEFAULT '',
    content LONGTEXT NOT NULL,
    author_say VARCHAR(500) NOT NULL DEFAULT '',
    revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY author_draft_owner (uid, book_id, xid),
    KEY author_draft_updated (uid, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
