INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('royalties.ledger.manage','维护正式稿费记录（非打款）','royalties','ledger.manage'),
('contracts.cancel','取消有效签约（仅旧总管理员）','contracts','cancel'),
('contracts.supplement','补填并重新生成历史合同','contracts','supplement');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('royalties.ledger.manage','contracts.cancel','contracts.supplement');
