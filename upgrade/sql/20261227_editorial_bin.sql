-- Optional; on the LEGACY content database, before ADMIN_V2_REVIEW_BIN_ENABLED.
-- Only markers: no copies of manuscripts, public URLs, identities or commercial data.
CREATE TABLE IF NOT EXISTS ay_editorial_bin (
    book_id INT UNSIGNED NOT NULL,
    chapter_id INT UNSIGNED NOT NULL DEFAULT 0,
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    removed_at DATETIME NOT NULL,
    PRIMARY KEY (book_id,chapter_id),
    UNIQUE KEY ix_editorial_operation (operation_id),
    KEY ix_editorial_removed (removed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
