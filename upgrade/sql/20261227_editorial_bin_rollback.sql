-- Disable ADMIN_V2_REVIEW_BIN_ENABLED and the editorial writer before rollback.
-- Keep status 0 and all markers. Never re-publish or remove manuscripts in bulk.
SELECT COUNT(*) AS retained_markers FROM ay_editorial_bin;
