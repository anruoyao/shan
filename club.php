<?php
declare(strict_types=1);

// Fixed internal target of the /club Web rule. Never dispatch using the query string.
header('Cache-Control: private, no-store');
header('Content-Type: text/plain; charset=UTF-8');
$clubPath = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
if ($clubPath !== '/club' && !str_starts_with($clubPath, '/club/')) {
    http_response_code(404);
    exit('页面不存在。');
}

require_once __DIR__ . '/include/club.fun.php';
if (sh_club_mode() === 'off') {
    http_response_code(404);
    exit('页面不存在。');
}

define('IS_INDEX', true);
define('URL_BIND', 'home');
define('PB_FILE', __FILE__);
require __DIR__ . '/core/init.php';
(new app\home\controller\ClubController())->index();
