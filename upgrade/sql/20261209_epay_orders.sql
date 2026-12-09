-- 仅新增支付表。站点原有订单、会员和推广流水表需具备 InnoDB 事务支持。
CREATE TABLE IF NOT EXISTS `ay_epay_order` (
    `ding` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `trade_no` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `confirmed_at` DATETIME DEFAULT NULL,
    `card_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `card_days` INT UNSIGNED NOT NULL DEFAULT 0,
    `promotion_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `referrer_uid` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `reward` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`ding`),
    UNIQUE KEY `uq_epay_trade_no` (`trade_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
