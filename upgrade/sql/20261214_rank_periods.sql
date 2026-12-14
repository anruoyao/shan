-- 排行榜日/周/月榜查询索引。
-- 只增加现有流水表索引，不修改历史数据和业务字段。

SET @dbname = DATABASE();

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.statistics
   WHERE table_schema=@dbname AND table_name='ay_member_buy'
     AND index_name='idx_rank_sale_period') > 0,
  'SELECT 1',
  "ALTER TABLE `ay_member_buy` ADD KEY `idx_rank_sale_period` (`lx`,`create_time`,`id`)"
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.statistics
   WHERE table_schema=@dbname AND table_name='ay_member_stow'
     AND index_name='idx_rank_favorite_period') > 0,
  'SELECT 1',
  "ALTER TABLE `ay_member_stow` ADD KEY `idx_rank_favorite_period` (`create_time`,`id`,`uid`)"
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
