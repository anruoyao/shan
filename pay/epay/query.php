<?php

if (!defined('IS_INDEX')) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/orders.php';

try {
    $uid = (int) session('pboot_ucode');
    $order = $uid ? epay_order($ding, $uid) : null;
    $result = $order ? epay_check_order($order) : 'unavailable';
    $codes = array('paid' => '1', 'pending' => '2', 'cancelled' => '3', 'review' => '4');
    echo $codes[$result] ?? '0';
} catch (Throwable $error) {
    error_log('易支付网页查单失败，错误码：' . $error->getCode());
    echo '0';
}
