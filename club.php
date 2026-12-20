<?php
declare(strict_types=1);

// Fixed internal target of the /club Web rule. The trusted route path is carried
// by the internal rewrite; direct PHP access is blocked by Nginx.
header('Cache-Control: private, no-store');
header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/include/club.fun.php';
$clubPath = sh_club_request_path();
// Nginx internally rewrites /club/ to this fixed PHP entry. Direct /club.php
// remains blocked by the internal-only location; the marker is not user input.
$clubInternal = ($_SERVER['CLUB_INTERNAL'] ?? '') === '1';
if (!$clubInternal && $clubPath !== '/club' && !str_starts_with($clubPath, '/club/')) {
    http_response_code(404);
    exit('页面不存在。');
}

if (sh_club_mode() === 'off') {
    http_response_code(404);
    exit('页面不存在。');
}

define('IS_INDEX', true);
define('URL_BIND', 'home');
define('PB_FILE', __FILE__);
require __DIR__ . '/core/init.php';
(new app\home\controller\ClubController())->index();
