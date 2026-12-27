-- These are separate from account status, contract, login and financial permissions.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('authors.review','初审待审作者（不签约，须指定作者）','authors','review'),
('members.profile','维护普通会员公开昵称','members','profile'),
('groups.manage','维护会员分组名称和说明','groups','manage');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('authors.review','members.profile','groups.manage');
