-- Minimal synthetic model/migration fixture. Import only into a disposable MySQL 8.4 server, without --force.
-- No member credentials; this schema is not suitable for verifying web login or other legacy features.
CREATE DATABASE shbook_club_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE shbook_club_fixture;
SET NAMES utf8mb4;

CREATE TABLE ay_member (
    id INT UNSIGNED PRIMARY KEY,
    ucode VARCHAR(20) NOT NULL UNIQUE,
    username VARCHAR(64) NOT NULL UNIQUE,
    useremail VARCHAR(100) NOT NULL DEFAULT '',
    usermobile VARCHAR(32) NOT NULL DEFAULT '',
    status TINYINT NOT NULL,
    autologin VARCHAR(100) NOT NULL DEFAULT '',
    nickname VARCHAR(80) NOT NULL,
    headpic VARCHAR(255) NOT NULL DEFAULT '',
    gid VARCHAR(20) NOT NULL DEFAULT '0',
    jinbi INT NOT NULL DEFAULT 0,
    score INT NOT NULL DEFAULT 0,
    sign TINYINT NOT NULL DEFAULT 0,
    validdate DATE DEFAULT NULL,
    mka INT NOT NULL DEFAULT 0,
    mka_date VARCHAR(100) NOT NULL DEFAULT ''
) ENGINE=InnoDB;

CREATE TABLE ay_content (
    id INT UNSIGNED PRIMARY KEY,
    scode VARCHAR(20) NOT NULL,
    status TINYINT NOT NULL,
    title VARCHAR(255) NOT NULL,
    author VARCHAR(80) NOT NULL,
    ico VARCHAR(255) NOT NULL DEFAULT ''
) ENGINE=InnoDB;

CREATE TABLE ay_user (
    id INT UNSIGNED PRIMARY KEY,
    ucode VARCHAR(20) NOT NULL UNIQUE,
    status TINYINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE ay_menu (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mcode VARCHAR(20) NOT NULL UNIQUE,
    pcode VARCHAR(20) NOT NULL,
    name VARCHAR(80) NOT NULL,
    url VARCHAR(255) NOT NULL,
    sorting INT NOT NULL DEFAULT 0,
    status TINYINT NOT NULL DEFAULT 1,
    shortcut VARCHAR(10) NOT NULL DEFAULT '0',
    ico VARCHAR(32) NOT NULL DEFAULT '',
    create_user VARCHAR(64) NOT NULL DEFAULT '',
    update_user VARCHAR(64) NOT NULL DEFAULT '',
    create_time DATETIME DEFAULT NULL,
    update_time DATETIME DEFAULT NULL
) ENGINE=InnoDB;

CREATE TABLE ay_menu_action (mcode VARCHAR(20) NOT NULL) ENGINE=InnoDB;
CREATE TABLE ay_role_level (
    rcode VARCHAR(20) NOT NULL,
    level VARCHAR(255) NOT NULL,
    PRIMARY KEY (rcode, level)
) ENGINE=InnoDB;

INSERT INTO ay_member (id, ucode, username, status, nickname) VALUES
    (5001, '99001', 'lab_reader',       1, '试读书友'),
    (5002, '99002', 'lab_paid_reader',  1, '+86 130-0000-0000'),
    (5003, '99003', 'lab_author',       1, '纸舟作者'),
    (5004, '99004', 'lab_disabled',     0, '停用书友'),
    (5005, '99005', 'lab_other_author', 1, '雾岛作者');

-- Distinct identities keep notification/like cases isolated from older tests' rate limits and inboxes.
INSERT INTO ay_member (id, ucode, username, status, nickname, autologin) VALUES
    (5011, '99011', 'lab_inbox_owner',  1, '消息收件书友', ''),
    (5012, '99012', 'lab_inbox_actor',  1, '<em data-fixture="inbox-actor">消息作者 & 📚</em>', ''),
    (5013, '99013', 'lab_inbox_other',  1, '另一收件书友', ''),
    (5014, '99014', 'lab_inbox_guest',  1, '自动登录游客', 'fixture-guest'),
    (5015, '99015', 'lab_inbox_frozen', 0, '停用消息书友', ''),
    (5016, '99016', 'lab_inbox_reader', 1, '停写检查书友', ''),
    (5021, '99021', 'lab_app_publisher', 1, 'lab_app_publisher', ''),
    (5022, '99022', 'lab_app_responder', 1, '客户端回帖书友', '');
INSERT INTO ay_content (id, scode, status, title, author) VALUES
    (910001, '1', 1, '星港试读录', '纸舟作者'),
    (910002, '2', 1, '雾岛回声', '雾岛作者');
INSERT INTO ay_user (id, ucode, status) VALUES (1, '10001', 1);
INSERT INTO ay_menu (mcode, pcode, name, url) VALUES
    ('M1001', '0', '会员中心', '/admin'),
    ('M171', 'M1001', '会员管理', '/admin/Member/index');
INSERT INTO ay_role_level (rcode, level) VALUES ('lab_staff', '/admin/Member/index');
