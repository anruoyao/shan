-- Immutable coin tips and monthly author statements. Requires InnoDB ay_member.
CREATE TABLE IF NOT EXISTS `ay_reader_tip_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ucode` INT UNSIGNED NOT NULL,
  `request_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `payload_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `book_id` INT UNSIGNED NOT NULL,
  `author_uid` INT UNSIGNED NOT NULL,
  `coins` INT UNSIGNED NOT NULL,
  `coin_rate` DECIMAL(18,6) NOT NULL,
  `gross_fen` BIGINT UNSIGNED NOT NULL,
  `author_fen` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tip_request` (`ucode`,`request_id`),
  KEY `idx_tip_book_date` (`book_id`,`created_at`),
  KEY `idx_tip_author_date` (`author_uid`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ay_tip_settlement` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `author_uid` INT UNSIGNED NOT NULL,
  `period` CHAR(7) CHARACTER SET ascii NOT NULL,
  `amount_fen` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
  `created_at` DATETIME NOT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tip_author_period` (`author_uid`,`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
