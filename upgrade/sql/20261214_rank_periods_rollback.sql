-- 回滚排行榜周期查询索引，不涉及业务数据。

SET @dbname = DATABASE();

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.statistics
   WHERE table_schema=@dbname AND table_name='ay_member_buy'
     AND index_name='idx_rank_sale_period') > 0,
  "ALTER TABLE `ay_member_buy` DROP INDEX `idx_rank_sale_period`",
  'SELECT 1'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.statistics
   WHERE table_schema=@dbname AND table_name='ay_member_stow'
     AND index_name='idx_rank_favorite_period') > 0,
  "ALTER TABLE `ay_member_stow` DROP INDEX `idx_rank_favorite_period`",
  'SELECT 1'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
