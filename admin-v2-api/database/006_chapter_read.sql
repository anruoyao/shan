-- Read-only chapter titles and statuses use the parent book's existing scope.
INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('chapters.read', '查看权限范围内的章节目录', 'chapters', 'read');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT r.id, p.code, UTC_TIMESTAMP(6)
FROM ay_v2_roles r
CROSS JOIN ay_v2_permissions p
WHERE r.code = 'super_admin' AND p.code = 'chapters.read';
