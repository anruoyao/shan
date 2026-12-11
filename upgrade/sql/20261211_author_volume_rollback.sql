-- 回退代码并清理模板缓存；保留分卷和章节归属，重新部署后可继续使用。
SELECT COUNT(*) AS retained_volumes FROM ay_author_volume WHERE volume_id > 0;
SELECT COUNT(*) AS retained_chapter_assignments FROM ay_author_volume_chapter;
