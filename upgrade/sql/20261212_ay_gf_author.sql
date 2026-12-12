-- Run with book and royalty writes paused, before deploying the PHP changes.
-- Existing attribution is preserved using the same book owner as the old queries.
-- NULL means the historical owner could not be established; never guess from a book title.
ALTER TABLE `ay_gf`
    ADD COLUMN `author_uid` INT UNSIGNED DEFAULT NULL COMMENT '收款作者会员编号快照',
    ADD KEY `idx_ay_gf_author_uid` (`author_uid`);

UPDATE `ay_gf` g
INNER JOIN `ay_content` c ON c.`id` = g.`id`
SET g.`author_uid` = c.`uid`
WHERE g.`author_uid` IS NULL AND c.`uid` > 0;

SELECT COUNT(*) AS royalty_rows_needing_owner_review
FROM `ay_gf` WHERE `author_uid` IS NULL;
