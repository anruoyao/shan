-- App API Token 表
-- 幂等增量脚本：可重复执行，不影响现有数据表
-- 执行：mysql -u<user> -p<password> <dbname> < 20261203_app_api.sql

CREATE TABLE IF NOT EXISTS `ay_app_token` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `uid` INT(11) NOT NULL DEFAULT 0 COMMENT '会员ID ay_member.id',
  `ucode` INT(11) NOT NULL DEFAULT 0 COMMENT '会员编码 ay_member.ucode',
  `token_hash` CHAR(64) NOT NULL DEFAULT '' COMMENT 'Token 的 SHA-256',
  `device` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '设备标识',
  `create_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
  `expire_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
  `last_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_token_hash` (`token_hash`),
  KEY `idx_ucode` (`ucode`),
  KEY `idx_expire_time` (`expire_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='App 登录令牌';
