-- 回退应用代码时保留举报表和记录。回退前后执行本查询核对保留的数据量。
SELECT COUNT(*) AS paragraph_comment_reports FROM ay_member_xidcmt_report;
