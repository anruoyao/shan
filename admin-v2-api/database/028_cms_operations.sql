INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('cms.text','校对单页、非小说文章的纯文本','cms','text'),
('cms.create','新建及复制普通文章草稿','cms','create'),
('cms.batch','按清单逐篇建立普通文章草稿','cms','batch'),
('cms.publish','发布或撤下单页及非小说文章','cms','publish'),
('schema.manage','改模型、字段及表单的显示信息（不改结构）','schema','manage'),
('forms.read','查阅核准表单的限定记录','forms','read'),
('assets.creative','维护非脚本广告素材','assets','creative'),
('assets.words.remove','移除一条关键词或替换规则','assets','words_remove'),
('system.cache','刷新旧站模板与页面缓存（不含会话）','system','cache');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.code IN ('cms.text','cms.create','cms.batch','cms.publish','schema.manage',
    'forms.read','assets.creative','assets.words.remove','system.cache');
