-- Retain the ownership snapshots when rolling back code. Do not drop the column.
-- Until the fixed code returns, pause royalty creation and book deletion/reassignment:
-- old PHP neither writes nor reads author_uid, so it cannot preserve attribution.
SELECT COUNT(*) AS royalty_rows_with_author_snapshot FROM `ay_gf` WHERE `author_uid` IS NOT NULL;
