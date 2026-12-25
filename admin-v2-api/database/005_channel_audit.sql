-- Idempotent migration for the read-only channel API audit view.
-- It intentionally adds no audit columns: channel requests use the existing
-- tamper-evident event chain with action = channel.api.request.
INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('audit.channel.read', '查询渠道接口审计摘要', 'audit.channel', 'read');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT r.id, p.code, UTC_TIMESTAMP(6)
FROM ay_v2_roles r
CROSS JOIN ay_v2_permissions p
WHERE r.code = 'super_admin' AND p.code = 'audit.channel.read';
