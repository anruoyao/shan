-- Optional add-ons on the old member database. No edits to existing tables.
CREATE TABLE IF NOT EXISTS ay_member_retirement (
    member_id INT UNSIGNED PRIMARY KEY,
    ucode INT UNSIGNED NOT NULL,
    operation_id CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
    retired_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS ay_paragraph_decision (
    report_id BIGINT UNSIGNED PRIMARY KEY,
    comment_id BIGINT UNSIGNED NOT NULL,
    operation_id CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
    decision VARCHAR(16) CHARACTER SET ascii NOT NULL,
    decided_at DATETIME NOT NULL,
    KEY ix_paragraph_decided(decision,decided_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
