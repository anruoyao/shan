-- Synthetic data only. These minimal tables are not a full Shan installation.
INSERT IGNORE INTO shan_v2_legacy_fixture.ay_member (id, ucode, username, nickname, status) VALUES
    (1, 101001, 'fixture_author_1', '- 测试作者甲 -', 1),
    (2, 101002, 'fixture_author_2', '测试作者乙', 1);

INSERT IGNORE INTO shan_v2_legacy_fixture.ay_content (id, uid, title, author, status, scode, update_time) VALUES
    (11001, 101001, '测试小说·山川', '测试作者甲', 1, '110', UTC_TIMESTAMP()),
    (11002, 101002, '测试小说·海洋', '测试作者乙', 2, '110', UTC_TIMESTAMP());

INSERT IGNORE INTO shan_v2_legacy_fixture.ay_article (xid, id, xtitle, status) VALUES
    (1100101, 11001, '测试章节·山', 1),
    (1100102, 11001, '测试章节·川', 2),
    (1100201, 11002, '测试章节·海', 1);

INSERT IGNORE INTO shan_v2_legacy_fixture.ay_member_add_update (idx, xid, update_time) VALUES
    (1, 1100102, '2099-01-01 10:00:00');
