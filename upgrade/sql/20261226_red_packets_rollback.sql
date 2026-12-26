-- 回退代码前先停发、停领，保留退款任务直至所有到期本金退完。
-- 不反向改动已入账的余额，保留发包、领包和退款记录以便对账及重新部署。
SELECT COUNT(*) AS saved_packets FROM `ay_red_packet`;
SELECT COUNT(*) AS saved_claims FROM `ay_red_packet_claim`;
