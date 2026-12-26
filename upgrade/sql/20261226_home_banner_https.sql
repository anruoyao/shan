-- 仅修复生产首页横幅的已核对版本。重复运行或运营编辑过内容时不更新。
UPDATE ay_ad
SET adbody = REPLACE(REPLACE(adbody, 'http://139.196.237.28/', 'https://shbook.top/'),
                     'http://shbook.top/', 'https://shbook.top/')
WHERE id = 104 AND adstatus = 1
  AND SHA2(BINARY adbody, 256) = 'e6168dfa5b5cd8e8f2371def5a254503d8e62a3944b91822451ba306742fa73a'
LIMIT 1;
