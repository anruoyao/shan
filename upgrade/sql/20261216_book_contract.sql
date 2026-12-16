CREATE TABLE IF NOT EXISTS `ay_book_contract` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `book_id` int unsigned NOT NULL,
  `author_uid` int unsigned NOT NULL,
  `editor_ucode` int unsigned NOT NULL DEFAULT '0',
  `initiator_type` varchar(16) NOT NULL DEFAULT 'author',
  `initiator_uid` int unsigned NOT NULL DEFAULT '0',
  `status` varchar(24) NOT NULL DEFAULT 'pending_editor',
  `author_agreed_at` datetime DEFAULT NULL,
  `editor_agreed_at` datetime DEFAULT NULL,
  `signed_at` datetime DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `contract_no` varchar(50) DEFAULT NULL,
  `contract_file` varchar(255) DEFAULT NULL,
  `contract_data` mediumtext,
  `source` varchar(16) NOT NULL DEFAULT 'workflow',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_book_contract_book` (`book_id`,`id`),
  KEY `idx_book_contract_author` (`author_uid`,`status`,`id`),
  KEY `idx_book_contract_editor` (`editor_ucode`,`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `ay_book_contract`
  (`book_id`,`author_uid`,`editor_ucode`,`initiator_type`,`initiator_uid`,`status`,`author_agreed_at`,`editor_agreed_at`,`signed_at`,`contract_no`,`source`,`created_at`,`updated_at`)
SELECT
  c.`id`,
  c.`uid`,
  c.`ucode`,
  'legacy',
  0,
  'signed',
  NOW(),
  NOW(),
  NOW(),
  CONCAT(c.`id`,'-',DATE_FORMAT(CURRENT_DATE(),'%Y%m%d')),
  'legacy',
  NOW(),
  NOW()
FROM `ay_content` c
INNER JOIN `ay_member` m ON m.`ucode`=c.`uid` AND m.`sign`=3
WHERE c.`uid`>4
  AND c.`status`=1
  AND NOT EXISTS (
    SELECT 1 FROM `ay_book_contract` bc WHERE bc.`book_id`=c.`id`
  );

SET @book_contract_menu_code := (
  SELECT CONCAT('M', LPAD(COALESCE(MAX(CAST(SUBSTRING(`mcode`,2) AS UNSIGNED)), 0) + 1, 3, '0'))
  FROM `ay_menu`
  WHERE `mcode` REGEXP '^M[0-9]+$'
);

INSERT INTO `ay_menu`
  (`mcode`,`pcode`,`name`,`url`,`sorting`,`status`,`shortcut`,`ico`,`create_user`,`update_user`,`create_time`,`update_time`)
SELECT
  @book_contract_menu_code,
  'M166',
  '签约管理',
  '/BookContract/index',
  31,
  1,
  '0',
  'fa fa-file-text-o',
  'system',
  'system',
  NOW(),
  NOW()
WHERE NOT EXISTS (SELECT 1 FROM `ay_menu` WHERE `url`='/BookContract/index')
  AND NOT EXISTS (SELECT 1 FROM `ay_menu` WHERE `mcode`=@book_contract_menu_code);

INSERT INTO `ay_role_level` (`rcode`,`level`)
SELECT source.`rcode`, '/BookContract/index'
FROM (
  SELECT DISTINCT `rcode` FROM `ay_role_level` WHERE `level`='/Sort/index'
) AS source
WHERE NOT EXISTS (
  SELECT 1 FROM `ay_role_level` existing_level
  WHERE existing_level.`rcode`=source.`rcode` AND existing_level.`level`='/BookContract/index'
);
