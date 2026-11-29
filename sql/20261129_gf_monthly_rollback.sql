-- 回滚前先导出两张统计表。执行后会删除订阅统计流水和月度编辑数据。
DROP TABLE IF EXISTS `ay_gf_monthly_stat`;
DROP TABLE IF EXISTS `ay_gf_subscription_event`;
