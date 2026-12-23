-- Shared web/App profile cooldowns. Profile values remain in ay_member.
-- Additive and safe to rerun; no ALTER of legacy MyISAM/zero-date tables.
-- Leave this small table on code rollback; previous code ignores it.
CREATE TABLE IF NOT EXISTS ay_member_profile_rate (
    member_id INT UNSIGNED NOT NULL,
    avatar_after INT UNSIGNED NOT NULL DEFAULT 0,
    nickname_after INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (member_id)
) ENGINE=InnoDB;
