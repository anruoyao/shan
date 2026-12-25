-- Existing installations: grant read-only review preview to the built-in super admin role.
INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES
('chapters.review.read', '预览权限范围内的章节审核结果', 'chapters', 'review.read');

INSERT IGNORE INTO ay_v2_role_permissions (role_id, permission_code, created_at)
SELECT id, 'chapters.review.read', UTC_TIMESTAMP(6)
FROM ay_v2_roles WHERE code = 'super_admin';
