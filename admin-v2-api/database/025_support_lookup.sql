-- Global read-only support capabilities. Neither grants a financial write.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('withdrawals.read','全站提现核对（不含收款资料）','withdrawals','read'),
('members.benefits.read','单个普通会员积分、金币和卡期查询','members','benefits.read');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('withdrawals.read','members.benefits.read');
