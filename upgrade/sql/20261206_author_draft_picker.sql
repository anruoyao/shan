-- 先执行 20261205_author_draft.sql。
CREATE TABLE IF NOT EXISTS ay_author_chapter_draft (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uid INT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,
    create_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    content LONGTEXT NOT NULL,
    author_say VARCHAR(500) NOT NULL DEFAULT '',
    body_format TINYINT UNSIGNED NOT NULL DEFAULT 0,
    picker_muted TINYINT UNSIGNED NOT NULL DEFAULT 0,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY chapter_draft_create (uid, book_id, create_key),
    KEY chapter_draft_picker (uid, book_id, picker_muted, updated_at),
    KEY chapter_draft_updated (uid, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=4294967296;

SET @draft_picker_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_author_draft' AND COLUMN_NAME = 'picker_muted'),
    'SELECT 1',
    'ALTER TABLE ay_author_draft ADD COLUMN picker_muted TINYINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE draft_picker_stmt FROM @draft_picker_ddl;
EXECUTE draft_picker_stmt;
DEALLOCATE PREPARE draft_picker_stmt;
