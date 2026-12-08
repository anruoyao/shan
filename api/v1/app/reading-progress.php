<?php

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/include/reading-progress.fun.php';

function app_api_reading_progress()
{
    global $dsql;
    header('Cache-Control: private, no-store');
    $user = app_api_current_user(true);
    sh_reading_progress_request($dsql, (int) $user['ucode']);
}
