CREATE TABLE IF NOT EXISTS ay_member_xidcmt_report (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    comment_id BIGINT UNSIGNED NOT NULL,
    reporter_ucode BIGINT UNSIGNED NOT NULL,
    author_ucode BIGINT UNSIGNED NOT NULL DEFAULT 0,
    book_id BIGINT UNSIGNED NOT NULL,
    chapter_id BIGINT UNSIGNED NOT NULL,
    paragraph INT UNSIGNED NOT NULL,
    paragraph_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reason VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    author_name VARCHAR(60) NOT NULL DEFAULT '',
    comment_text VARCHAR(1000) NOT NULL DEFAULT '',
    comment_created_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY paragraph_report_reporter_comment (reporter_ucode, comment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
