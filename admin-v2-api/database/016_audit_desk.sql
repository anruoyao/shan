-- Existing audit.read becomes a personal timeline. Site/object grants are explicit.
INSERT IGNORE INTO ay_v2_permissions(code,label,resource,action) VALUES
('audit.books.read','授权作品与章节操作元数据（需审计查询和作品权限）','audit','books.read'),
('audit.site.read','全站非渠道接口审计元数据（须另授审计查询）','audit','site.read'),
('audit.fields.read','审计安全状态摘要（无原始快照、IP 或 UA）','audit','fields.read'),
('media.read','浏览站点公开媒体库','media','read'),
('media.upload','上传并重新编码公开图片','media','upload');
INSERT IGNORE INTO ay_v2_role_permissions(role_id,permission_code,created_at)
SELECT r.id,p.code,UTC_TIMESTAMP(6) FROM ay_v2_roles r CROSS JOIN ay_v2_permissions p
WHERE r.code='super_admin' AND p.resource IN ('audit','media');

-- Only the off-line archival identity inserts a receipt. The Web API may only SELECT.
CREATE TABLE IF NOT EXISTS ay_v2_job_receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job ENUM('archive','verify') NOT NULL,
    finished_at DATETIME(6) NOT NULL,
    succeeded TINYINT UNSIGNED NOT NULL,
    files_checked INT UNSIGNED NOT NULL,
    KEY ix_job_latest(job,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A separate, append-only human attestation; never rewrite the original event or retry a mutation.
CREATE TABLE IF NOT EXISTS ay_v2_operation_checks (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reviewer BIGINT UNSIGNED NOT NULL,
    conclusion ENUM('applied','absent','repaired') NOT NULL,
    work_order VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    KEY ix_checks_when(checked_at),
    CONSTRAINT fk_check_operation FOREIGN KEY (operation_id) REFERENCES ay_v2_operations(operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
