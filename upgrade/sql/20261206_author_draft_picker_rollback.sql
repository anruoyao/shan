-- 回滚应用代码时保留新增结构和数据。以下查询用于确认回滚前后的草稿数量。
SELECT COUNT(*) AS legacy_drafts FROM ay_author_draft;
SELECT COUNT(*) AS chapter_drafts FROM ay_author_chapter_draft;
