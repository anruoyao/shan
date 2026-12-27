-- Append a durable intent before making a change on the other connection.
CREATE TABLE IF NOT EXISTS ay_v2_operations (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor BIGINT UNSIGNED NOT NULL,
    action VARCHAR(80) NOT NULL,
    object_type VARCHAR(32) NOT NULL,
    object_id VARCHAR(64) NOT NULL,
    book_id VARCHAR(20) NOT NULL DEFAULT '',
    state ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',
    created_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (operation_id),
    KEY ix_actor_history (actor,created_at),
    KEY ix_pending (state,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO ay_v2_permissions (code,label,resource,action) VALUES
('books.edit','编辑作品基本信息与排序','books','edit'),
('books.review','审核、撤回作品','books','review'),
('chapters.read.body','查看授权章节正文','chapters','read.body'),
('chapters.review','审核、撤回及退回章节','chapters','review'),
('chapters.edit','编辑未公开章节与排序','chapters','edit'),
('club.read','书友圈举报与内容','club','read'),
('club.content.manage','隐藏与恢复社区内容','club','content.manage'),
('club.flags.manage','管理置顶和精华','club','flags.manage'),
('club.reports.manage','处置举报','club','reports.manage'),
('club.logs.read','查阅版务日志','club','logs.read'),
('channels.read','查看作品渠道授权','channels','read'),
('channels.manage','更改作品渠道授权','channels','manage'),
('contracts.read','查询作品签约状态','contracts','read'),
('contracts.manage','管理作品签约','contracts','manage'),
('contracts.document','查阅合同文件','contracts','document'),
('royalties.read','查阅稿费与月度汇总','royalties','read'),
('royalties.manage','登记稿费和复核','royalties','manage');
INSERT IGNORE INTO ay_v2_role_permissions (role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.resource IN ('books','chapters','club','channels','contracts','royalties');
