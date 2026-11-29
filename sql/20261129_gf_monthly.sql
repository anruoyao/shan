-- 月度稿费统计增量表。不会修改现有 ay_gf 付款台账或渠道字段。
CREATE TABLE IF NOT EXISTS `ay_gf_subscription_event` (
    `idx` bigint unsigned NOT NULL AUTO_INCREMENT,
    `buy_idx` bigint unsigned NOT NULL,
    `book_id` int unsigned NOT NULL,
    `author_uid` int unsigned NOT NULL,
    `coin_amount` bigint unsigned NOT NULL,
    `coin_rate` decimal(14,6) NOT NULL,
    `gross_rmb` decimal(18,8) NOT NULL,
    `create_time` datetime NOT NULL,
    PRIMARY KEY (`idx`),
    UNIQUE KEY `uk_buy_idx` (`buy_idx`),
    KEY `idx_period_book_author` (`create_time`,`book_id`,`author_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='本站订阅收入统计流水';

CREATE TABLE IF NOT EXISTS `ay_gf_monthly_stat` (
    `idx` bigint unsigned NOT NULL AUTO_INCREMENT,
    `period` char(7) NOT NULL,
    `book_id` int unsigned NOT NULL,
    `author_uid` int unsigned NOT NULL,
    `gross_rmb` decimal(18,8) NOT NULL DEFAULT 0,
    `dy_calculated_fen` bigint unsigned NOT NULL DEFAULT 0,
    `dy_fen` bigint unsigned NOT NULL DEFAULT 0,
    `dy_manual` tinyint(1) NOT NULL DEFAULT 0,
    `qd_fen` bigint unsigned DEFAULT NULL,
    `qd_manual` tinyint(1) NOT NULL DEFAULT 0,
    `channel_enabled` tinyint(1) NOT NULL DEFAULT 0,
    `formula_version` varchar(30) NOT NULL DEFAULT 'site-sub-80-v1',
    `updated_by` varchar(100) NOT NULL DEFAULT '',
    `created_at` datetime NOT NULL,
    `update_time` datetime NOT NULL,
    PRIMARY KEY (`idx`),
    UNIQUE KEY `uk_period_book_author` (`period`,`book_id`,`author_uid`),
    KEY `idx_book_period` (`book_id`,`period`),
    KEY `idx_author_period` (`author_uid`,`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='月度稿费统计与人工渠道账单';
