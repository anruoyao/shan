-- 仅在一次性 MySQL 8.4 空库中使用；不包含任何真实账号或登录凭据。
-- 票、打赏、红包表由 CLI 测试直接运行项目升级脚本创建。
CREATE TABLE ay_member (
    id INT UNSIGNED PRIMARY KEY,
    ucode VARCHAR(20) NOT NULL UNIQUE,
    username VARCHAR(64) NOT NULL UNIQUE,
    nickname VARCHAR(80) NOT NULL,
    headpic VARCHAR(255) NOT NULL DEFAULT '',
    autologin VARCHAR(100) NOT NULL DEFAULT '',
    status TINYINT NOT NULL DEFAULT 1,
    jinbi INT NOT NULL DEFAULT 0,
    score INT NOT NULL DEFAULT 37
) ENGINE=InnoDB;

CREATE TABLE ay_content (
    id INT UNSIGNED PRIMARY KEY,
    uid INT UNSIGNED NOT NULL,
    status TINYINT NOT NULL,
    title VARCHAR(255) NOT NULL,
    scode VARCHAR(20) NOT NULL DEFAULT '1',
    author VARCHAR(80) NOT NULL DEFAULT '合成作者',
    ico VARCHAR(255) NOT NULL DEFAULT '',
    likes INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE ay_member_stow (
    uid INT UNSIGNED NOT NULL,
    id INT UNSIGNED NOT NULL,
    PRIMARY KEY (uid, id)
) ENGINE=InnoDB;

CREATE TABLE ay_club_topic (
    id BIGINT UNSIGNED PRIMARY KEY,
    author_id INT UNSIGNED NOT NULL,
    type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE ay_club_topic_book (
    topic_id BIGINT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (topic_id, book_id)
) ENGINE=InnoDB;

-- id 与 ucode 故意不同，防止误用帖子作者 ID、收藏者或票券账户。
INSERT INTO ay_member (id,ucode,username,nickname,jinbi,status) VALUES
    (1,'99001','packet_sender','发包书友',10000,1),
    (2,'99002','packet_reader','领包书友',0,1),
    (3,'99003','packet_short','余额不足',59,1),
    (4,'99004','packet_other','另一书友',0,1),
    (5,'99005','packet_author','合成作者',0,1),
    (6,'99006','packet_disabled','停用书友',500,0);
INSERT INTO ay_content (id,uid,status,title) VALUES
    (11,99005,1,'合成作品甲'), (12,99005,1,'合成作品乙'), (13,99005,0,'下架作品');
