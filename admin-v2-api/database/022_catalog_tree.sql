INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('catalog.create','建立专题或按已授权小说栏目新建分类','catalog','create'),
('catalog.delete','删除已停用且无子节点和关联内容的专题','catalog','delete');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('catalog.create','catalog.delete');
