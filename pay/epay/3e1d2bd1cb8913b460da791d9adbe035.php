<?php

if (!defined('IS_INDEX')) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/orders.php';

$uid = (int) session('pboot_ucode');
try {
    $order = $uid ? epay_order(($ding_ ?? '') ?: session('pay'.$uid.'_ding'), $uid) : null;
    if ($order) {
        epay_require_transactional_tables(epay_db());
    }
} catch (Throwable $error) {
    error_log('易支付收银台读单失败，错误码：' . $error->getCode());
    $order = null;
}
if (!$order || !epay_ready() || !isset(epay_methods()[(int) $order['lx']]) ||
    (int) $order['status'] !== 1 || !in_array((int) $order['pay'], array(0, 2), true)) {
    error('订单不能支付，请返回充值中心查看。', pbcode('member', 'money'), 3);
    exit;
}
$name = '金币充值';
$bookId = (int) $order['id'];
if ($bookId) {
    $book = $dsql->one("SELECT title FROM ay_content WHERE id=$bookId LIMIT 1", 1);
    $name = $book['title'] ?? $name;
}
$returnUrl = pbcode('member', 'pay', 'ok/'.$order['ding']);
if (strpos($returnUrl, '//') === 0) {
    $returnUrl = (is_https() ? 'https:' : 'http:') . $returnUrl;
} elseif (strpos($returnUrl, '/') === 0) {
    $returnUrl = get_http_url() . $returnUrl;
}
echo epay_gateway()->pagePay(epay_payment_parameters($order, $name, $returnUrl));
