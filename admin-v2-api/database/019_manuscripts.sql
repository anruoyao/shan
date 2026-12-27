INSERT IGNORE INTO ay_v2_permissions (code,label,resource,action) VALUES
('books.create','建站内待审书（无作者账号归属）','books','create'),
('books.app.manage','维护作品 App 站内频道','books','app.manage'),
('chapters.create','新增待审章节与预约','chapters','create');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('books.create','books.app.manage','chapters.create');
