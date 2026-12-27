-- This capability does not piggyback on editing or deleting links. Requires the
-- original index/delete permissions, a linked identity and a separate switch.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('app.retire','删除已停用的 App 版本记录（保留文件）','app','retire'),
('assets.retire','移除未使用且已停用的推广链接','assets','retire');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('app.retire','assets.retire');
