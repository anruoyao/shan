INSERT IGNORE INTO ay_v2_permissions (code,label,resource,action) VALUES
('analytics.legacy.read','旧版会员注册、登录与访问计数（全站）','analytics','legacy.read');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT id,'analytics.legacy.read',UTC_TIMESTAMP(6) FROM ay_v2_roles WHERE code='super_admin';
