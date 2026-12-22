-- Run after 20261206_author_draft_picker.sql. Existing rows are browser CKEditor
-- HTML (0); native App writes are marked plain text (1) to preserve literal tags.
SET @author_draft_body_format_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_author_chapter_draft' AND COLUMN_NAME = 'body_format'),
    'SELECT 1',
    'ALTER TABLE ay_author_chapter_draft ADD COLUMN body_format TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER author_say'
);
PREPARE author_draft_body_format_stmt FROM @author_draft_body_format_ddl;
EXECUTE author_draft_body_format_stmt;
DEALLOCATE PREPARE author_draft_body_format_stmt;
