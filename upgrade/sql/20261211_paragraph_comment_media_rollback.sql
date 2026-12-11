-- 回退应用后保留媒体表和文件，以下查询仅核对关联记录。
SELECT COUNT(*) AS media_count,
       COALESCE(SUM(c.id IS NULL), 0) AS missing_comments,
       COALESCE(SUM(c.idx >= 2147483648), 0) AS hidden_comments
FROM ay_member_xidcmt_media m
LEFT JOIN ay_member_xidcmt c ON c.id = m.comment_id;
