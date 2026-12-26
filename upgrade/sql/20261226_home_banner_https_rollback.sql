-- 仅对本次已知结果恢复两个旧图源和原 HTTP 链接。后续编辑的内容不会被覆盖。
UPDATE ay_ad
SET adbody = REPLACE(REPLACE(REPLACE(adbody,
    'https://shbook.top/%E6%A8%AA%E5%9B%BE.jpg', 'http://139.196.237.28/%E6%A8%AA%E5%9B%BE.jpg'),
    'https://shbook.top/Screenshot_2026-04-05-16-37-19-66_98a3ad1b03a1f4f37bc1b1582cf92d0d.jpg',
    'http://139.196.237.28/Screenshot_2026-04-05-16-37-19-66_98a3ad1b03a1f4f37bc1b1582cf92d0d.jpg'),
    'https://shbook.top/', 'http://shbook.top/')
WHERE id = 104 AND adstatus = 1
  AND SHA2(BINARY adbody, 256) = 'a11b1b90ce993d3748dbcdb943e33ca2a7dc2ea4dc0d8af43fa6e7ad754121e1'
LIMIT 1;
