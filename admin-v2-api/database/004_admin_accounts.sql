-- Apply to an existing isolated Admin V2 test/deployment schema to enable account administration.
-- The API still restricts account mutations to an active super_admin.
INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('accounts.read', '查看新后台账号', 'accounts', 'read'),
('accounts.manage', '创建和维护新后台账号', 'accounts', 'manage');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT r.id, p.code, UTC_TIMESTAMP(6)
FROM ay_v2_roles r
CROSS JOIN ay_v2_permissions p
WHERE r.code = 'super_admin' AND p.code IN ('accounts.read', 'accounts.manage');
