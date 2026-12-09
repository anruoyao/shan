<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !is_string($_GET['sign'] ?? null) ||
    ($_GET['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'failed';
    exit;
}

if (!defined('IS_INDEX')) {
    define('IS_INDEX', true);
    define('PB_FILE', __FILE__);
    require_once dirname(__DIR__, 2) . '/core/init.php';
}
require_once __DIR__ . '/orders.php';

header('Content-Type: text/plain; charset=utf-8');
if (!epay_gateway()->verifyNotify() ||
    ($_GET['pid'] ?? '') !== (string) $GLOBALS['pay_appid']) {
    echo 'failed';
    exit;
}

try {
    $result = epay_settle($_GET);
    if ($result === 'paid') {
        echo 'success';
        exit;
    }
    if (epay_order_number($_GET['out_trade_no'] ?? '')) {
        error_log('易支付订单待核对：' . $_GET['out_trade_no']);
    }
} catch (Throwable $error) {
    error_log('易支付通知入账失败，错误码：' . $error->getCode());
}
echo 'failed';
