-- App 版本管理回滚
-- 仅删除本功能新增的表、菜单与权限，不影响现有业务数据

DROP TABLE IF EXISTS `ay_app_version`;

DELETE FROM `ay_menu_action` WHERE `mcode` = 'M170';
DELETE FROM `ay_menu` WHERE `mcode` IN ('M169', 'M170');
