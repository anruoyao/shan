<?php

if (!isset($dsql)) {
    define('IS_INDEX', true);
    define('URL_BIND', 'pbcode');
    define('PB_FILE', $_SERVER['SCRIPT_FILENAME']);
    require_once dirname(__DIR__, 2) . '/core/start.php';
}

require_once __DIR__ . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/include/reading-progress.fun.php';
header('Cache-Control: private, no-store');

if (app_api_method() === 'POST') {
    // 浏览器的跨站表单无法附带这个请求头。此入口不开放跨域请求。
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if (($_SERVER['HTTP_X_SHBOOK_PROGRESS'] ?? '') !== '1' || $contentType !== 'application/json') {
        app_api_fail(403, '请求来源有误');
    }
}

$uid = (int) session('pboot_ucode');
$memberId = (int) session('pboot_uid');
if ($uid <= 0 || $memberId <= 0 || !sh_reading_progress_row($dsql,
    "select id from ay_member where id=$memberId and ucode=$uid and status=1 limit 1")) {
    app_api_fail(401, '请先登录');
}
sh_reading_progress_request($dsql, $uid);
