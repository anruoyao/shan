-- Public re-encoded images only. No original photo, EXIF, path supplied by users or attachment names.
CREATE TABLE IF NOT EXISTS ay_v2_media (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    file_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    caption VARCHAR(80) NOT NULL,
    actor BIGINT UNSIGNED NOT NULL,
    width SMALLINT UNSIGNED NOT NULL,
    height SMALLINT UNSIGNED NOT NULL,
    bytes INT UNSIGNED NOT NULL,
    checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ready TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL,
    KEY ix_media_actor(actor,created_at), KEY ix_media_ready(ready,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
