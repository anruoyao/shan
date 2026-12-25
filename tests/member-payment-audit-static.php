<?php
declare(strict_types=1);

// DB-free payment audit contract checks.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/include/member/include/member-payment-audit.fun.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "ok - {$message}\n";
};

$contentEvent = sh_member_payment_audit_content_purchase_event('legacy_member_app', 6001, 71, 9, 'coins');
$check(
    is_array($contentEvent)
        && $contentEvent['action'] === 'member.content.purchase.succeeded'
        && $contentEvent['member_ucode'] === 6001
        && $contentEvent['book_id'] === 71
        && $contentEvent['chapter_id'] === 9,
    'Content purchase event keeps only internal member, book, and chapter IDs.'
);
$check(
    sh_member_payment_audit_content_purchase_event('unknown_source', 6001, 71, 9, 'coins') === null
        && sh_member_payment_audit_content_purchase_event('legacy_member_web', 6001, 71, 9, 'invalid') === null
        && sh_member_payment_audit_content_purchase_event('legacy_member_web', 0, 71, 9, 'score') === null,
    'Content purchase event rejects unapproved sources, currencies, and missing identity.'
);

$privateMarkers = [
    'member_ucode' => 6001,
    'book_id' => 71,
    'chapter_id' => 9,
    'currency' => 'coins',
    'name' => 'PRIVATE-NAME-MUST-NOT-APPEAR',
    'email' => 'PRIVATE-EMAIL-MUST-NOT-APPEAR',
    'mobile' => 'PRIVATE-MOBILE-MUST-NOT-APPEAR',
    'ding' => 'FULL-ORDER-NUMBER-MUST-NOT-APPEAR',
    'trade_no' => 'FULL-TRADE-NUMBER-MUST-NOT-APPEAR',
    'sign' => 'PAYMENT-SIGN-MUST-NOT-APPEAR',
    'token' => 'SESSION-TOKEN-MUST-NOT-APPEAR',
    'raw_callback' => 'CALLBACK-BODY-MUST-NOT-APPEAR',
];
$normalizedContent = sh_member_payment_audit_normalize_event('legacy_member_app', $privateMarkers + $contentEvent);
$normalizedJson = json_encode($normalizedContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$check(
    is_array($normalizedContent)
        && ($normalizedContent['detail']['amount_changed'] ?? null) === true
        && !array_key_exists('amount', $normalizedContent['detail'])
        && is_string($normalizedJson)
        && !preg_match('/PRIVATE-NAME|PRIVATE-EMAIL|PRIVATE-MOBILE|FULL-ORDER-NUMBER|FULL-TRADE-NUMBER|PAYMENT-SIGN|SESSION-TOKEN|CALLBACK-BODY/', $normalizedJson),
    'Payment audit normalization omits contact data, raw callbacks, credentials, and exact amounts.'
);

$orderEvent = sh_member_payment_audit_order_paid_event(6001, 815);
$normalizedOrder = is_array($orderEvent)
    ? sh_member_payment_audit_normalize_event('legacy_payment_provider', $orderEvent)
    : null;
$orderJson = json_encode($normalizedOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$check(
    is_array($normalizedOrder)
        && $normalizedOrder['object_type'] === 'payment_order'
        && $normalizedOrder['object_id'] === '815'
        && $normalizedOrder['actor_type'] === 'system'
        && $normalizedOrder['actor_id'] === 'payment_settlement'
        && $normalizedOrder['actor_label'] === '支付结算服务'
        && $normalizedOrder['actor_roles'] === '["system"]'
        && $normalizedOrder['before'] === ['payment_status' => 'unpaid']
        && $normalizedOrder['after'] === ['payment_status' => 'paid']
        && ($normalizedOrder['detail']['member_ucode'] ?? null) === 6001
        && ($normalizedOrder['detail']['amount_changed'] ?? null) === true
        && !array_key_exists('amount', $normalizedOrder['detail'])
        && is_string($orderJson)
        && !preg_match('/ding|trade_no|money|sign|token/', $orderJson),
    'Order paid event records the internal order ID and status transition, not gateway identifiers or amount.'
);
$check(
    sh_member_payment_audit_normalize_event('legacy_member_app', $orderEvent ?? []) === null,
    'Payment order events reject non-provider sources.'
);

$savedRemoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
$hadRemoteAddress = array_key_exists('REMOTE_ADDR', $_SERVER);
$savedForwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
$hadForwardedFor = array_key_exists('HTTP_X_FORWARDED_FOR', $_SERVER);
try {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.17';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.23';
    $directIp = sh_member_payment_audit_peer_ip();
    $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
    $invalidIp = sh_member_payment_audit_peer_ip();
} finally {
    if ($hadRemoteAddress) {
        $_SERVER['REMOTE_ADDR'] = $savedRemoteAddress;
    } else {
        unset($_SERVER['REMOTE_ADDR']);
    }
    if ($hadForwardedFor) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $savedForwardedFor;
    } else {
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    }
}
$check(
    $directIp === '203.0.113.17' && $invalidIp === '',
    'Audit IP uses only a filter_var/inet_pton-validated REMOTE_ADDR, never X-Forwarded-For.'
);

$auditKeys = ['ADMIN_V2_AUDIT_DSN', 'ADMIN_V2_AUDIT_DB_USER', 'ADMIN_V2_AUDIT_DB_PASSWORD'];
$savedAuditEnvironment = [];
foreach ($auditKeys as $key) {
    $savedAuditEnvironment[$key] = getenv($key);
    putenv($key);
}
$oldErrorLog = ini_get('error_log');
ini_set('error_log', '/dev/null');
try {
    $writeFailure = sh_member_payment_audit_append('legacy_member_app', $contentEvent ?? []);
} finally {
    foreach ($savedAuditEnvironment as $key => $value) {
        if ($value === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $value);
        }
    }
    if (is_string($oldErrorLog)) {
        ini_set('error_log', $oldErrorLog);
    }
}
$check($writeFailure === false, 'Missing audit configuration returns false without connecting to a database.');

