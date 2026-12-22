-- Run after 20261206_author_draft_picker.sql. The revision is used by App
-- clients for optimistic concurrency when the same account edits on two devices.
SET @author_draft_revision_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_author_chapter_draft' AND COLUMN_NAME = 'revision'),
    'SELECT 1',
    'ALTER TABLE ay_author_chapter_draft ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER picker_muted'
);
PREPARE author_draft_revision_stmt FROM @author_draft_revision_ddl;
EXECUTE author_draft_revision_stmt;
DEALLOCATE PREPARE author_draft_revision_stmt;

-- Web drafts use the same optimistic revision so an already-open browser tab
-- cannot overwrite a version updated by another client after deployment.
SET @author_legacy_draft_revision_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_author_draft' AND COLUMN_NAME = 'revision'),
    'SELECT 1',
    'ALTER TABLE ay_author_draft ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER author_say'
);
PREPARE author_legacy_draft_revision_stmt FROM @author_legacy_draft_revision_ddl;
EXECUTE author_legacy_draft_revision_stmt;
DEALLOCATE PREPARE author_legacy_draft_revision_stmt;
