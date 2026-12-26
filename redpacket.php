<?php
declare(strict_types=1);

define('IS_INDEX', true);
define('URL_BIND', 'home');
define('PB_FILE', __FILE__);
require __DIR__ . '/core/init.php';
require_once ROOT_PATH . '/include/club.fun.php';

(new app\home\controller\RedPacketController())->index();
