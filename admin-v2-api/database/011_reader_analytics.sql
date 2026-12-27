-- Install in the V2 schema. No foreign keys to legacy content and no reading text/URL/IP.
INSERT IGNORE INTO ay_v2_permissions (code,label,resource,action) VALUES
('analytics.site.read','全站在线、活跃与阅读汇总','analytics','site.read'),
('analytics.books.read','权限内作品数据与排行榜','analytics','books.read'),
('analytics.readers.read','查看脱敏的长阅读账号榜','analytics','readers.read');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r JOIN ay_v2_permissions p ON p.resource='analytics' WHERE r.code='super_admin';

-- The live row serializes simultaneous tabs/devices for a single reader.
CREATE TABLE IF NOT EXISTS ay_v2_pulse_live (
  subject_key BINARY(32) NOT NULL, last_seen INT UNSIGNED NOT NULL DEFAULT 0,
  credited_until INT UNSIGNED NOT NULL DEFAULT 0, minute_id INT UNSIGNED NOT NULL DEFAULT 0,
  requests SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY(subject_key), KEY ix_pulse_live_cleanup(last_seen)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ay_v2_pulse_views (
  view_key BINARY(32) NOT NULL, subject_key BINARY(32) NOT NULL,
  sequence_no INT UNSIGNED NOT NULL, last_seen INT UNSIGNED NOT NULL,
  PRIMARY KEY(view_key), KEY ix_pulse_views_cleanup(last_seen)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ay_v2_pulse_titles (
  subject_key BINARY(32) NOT NULL, book_id BIGINT UNSIGNED NOT NULL, chapter_id BIGINT UNSIGNED NOT NULL,
  last_open INT UNSIGNED NOT NULL DEFAULT 0, last_seen INT UNSIGNED NOT NULL,
  session_seconds INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY(subject_key,book_id,chapter_id), KEY ix_pulse_titles_cleanup(last_seen)
) ENGINE=InnoDB;
-- Beijing calendar hour, one row per subject, surface and book, not per request.
CREATE TABLE IF NOT EXISTS ay_v2_pulse_hours (
  bucket DATETIME NOT NULL, surface ENUM('pc','wap','app') NOT NULL,
  subject_key BINARY(32) NOT NULL, member_hint VARCHAR(4) CHARACTER SET ascii NOT NULL,
  book_id BIGINT UNSIGNED NOT NULL, last_seen INT UNSIGNED NOT NULL,
  visits INT UNSIGNED NOT NULL DEFAULT 0, book_opens INT UNSIGNED NOT NULL DEFAULT 0,
  chapter_opens INT UNSIGNED NOT NULL DEFAULT 0, effective_reads INT UNSIGNED NOT NULL DEFAULT 0,
  seconds_read INT UNSIGNED NOT NULL DEFAULT 0, engaged TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY(bucket,surface,subject_key,book_id), KEY ix_pulse_seen(last_seen,surface,subject_key),
  KEY ix_pulse_book(book_id,bucket), KEY ix_pulse_surface(surface,bucket)
) ENGINE=InnoDB;
