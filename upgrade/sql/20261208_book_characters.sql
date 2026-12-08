-- 角色卡按作品保存为有序列表，独立于作品内容和审核状态。
CREATE TABLE IF NOT EXISTS `ay_book_characters` (
    `book_id` INT UNSIGNED NOT NULL,
    `cards` TEXT NOT NULL,
    `revision` INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`book_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='作品角色卡';
