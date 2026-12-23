-- Drop only App review support objects; keep all shared review content.
DROP TABLE IF EXISTS ay_app_book_review_captcha;
ALTER TABLE ay_member_comment DROP INDEX idx_review_uid_created;
ALTER TABLE ay_member_comment_re DROP INDEX idx_review_reply_visible, DROP INDEX idx_review_reply_uid_updated;