$helper = file_get_contents($root . '/include/member/include/member-payment-audit.fun.php');
$appPay = file_get_contents($root . '/api/v1/app/pay.php');
$member = file_get_contents($root . '/include/member/include/member.fun.php');
$orders = file_get_contents($root . '/pay/epay/orders.php');
$notify = file_get_contents($root . '/pay/epay/notify.php');
$check(
    is_string($helper) && is_string($appPay) && is_string($member) && is_string($orders) && is_string($notify),
    'Payment audit source files are available for static checks.'
);
$check(
    strpos($helper, "'ip_address' => sh_member_payment_audit_peer_ip()") !== false
        && strpos($helper, "'user_agent' => ''") !== false
        && strpos($helper, '$_POST') === false
        && strpos($helper, '$_GET') === false
        && strpos($helper, 'HTTP_X_REQUEST_ID') === false
        && strpos($helper, 'HTTP_X_FORWARDED_FOR') === false
        && strpos($helper, 'catch (Throwable $error)') !== false
        && strpos($helper, 'return false;') !== false,
    'Audit writer omits user-agent and other request metadata and keeps write failures best-effort.'
);

$auditLock = strpos($helper, "query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')");
$timestampAfterLock = strpos($helper, '$fields[\'occurred_at\'] = (new DateTime(\'now\', new DateTimeZone(\'UTC\')))->format(\'Y-m-d H:i:s.u\');');
$auditCanonical = strpos($helper, 'json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)',
    $timestampAfterLock === false ? 0 : $timestampAfterLock);
$check(
    $auditLock !== false && $timestampAfterLock !== false && $auditCanonical !== false
        && $auditLock < $timestampAfterLock && $timestampAfterLock < $auditCanonical,
    'Audit timestamp is sampled only after the locked chain head is read and before hashing.'
);

