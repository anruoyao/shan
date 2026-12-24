-- Synthetic data only. These two minimal tables are not a full Shan installation.
INSERT IGNORE INTO shan_v2_legacy_fixture.ay_member (id, ucode, username, nickname, status) VALUES
    (1, 101001, 'fixture_author_1', '- 测试作者甲 -', 1),
    (2, 101002, 'fixture_author_2', '测试作者乙', 1);

INSERT IGNORE INTO shan_v2_legacy_fixture.ay_content (id, uid, title, author, status, scode, update_time) VALUES
    (11001, 101001, '测试小说·山川', '测试作者甲', 1, '110', UTC_TIMESTAMP()),
    (11002, 101002, '测试小说·海洋', '测试作者乙', 2, '110', UTC_TIMESTAMP());
