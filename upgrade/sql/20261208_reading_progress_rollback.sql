-- 代码回退后保留账号进度和删除记录，重新部署可恢复访问。
-- 如尚未执行正向迁移，只需回退代码和清理模板缓存。
SELECT COUNT(*) AS saved_rows FROM `ay_reading_progress`;
