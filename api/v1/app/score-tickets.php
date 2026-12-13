<?php

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/include/score-ticket.fun.php';

function app_api_score_tickets_mutation($action)
{
    global $dsql;
    app_api_require_post();
    $user = app_api_current_user(true);
    $body = app_api_body();
    $bookId = $action === 'checkin' || $action === 'exchange' ? 0 : filter_var($body['book_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 4294967295)));
    if ($bookId === false) {
        app_api_fail(400, '奖励参数有误');
    }
    $type = isset($body['type']) && is_string($body['type']) ? $body['type'] : '';
    $requestId = isset($body['request_id']) && is_string($body['request_id']) ? $body['request_id'] : '';
    $currency = isset($body['currency']) && is_string($body['currency']) ? $body['currency'] : '';
    sh_score_ticket_mutate($dsql, $user, $action, $type, $bookId, $requestId, false, $currency);
}

function app_api_score_wallet()
{
    global $dsql;
    sh_score_ticket_require_ready($dsql);
    $user = app_api_current_user(true);
    app_api_ok(sh_score_ticket_result($dsql, (int) $user['ucode'], 0));
}

function app_api_score_checkin()
{
    app_api_score_tickets_mutation('checkin');
}

function app_api_score_exchange()
{
    app_api_score_tickets_mutation('exchange');
}

function app_api_score_inventory()
{
    global $dsql;
    sh_score_ticket_require_ready($dsql);
    $user = app_api_current_user(true);
    $wallet = sh_score_ticket_wallet($dsql, (int) $user['ucode']);
    app_api_ok(array('tickets' => $wallet['tickets'], 'wallet' => $wallet));
}

function app_api_ticket_redeem()
{
    app_api_score_tickets_mutation('vote');
}

function app_api_book_tip()
{
    global $dsql;
    app_api_require_post();
    $user = app_api_current_user(true);
    $body = app_api_body();
    require_once dirname(__DIR__, 3) . '/include/reader-tip.fun.php';
    sh_reader_tip_mutate($dsql, $user, $body['book_id'] ?? null, $body['coins'] ?? null, $body['request_id'] ?? null);
}
