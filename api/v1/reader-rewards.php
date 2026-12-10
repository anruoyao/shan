<?php

if (!isset($dsql)) {
    define('IS_INDEX', true);
    define('URL_BIND', 'pbcode');
    define('PB_FILE', $_SERVER['SCRIPT_FILENAME']);
    require_once dirname(__DIR__, 2) . '/core/start.php';
}

require_once __DIR__ . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/include/score-ticket.fun.php';

sh_score_ticket_handle_web($dsql);
