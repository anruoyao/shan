INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('books.topics.manage','维护上架作品的专题归属','books','topics.manage'),
('books.assign','变更责编（限核准的旧站总管理员）','books','assign'),
('chapters.schedule','调整未到期章节预约','chapters','schedule');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('books.topics.manage','books.assign','chapters.schedule');
