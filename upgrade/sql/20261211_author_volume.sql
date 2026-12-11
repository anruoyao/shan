-- 作者分卷元数据；不修改章节、作品、订阅表或渠道字段。
CREATE TABLE IF NOT EXISTS ay_author_volume (
    book_id INT UNSIGNED NOT NULL,
    volume_id INT UNSIGNED NOT NULL,
    title VARCHAR(80) NOT NULL DEFAULT '',
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (book_id, volume_id),
    KEY volume_order (book_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ay_author_volume_chapter (
    book_id INT UNSIGNED NOT NULL,
    xid INT UNSIGNED NOT NULL,
    volume_id INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (book_id, xid),
    KEY volume_chapters (book_id, volume_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
