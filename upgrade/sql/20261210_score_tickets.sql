-- Idempotent InnoDB state and ledgers for reader score/ticket rewards.
CREATE TABLE IF NOT EXISTS `ay_score_ticket_member` (
  `ucode` INT UNSIGNED NOT NULL,
  `tickets_recommend` INT UNSIGNED NOT NULL DEFAULT 0,
  `tickets_urge` INT UNSIGNED NOT NULL DEFAULT 0,
  `tickets_monthly` INT UNSIGNED NOT NULL DEFAULT 0,
  `checked_in_date` DATE DEFAULT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`ucode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='读者积分与票券序列化状态';

CREATE TABLE IF NOT EXISTS `ay_score_ticket_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ucode` INT UNSIGNED NOT NULL,
  `request_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `action` VARCHAR(16) CHARACTER SET ascii NOT NULL,
  `payload_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `ticket_type` VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '',
  `book_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `score_delta` INT NOT NULL DEFAULT 0,
  `ticket_delta` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_member_request` (`ucode`,`request_id`),
  KEY `idx_book_action` (`book_id`,`action`,`ticket_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分票券操作幂等流水';

CREATE TABLE IF NOT EXISTS `ay_login_score_claim` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ucode` INT UNSIGNED NOT NULL,
  `claim_date` DATE NOT NULL,
  `score` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_member_claim_date` (`ucode`,`claim_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每日登录积分领取记录';

-- Ensure legacy member score changes serialize with ticket balances.
CREATE TABLE IF NOT EXISTS `ay_score_ticket_lock` (
  `ucode` INT UNSIGNED NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`ucode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='读者积分票券操作锁';
