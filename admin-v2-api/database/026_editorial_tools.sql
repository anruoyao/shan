-- V2 schema only. No legacy data is changed by this migration.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('books.tags','作品标签与栏目索引维护','books','tags'),
('books.retire','未公开作品移入回收站与恢复待审','books','retire'),
('chapters.retire','未公开章节移入回收站与恢复待审','chapters','retire');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('books.tags','books.retire','chapters.retire');
