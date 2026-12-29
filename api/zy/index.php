<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/include/zhangyue-channel.php';

$path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
$route = sh_zhangyue_route($path);
if ($route !== null) {
    ChannelAudit::begin($route[1], '6');
}

sh_channel_distribution_headers();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

$config = sh_zhangyue_config();
[$status, $payload] = sh_zhangyue_response((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $path, $_GET, $_POST, $config,
    static fn(): PDO => sh_zhangyue_connect($config));
if ($status === 405) {
    header($route !== null && $route[2] ? 'Allow: GET, POST' : 'Allow: GET');
}
http_response_code($status);
sh_channel_distribution_json($payload);