$appSubscribeStart = strpos($appPay, 'function app_api_pay_subscribe()');
$appSubscribeEnd = strpos($appPay, 'function app_api_pay_return()', $appSubscribeStart === false ? 0 : $appSubscribeStart);
$appSubscribe = $appSubscribeStart !== false && $appSubscribeEnd !== false
    ? substr($appPay, $appSubscribeStart, $appSubscribeEnd - $appSubscribeStart)
    : '';
$appPurchaseGate = strpos($appSubscribe, 'if ($status !== \'purchased\')');
$appAudit = strpos($appSubscribe, 'sh_member_payment_audit_record_content_purchase(');
$appSuccess = strpos($appSubscribe, 'app_api_ok(', $appAudit === false ? 0 : $appAudit);
$check(
    $appPurchaseGate !== false && $appAudit !== false && $appSuccess !== false
        && $appPurchaseGate < $appAudit && $appAudit < $appSuccess,
    'App purchase audit runs only after the committed purchased result and before the success response.'
);

$memberPayStart = strpos($member, 'function pay_fun()');
$memberPayEnd = strlen($member);
$memberPay = $memberPayStart !== false && $memberPayEnd !== false
    ? substr($member, $memberPayStart, $memberPayEnd - $memberPayStart)
    : '';
$webPurchase = strpos($memberPay, '$x=dycontent($dy,$ding_,$xid);');
$webFailure = strpos($memberPay, 'if(!$x){', $webPurchase === false ? 0 : $webPurchase);
$webResult = strpos($memberPay, '$time=$arr[4];');
$webAudit = strpos($memberPay, 'sh_member_payment_audit_record_content_purchase(');
$check(
    $webPurchase !== false && $webFailure !== false && $webResult !== false && $webAudit !== false
        && $webPurchase < $webFailure && $webFailure < $webResult && $webResult < $webAudit,
    'Legacy web purchase audit follows dycontent success and does not run on failure or already-owned content.'
);

$settleStart = strpos($orders, 'function epay_settle(');
$settleEnd = strpos($orders, 'function epay_check_order(', $settleStart === false ? 0 : $settleStart);
$settle = $settleStart !== false && $settleEnd !== false
    ? substr($orders, $settleStart, $settleEnd - $settleStart)
    : '';
$lockedOrder = strpos($settle, '$order = epay_order($ding, 0, true);');
$newPaidGate = strpos($settle, '$newlyPaid = (int) $order[\'pay\'] !== 1;');
$settleCommit = strpos($settle, 'epay_sql($db, \'COMMIT\');', $newPaidGate === false ? 0 : $newPaidGate);
$settleAudit = strpos($settle, 'sh_member_payment_audit_record_order_paid(', $settleCommit === false ? 0 : $settleCommit);
$conditionalAudit = strpos($settle, 'if ($newlyPaid) {', $settleCommit === false ? 0 : $settleCommit);
$conditionalClose = $conditionalAudit !== false ? strpos($settle, '}', $conditionalAudit) : false;
$paidReturn = strpos($settle, 'return \'paid\';', $settleAudit === false ? 0 : $settleAudit);
$check(
    $lockedOrder !== false && $newPaidGate !== false && $settleCommit !== false && $settleAudit !== false
        && $conditionalAudit !== false && $conditionalClose !== false && $paidReturn !== false
        && $lockedOrder < $newPaidGate && $newPaidGate < $settleCommit
        && $settleCommit < $settleAudit && $settleAudit < $paidReturn
        && $conditionalAudit < $settleAudit && $settleAudit < $conditionalClose,
    'Provider payment audit runs after commit and only when the locked order changed from unpaid.'
);
$check(
    strpos($notify, 'epay_settle($_GET)') !== false
        && strpos($notify, 'error_log(\'易支付订单待核对：\' . $_GET[\'out_trade_no\'])') === false,
    'Provider callback uses the shared settlement hook without logging a full order number.'
);

fwrite(STDOUT, "PASS: member payment audit static checks\n");
