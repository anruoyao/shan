-- Apply before enabling coin-funded monthly tickets. Existing score deltas are preserved.
SET @shbook_coin_delta_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ay_score_ticket_event'
      AND COLUMN_NAME = 'coin_delta'
);
SET @shbook_coin_delta_sql := IF(
    @shbook_coin_delta_exists = 0,
    'ALTER TABLE `ay_score_ticket_event` ADD COLUMN `coin_delta` INT NOT NULL DEFAULT 0 COMMENT ''金币变动额，扣款为负数'' AFTER `score_delta`',
    'SELECT 1'
);
PREPARE shbook_coin_delta_stmt FROM @shbook_coin_delta_sql;
EXECUTE shbook_coin_delta_stmt;
DEALLOCATE PREPARE shbook_coin_delta_stmt;
