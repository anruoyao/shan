-- 红包账本：可重复执行，不修改会员、作品、票券等现有业务表。
CREATE TABLE IF NOT EXISTS `ay_red_packet` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `book_id` INT UNSIGNED NOT NULL,
    `ucode` INT UNSIGNED NOT NULL,
    `type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `message` VARCHAR(60) NOT NULL,
    `request_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `payload_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `total_count` INT UNSIGNED NOT NULL,
    `total_amount` INT UNSIGNED NOT NULL,
    `fee` INT UNSIGNED NOT NULL,
    `remaining_count` INT UNSIGNED NOT NULL,
    `remaining_amount` INT UNSIGNED NOT NULL,
    `refunded_amount` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '实际退回的未领本金，不含手续费',
    `vote_after_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '发票包时已有的最大票券流水编号',
    `created_at` DATETIME(6) NOT NULL,
    `expires_at` DATETIME(6) NOT NULL,
    `refunded_at` DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_red_packet_request` (`ucode`, `request_id`),
    KEY `idx_red_packet_expiry` (`refunded_at`, `expires_at`, `id`),
    KEY `idx_red_packet_book` (`book_id`, `id`),
    KEY `idx_red_packet_type` (`type`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='阅读红包本金及发包流水';

CREATE TABLE IF NOT EXISTS `ay_red_packet_claim` (
    `packet_id` BIGINT UNSIGNED NOT NULL,
    `ucode` INT UNSIGNED NOT NULL,
    `amount` INT UNSIGNED NOT NULL,
    `source_event_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`packet_id`, `ucode`),
    UNIQUE KEY `uq_red_packet_claim_event` (`source_event_id`),
    KEY `idx_red_packet_claim_ucode` (`ucode`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='阅读红包领取幂等流水';
