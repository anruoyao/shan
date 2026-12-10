-- Score recovery audit and one-time markers. Requires InnoDB on ay_member.
CREATE TABLE IF NOT EXISTS `ay_score_recovery_run` (
    `run_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `mode` ENUM('dry-run','apply') NOT NULL,
    `status` ENUM('planned','applied','failed') NOT NULL,
    `candidate_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    `finished_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`run_id`),
    UNIQUE KEY `uq_score_recovery_source` (`source_sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ay_score_recovery_item` (
    `item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `run_id` BIGINT UNSIGNED NOT NULL,
    `identity_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `member_id` INT UNSIGNED NOT NULL,
    `ucode` INT UNSIGNED NOT NULL,
    `register_time` VARCHAR(20) NOT NULL,
    `source_score` INT NOT NULL,
    `prior_score` INT DEFAULT NULL,
    `result` ENUM('restored','zeroed','already-scored','preserved','marker-exists','unmatched','ambiguous','invalid') NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`item_id`),
    UNIQUE KEY `uq_score_recovery_identity` (`identity_sha256`),
    KEY `idx_score_recovery_run` (`run_id`),
    CONSTRAINT `fk_score_recovery_item_run` FOREIGN KEY (`run_id`) REFERENCES `ay_score_recovery_run` (`run_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `ay_score_recovery_item`
    MODIFY COLUMN `result` ENUM('restored','zeroed','already-scored','preserved','marker-exists','unmatched','ambiguous','invalid') NOT NULL;
