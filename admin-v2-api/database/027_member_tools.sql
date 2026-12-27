INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('members.create','开通单个普通会员（初始停用）','members','create'),
('members.generate','分批生成普通会员（初始停用）','members','generate'),
('members.retire','归档停用会员及恢复档案','members','retire'),
('comments.resolve','核定段评举报及隐藏对应段评','comments','resolve'),
('comments.delete','删除无下级且已隐藏的评论','comments','delete');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('members.create','members.generate','members.retire','comments.resolve','comments.delete');
