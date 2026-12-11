-- 回退应用代码时保留已记录的首次发布时间，供重新发布后继续使用。
SHOW COLUMNS FROM ay_article LIKE 'first_published_at';
