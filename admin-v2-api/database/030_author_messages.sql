-- Linked editors also need an assigned book in the active area at send time.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('authors.message','向指定作者发送站内信','authors','message');

INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT id,'authors.message',UTC_TIMESTAMP(6) FROM ay_v2_roles WHERE code='super_admin';
