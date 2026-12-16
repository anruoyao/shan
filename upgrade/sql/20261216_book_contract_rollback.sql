DELETE FROM `ay_role_level` WHERE `level`='/BookContract/index';

DELETE FROM `ay_menu` WHERE `url`='/BookContract/index' AND `mcode`='M169';

-- Keep ay_book_contract and generated contract files. They contain signed status and agreement records.
