-- Drop only App review support objects; keep all shared review content.
-- Legacy MyISAM rows can contain zero dates. Do not change the stored values.
SET @sh_review_saved_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(
    CONCAT(',', @sh_review_saved_sql_mode, ','), ',NO_ZERO_DATE,', ','), ',NO_ZERO_IN_DATE,', ','));

DROP TABLE IF EXISTS ay_app_book_review_captcha;
ALTER TABLE ay_member_comment DROP INDEX idx_review_uid_created;
ALTER TABLE ay_member_comment_re DROP INDEX idx_review_reply_visible, DROP INDEX idx_review_reply_uid_updated;

SET SESSION sql_mode = @sh_review_saved_sql_mode;
