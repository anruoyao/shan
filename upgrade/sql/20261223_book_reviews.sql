-- Native book reviews share the existing tables with the web. These indexes
-- cover public reply pages and the member's cross-surface submission cooldown.
-- Additive only; safe to rerun after a partial apply. Review table locking on
-- legacy MyISAM installations and plan a maintenance window if necessary.
CREATE TABLE IF NOT EXISTS ay_app_book_review_captcha (
    uid INT UNSIGNED NOT NULL,
    captcha_id BINARY(16) DEFAULT NULL,
    code_hash BINARY(32) DEFAULT NULL,
    token_hash BINARY(32) NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    is_reply TINYINT UNSIGNED NOT NULL,
    issued_at INT UNSIGNED NOT NULL,
    expires_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (uid)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

SET @sh_schema = DATABASE();

-- MyISAM may revalidate stored DATETIMEs even for an index-only ALTER.
-- Keep legacy zero dates intact; relax only these two checks on this connection.
SET @sh_review_saved_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(
    CONCAT(',', @sh_review_saved_sql_mode, ','), ',NO_ZERO_DATE,', ','), ',NO_ZERO_IN_DATE,', ','));

SELECT COUNT(*) INTO @sh_exists FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA=@sh_schema AND TABLE_NAME='ay_member_comment' AND INDEX_NAME='idx_review_uid_created';
SET @sh_sql=IF(@sh_exists=0,
    'ALTER TABLE ay_member_comment ADD INDEX idx_review_uid_created (uid,create_time)', 'SELECT 1');
PREPARE sh_stmt FROM @sh_sql;
EXECUTE sh_stmt;
DEALLOCATE PREPARE sh_stmt;

SELECT COUNT(*) INTO @sh_exists FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA=@sh_schema AND TABLE_NAME='ay_member_comment_re' AND INDEX_NAME='idx_review_reply_visible';
SET @sh_sql=IF(@sh_exists=0,
    'ALTER TABLE ay_member_comment_re ADD INDEX idx_review_reply_visible (id,status,reid)', 'SELECT 1');
PREPARE sh_stmt FROM @sh_sql;
EXECUTE sh_stmt;
DEALLOCATE PREPARE sh_stmt;

SELECT COUNT(*) INTO @sh_exists FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA=@sh_schema AND TABLE_NAME='ay_member_comment_re' AND INDEX_NAME='idx_review_reply_uid_updated';
SET @sh_sql=IF(@sh_exists=0,
    'ALTER TABLE ay_member_comment_re ADD INDEX idx_review_reply_uid_updated (uid,update_time)', 'SELECT 1');
PREPARE sh_stmt FROM @sh_sql;
EXECUTE sh_stmt;
DEALLOCATE PREPARE sh_stmt;

SET SESSION sql_mode = @sh_review_saved_sql_mode;
