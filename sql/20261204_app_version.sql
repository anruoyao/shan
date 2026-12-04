-- App 版本管理
-- 幂等增量脚本：可重复执行，不影响现有数据表
-- 执行：mysql -u<user> -p<password> <dbname> < 20261204_app_version.sql

CREATE TABLE IF NOT EXISTS `ay_app_version` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `version_name` VARCHAR(20) NOT NULL DEFAULT '' COMMENT '版本号，如 1.0.3',
  `version_code` INT(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '版本序号，如 3，App 用于比较新旧',
  `download_url` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'APK 下载地址，可填 /app/xxx.apk 或完整 URL',
  `changelog` TEXT COMMENT '更新说明',
  `force_update` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '是否强制更新',
  `status` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1 COMMENT '是否启用',
  `create_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
  `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY (`id`),
  KEY `idx_version_code` (`version_code`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='App 版本发布';

-- app管理 标签页
INSERT INTO `ay_menu` (`mcode`, `pcode`, `name`, `url`, `sorting`, `status`, `shortcut`, `ico`, `create_user`, `update_user`, `create_time`, `update_time`)
SELECT 'M169', '0', 'app管理', '/admin/M169/index', 7, 1, '0', 'fa-mobile', 'admin', 'admin', NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu` WHERE `mcode` = 'M169');

-- app版本 二级菜单
INSERT INTO `ay_menu` (`mcode`, `pcode`, `name`, `url`, `sorting`, `status`, `shortcut`, `ico`, `create_user`, `update_user`, `create_time`, `update_time`)
SELECT 'M170', 'M169', 'app版本', '/admin/App/index', 701, 1, '0', 'fa-cloud-upload', 'admin', 'admin', NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu` WHERE `mcode` = 'M170');

-- app版本 功能权限
INSERT INTO `ay_menu_action` (`mcode`, `action`)
SELECT 'M170', 'add' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu_action` WHERE `mcode` = 'M170' AND `action` = 'add');

INSERT INTO `ay_menu_action` (`mcode`, `action`)
SELECT 'M170', 'del' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu_action` WHERE `mcode` = 'M170' AND `action` = 'del');

INSERT INTO `ay_menu_action` (`mcode`, `action`)
SELECT 'M170', 'mod' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu_action` WHERE `mcode` = 'M170' AND `action` = 'mod');
