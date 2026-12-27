-- Only the independent administrator receives the new grants by default.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('members.read','查询全站普通会员（不含作者）','members','read'),
('members.status','启停普通会员','members','status'),
('members.group','调整普通会员分组','members','group'),
('orders.read','全站充值订单与金额汇总（只读）','orders','read'),
('comments.read','查看授权作品的书评与段评举报','comments','read'),
('comments.replies','查看授权作品的书评回复','comments','replies'),
('comments.manage','审核授权作品的书评和回复','comments','manage'),
('site.read','查看站点基础信息','site','read'),
('site.manage','维护 SEO 与站点文案','site','manage'),
('catalog.read','查看 CMS 栏目与内容配置','catalog','read'),
('catalog.manage','维护 CMS 栏目与内容配置','catalog','manage'),
('assets.read','查看广告、轮播、推广与友情链接','assets','read'),
('assets.manage','维护广告、轮播、推广与友情链接','assets','manage'),
('assets.delete','移除轮播、内链和友情链接','assets','delete'),
('app.read','查看 App 发布记录','app','read'),
('app.manage','新增和编辑 App 版本','app','manage'),
('app.force','变更强制更新版本','app','force'),
('schema.read','查询模型、字段和表单定义','schema','read'),
('settings.read','核对全局参数与搜索设置','settings','read'),
('settings.manage','维护 WAP 搜索配置','settings','manage'),
('system.read','运维健康与受限作业状态','system','read');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.resource IN ('members','orders','comments','site','catalog','assets','app','schema','settings','system');
