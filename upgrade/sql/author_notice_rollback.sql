-- Business database only, after stopping the new writers and restoring the previous code.
-- Retain all notices, read markers and deduplication keys. Do not replay source events.
SELECT kind, COUNT(*) AS delivered, SUM(read_at IS NULL) AS unread, MAX(id) AS last_notice
  FROM ay_author_notice GROUP BY kind ORDER BY kind;
