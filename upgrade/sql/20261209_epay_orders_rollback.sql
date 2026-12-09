-- 代码回滚后保留交易号、确认时间和 InnoDB 引擎，避免丢失对账依据。
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME IN ('ay_member','ay_member_money','ay_tg_jinbi','ay_epay_order');
SELECT COUNT(*) AS confirmed_transactions FROM ay_epay_order WHERE trade_no IS NOT NULL;
