<?php

require_once __DIR__ . '/api.php';
require_once dirname(__DIR__, 2) . '/include/member/include/member-payment-audit.fun.php';

function epay_methods()
{
    global $pay_btn;
    $methods = array();
    if (in_array((int) $pay_btn, array(1, 2), true)) {
        $methods[1] = array('code' => 'wechat', 'name' => '微信支付', 'type' => 1);
    }
    if (in_array((int) $pay_btn, array(1, 3), true)) {
        $methods[2] = array('code' => 'alipay', 'name' => '支付宝', 'type' => 2);
    }
    return $methods;
}

function epay_ready()
{
    global $pay_ready, $pay_appid, $pay_appsecret;
    return strpos((string) $pay_ready, '__697code.com') !== false && $pay_appid && $pay_appsecret;
}

function epay_amount_cents($amount)
{
    if ((!is_string($amount) && !is_int($amount) && !is_float($amount)) ||
        !preg_match('/\A([0-9]{0,8})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts) || $parts[0] === '') {
        return null;
    }
    return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
}

function epay_coins($cents)
{
    global $rmb2jinbi;
    // 旧订单将按比例计算出的十进制金额写入整数金币字段，由 MySQL 四舍五入。
    return (int) round($cents * (float) $rmb2jinbi / 100, 0, PHP_ROUND_HALF_UP);
}

function epay_tiers()
{
    global $pay_je;
    $tiers = array();
    foreach (explode(',', (string) $pay_je) as $amount) {
        $cents = epay_amount_cents(trim($amount));
        if ($cents > 0 && $cents <= 1000000 && ($coins = epay_coins($cents)) > 0) {
            $tiers[] = array('amount' => $cents / 100, 'jinbi' => $coins);
        }
    }
    return $tiers;
}

function epay_order_number($number)
{
    return (is_string($number) || is_int($number)) && preg_match('/\A[0-9]{1,20}\z/', (string) $number);
}

function epay_cards()
{
    global $pay_ka;
    $cards = array();
    foreach (explode(',', (string) $pay_ka) as $index => $entry) {
        $parts = explode('-', $entry);
        if (!empty($parts[0]) && !empty($parts[1]) && ctype_digit($parts[1]) && epay_amount_cents($parts[2] ?? '') > 0) {
            $cards[$index + 1] = $parts;
        }
    }
    return $cards;
}

// 使用独立写库连接，避免从库延迟和框架连接的请求级自动提交。
function epay_db()
{
    static $db;
    if (!$db) {
        $config = \core\basic\Config::get('database');
        $host = $config['host'] === 'localhost' && empty($config['socket']) ? '127.0.0.1' : $config['host'];
        $connection = mysqli_init();
        if (!$connection || !$connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5) ||
            !@$connection->real_connect($host, $config['user'], $config['passwd'], $config['dbname'], (int) $config['port'], $config['socket'] ?? null) ||
            !$connection->set_charset($config['charset'] ?? 'utf8')) {
            throw new RuntimeException('支付数据库连接失败');
        }
        $db = $connection;
    }
    return $db;
}

function epay_sql($db, $sql)
{
    $result = $db->query($sql);
    if ($result === false) {
        throw new RuntimeException('支付数据库操作失败', $db->errno);
    }
    return $result;
}

function epay_require_transactional_tables($db)
{
    static $verified = false;
    if (!$verified) {
        foreach (array('ay_member_money', 'ay_member', 'ay_epay_order', 'ay_tg_jinbi') as $table) {
            $definition = epay_sql($db, "SHOW CREATE TABLE `$table`")->fetch_row();
            if (!preg_match('/^\) ENGINE=InnoDB\b/m', $definition[1])) {
                throw new RuntimeException('支付数据库升级尚未完成');
            }
        }
        $column = epay_sql($db, "SHOW COLUMNS FROM ay_member_money LIKE 'ding'")->fetch_assoc();
        if (!preg_match('/\A(?:var)?char\(([0-9]+)\)\z/i', $column['Type'] ?? '', $length) || (int) $length[1] < 20) {
            throw new RuntimeException('支付订单号字段长度不足');
        }
        $verified = true;
    }
}

function epay_order($ding, $uid = 0, $lock = false)
{
    if (!epay_order_number($ding)) {
        return null;
    }
    $db = epay_db();
    $locking = $lock ? ' FOR UPDATE' : '';
    $result = epay_sql($db, "SELECT idx,uid,ding,status,pay,lx,je,jb,id,create_time FROM ay_member_money
        WHERE ding='$ding' AND lx IN ('1','2') LIMIT 2$locking");
    $order = $result->num_rows === 1 ? $result->fetch_assoc() : null;
    return $order && (!$uid || (int) $order['uid'] === (int) $uid) ? $order : null;
}

function epay_resume_order($idx, $uid)
{
    if (!$uid || !epay_order_number($idx)) {
        return null;
    }
    $uid = (int) $uid;
    $idx = (int) $idx;
    $row = epay_sql(epay_db(), "SELECT ding FROM ay_member_money WHERE idx=$idx AND uid=$uid AND status=1
        AND lx IN ('1','2') AND pay IN ('0','2','3')")->fetch_assoc();
    $order = $row ? epay_order($row['ding'], $uid) : null;
    return $order && (int) $order['status'] === 1 && in_array((int) $order['pay'], array(0, 2, 3), true) ? $order : null;
}

function epay_cancel_order($uid, $idx, $withdrawal)
{
    $uid = (int) $uid;
    $idx = (int) $idx;
    if ($uid <= 0 || $idx <= 0) {
        return false;
    }
    if ($withdrawal) {
        return epay_change_withdrawal_status($idx, 0, $uid);
    }
    $db = epay_db();
    epay_sql($db, "UPDATE ay_member_money SET status=0 WHERE idx=$idx AND uid=$uid AND status=1
        AND lx IN ('1','2') AND pay IN ('0','2')");
    return $db->affected_rows === 1;
}

function epay_change_withdrawal_status($idx, $status, $uid = 0)
{
    $idx = (int) $idx;
    $uid = (int) $uid;
    $status = (int) $status;
    if (!in_array($status, array(0, 1), true)) {
        return false;
    }
    $db = epay_db();
    epay_require_transactional_tables($db);
    $where = "idx=$idx AND lx='5' AND status<>$status AND LOCATE('{697}',id)>0";
    $where .= $uid ? " AND uid=$uid AND pay='0'" : " AND pay IN ('0','2')";
    epay_sql($db, 'START TRANSACTION');
    try {
        $order = epay_sql($db, "SELECT uid,jb FROM ay_member_money WHERE $where FOR UPDATE")->fetch_assoc();
        if (!$order || (int) $order['jb'] <= 0) {
            epay_sql($db, 'ROLLBACK');
            return false;
        }
        $owner = (int) $order['uid'];
        $coins = (int) $order['jb'];
        $change = $status === 0 ? "+$coins" : "-$coins";
        $balanceCheck = $status === 1 ? " AND jinbi>=$coins" : '';
        epay_sql($db, "UPDATE ay_member SET jinbi=jinbi$change WHERE ucode=$owner$balanceCheck LIMIT 1");
        if ($db->affected_rows !== 1) {
            epay_sql($db, 'ROLLBACK');
            return false;
        }
        epay_sql($db, "UPDATE ay_member_money SET status=$status WHERE $where");
        if ($db->affected_rows !== 1) {
            throw new RuntimeException('提现订单状态更新失败');
        }
        epay_sql($db, 'COMMIT');
        return true;
    } catch (Throwable $error) {
        epay_sql($db, 'ROLLBACK');
        throw $error;
    }
}

function epay_legacy_card($order)
{
    $id = (int) $order['jb'] - 6970;
    $card = epay_cards()[$id] ?? null;
    return $card && epay_amount_cents($card[2]) === epay_amount_cents($order['je']) ? $id : 0;
}

function epay_order_card($order)
{
    $ding = $order['ding'];
    if (!epay_order_number($ding)) {
        return 0;
    }
    $meta = epay_sql(epay_db(), "SELECT card_id FROM ay_epay_order WHERE ding='$ding'")->fetch_assoc();
    return $meta ? (int) $meta['card_id'] : epay_legacy_card($order);
}

function epay_create_order($uid, $amount, $channel, $bookId = 0, $cardId = 0)
{
    global $ready_pay_num, $tg_jinbi, $locoysafe;
    $cents = epay_amount_cents($amount);
    $methods = epay_methods();
    if (!$uid || !epay_ready() || !isset($methods[$channel]) || $cents === null || $cents < 1 || $cents > 1000000) {
        throw new DomainException('充值金额或支付方式无效');
    }
    $uid = (int) $uid;
    $bookId = (int) $bookId;
    $cardId = (int) $cardId;
    $days = 0;
    $coins = epay_coins($cents);
    if ($cardId) {
        $card = epay_cards()[$cardId] ?? null;
        if (!$card || epay_amount_cents($card[2]) !== $cents) {
            throw new DomainException('会员卡或金额无效');
        }
        $days = (int) $card[1];
        $coins = 6970 + $cardId;
    }
    if ($coins <= 0) {
        throw new DomainException('充值金额无效');
    }
    $referrer = 0;
    $promotion = 0;
    $reward = 0;
    $referral = explode('-', (string) session('tg'));
    if ($tg_jinbi && !empty($locoysafe) && count($referral) === 3 && ctype_digit($referral[0]) && ctype_digit($referral[1]) &&
        hash_equals(md5($referral[0] . $referral[1] . $locoysafe), $referral[2])) {
        $promotion = (int) $referral[0];
        $referrer = (int) $referral[1];
        if ($referrer !== $uid) {
            $reward = max(0, (int) ceil($coins * (float) rtrim($tg_jinbi, '%') / 100));
        }
    }
    $db = epay_db();
    epay_require_transactional_tables($db);
    $price = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    $time = get_datetime();
    $limit = (int) $ready_pay_num;
    epay_sql($db, 'START TRANSACTION');
    try {
        $member = epay_sql($db, "SELECT ucode FROM ay_member WHERE ucode=$uid AND status=1 LIMIT 1 FOR UPDATE")->fetch_assoc();
        if (!$member) {
            throw new DomainException('会员不可用');
        }
        if ($limit > 0) {
            $pending = epay_sql($db, "SELECT COUNT(*) AS n FROM ay_member_money WHERE uid=$uid AND status=1
                AND lx IN ('1','2') AND pay IN ('0','2')")->fetch_assoc();
            if ((int) $pending['n'] >= $limit) {
                throw new DomainException('待处理订单过多，请先处理现有订单', 429);
            }
        }
        $reserved = false;
        for ($attempt = 0; $attempt < 5 && !$reserved; $attempt++) {
            $ding = date('YmdHis') . sprintf('%06d', random_int(0, 999999));
            if (epay_sql($db, "SELECT idx FROM ay_member_money WHERE ding='$ding' LIMIT 1")->num_rows) {
                continue;
            }
            epay_sql($db, "INSERT INTO ay_epay_order (ding,card_id,card_days,promotion_id,referrer_uid,reward)
                VALUES ('$ding',$cardId,$days,$promotion,$referrer,$reward) ON DUPLICATE KEY UPDATE ding=ding");
            $reserved = $db->affected_rows === 1;
        }
        if (!$reserved) {
            throw new RuntimeException('无法分配充值订单号');
        }
        epay_sql($db, "INSERT INTO ay_member_money (uid,status,ding,je,jb,lx,pay,id,create_time,tip)
            VALUES ($uid,1,'$ding','$price',$coins,'$channel','0',$bookId,'$time','')");
        epay_sql($db, 'COMMIT');
    } catch (Throwable $error) {
        epay_sql($db, 'ROLLBACK');
        throw $error;
    }
    return array('ding' => $ding, 'je' => $price, 'jb' => $coins, 'lx' => $channel, 'id' => $bookId);
}

function epay_payment_parameters($order, $name, $returnUrl)
{
    global $pay_appid, $PC_URL;
    $base = $PC_URL ?: pcbase('all');
    return array(
        'pid' => $pay_appid,
        'type' => (int) $order['lx'] === 1 ? 'wxpay' : 'alipay',
        'out_trade_no' => $order['ding'],
        'name' => trim(strip_tags($name)) ?: '金币充值',
        'money' => $order['je'],
        'notify_url' => rtrim($base, '/') . '/pay/epay/notify.php',
        'return_url' => $returnUrl
    );
}

// 只接收已验签通知或经 HTTPS 查单确认的成功结果。
function epay_settle($payment)
{
    global $pay_appid;
    $ding = $payment['out_trade_no'] ?? '';
    $trade = $payment['trade_no'] ?? '';
    if (is_int($trade) && $trade > 0) {
        $trade = (string) $trade;
    }
    $paidCents = epay_amount_cents($payment['money'] ?? null);
    $channel = array('wxpay' => 1, 'alipay' => 2);
    $type = $payment['type'] ?? '';
    $merchant = $payment['pid'] ?? $pay_appid;
    $confirmed = ($payment['trade_status'] ?? '') === 'TRADE_SUCCESS' ||
        (in_array($payment['code'] ?? null, array(1, '1'), true) && in_array($payment['status'] ?? null, array(1, '1'), true));
    if (!$confirmed || !epay_order_number($ding) || !is_string($trade) || !preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/', $trade) ||
        !is_string($type) || !isset($channel[$type]) || $paidCents === null || $paidCents < 1 ||
        (!is_string($merchant) && !is_int($merchant)) || (string) $merchant !== (string) $pay_appid) {
        return 'review';
    }
    $db = epay_db();
    epay_require_transactional_tables($db);
    epay_sql($db, 'START TRANSACTION');
    try {
        $order = epay_order($ding, 0, true);
        if (!$order || (int) $order['lx'] !== $channel[$type] || epay_amount_cents($order['je']) !== $paidCents) {
            epay_sql($db, 'ROLLBACK');
            return 'review';
        }
        $meta = epay_sql($db, "SELECT trade_no,card_id,card_days,promotion_id,referrer_uid,reward FROM ay_epay_order WHERE ding='$ding' FOR UPDATE")->fetch_assoc();
        if ($meta && $meta['trade_no'] !== null && $meta['trade_no'] !== $trade) {
            epay_sql($db, 'ROLLBACK');
            return 'review';
        }
        $idx = (int) $order['idx'];
        $uid = (int) $order['uid'];
        $coins = (int) $order['jb'];
        $newlyPaid = (int) $order['pay'] !== 1;
        $time = get_datetime();
        if (!$meta) {
            // 旧版曾先写余额、后修复订单状态，渠道付款记录无法证明这类订单尚未入账。
            $legacyId = epay_legacy_card($order);
            if ((int) $order['pay'] === 3 || (!$legacyId && strpos((string) $coins, '697') !== false && (int) $order['pay'] !== 1)) {
                epay_sql($db, 'ROLLBACK');
                return 'review';
            }
            $meta = array('card_id' => $legacyId, 'card_days' => (int) (epay_cards()[$legacyId][1] ?? 0),
                'promotion_id' => 0, 'referrer_uid' => 0, 'reward' => 0);
            epay_sql($db, "INSERT INTO ay_epay_order (ding,card_id,card_days) VALUES ('$ding',{$meta['card_id']},{$meta['card_days']})");
        }
        epay_sql($db, "UPDATE ay_epay_order SET trade_no='$trade', confirmed_at=COALESCE(confirmed_at,'$time') WHERE ding='$ding'");
        if ((int) $order['pay'] !== 1) {
            $member = epay_sql($db, "SELECT mka,mka_date FROM ay_member WHERE ucode=$uid LIMIT 1 FOR UPDATE")->fetch_assoc();
            if (!$member || $coins <= 0 || !in_array((int) $order['pay'], array(0, 2, 3), true)) {
                epay_sql($db, 'ROLLBACK');
                return 'review';
            }
            $credit = "jinbi=jinbi+$coins";
            if ($meta['card_id']) {
                $now = strtotime($time);
                $dates = explode(',', (string) $member['mka_date']);
                $end = (int) ($dates[1] ?? 0);
                $start = $end >= $now ? (int) $dates[0] : $now;
                $cardId = $end >= $now ? max((int) $member['mka'], (int) $meta['card_id']) : (int) $meta['card_id'];
                $end = max($end, $now) + (int) $meta['card_days'] * 86400;
                $credit = "mka=$cardId,mka_date='$start,$end'";
            }
            $expiry = date('Y-m-d H:i:s', strtotime($time) + 365 * 86400);
            epay_sql($db, "UPDATE ay_member SET $credit,validdate=IF(validdate<'$time','$expiry',validdate) WHERE ucode=$uid LIMIT 1");
            if ($db->affected_rows !== 1) {
                throw new RuntimeException('会员余额或权益更新失败');
            }
            epay_sql($db, "UPDATE ay_member_money SET status=1,pay='1',create_time='$time' WHERE idx=$idx AND pay IN ('0','2','3')");
            if ($db->affected_rows !== 1) {
                throw new RuntimeException('充值订单状态更新失败');
            }
            $referrer = (int) $meta['referrer_uid'];
            $promotion = (int) $meta['promotion_id'];
            $reward = (int) $meta['reward'];
            if ($referrer && $promotion && $reward) {
                epay_sql($db, "UPDATE ay_member SET jinbi=jinbi+$reward WHERE ucode=$referrer LIMIT 1");
                if ($db->affected_rows === 1) {
                    $price = $order['je'];
                    epay_sql($db, "INSERT INTO ay_tg_jinbi (tgid,uid,jinbi,uid_,je,ding,update_time)
                        VALUES ($promotion,$referrer,$reward,$uid,'$price','$ding','$time')");
                }
            }
        }
        epay_sql($db, 'COMMIT');
        if ($newlyPaid) {
            sh_member_payment_audit_record_order_paid($uid, $idx);
        }
        return 'paid';
    } catch (Throwable $error) {
        epay_sql($db, 'ROLLBACK');
        if ($error->getCode() === 1062) {
            return 'review';
        }
        throw $error;
    }
}

function epay_check_order($order)
{
    if ((int) $order['pay'] === 1) {
        return 'paid';
    }
    if (empty($GLOBALS['pay_appid']) || empty($GLOBALS['pay_appsecret'])) {
        return 'unavailable';
    }
    $result = epay_gateway()->queryOrder($order['ding'], true);
    if (in_array($result['code'] ?? null, array(1, '1'), true) && in_array($result['status'] ?? null, array(1, '1'), true)) {
        $confirmedOrder = $result['out_trade_no'] ?? null;
        return epay_order_number($confirmedOrder) && (string) $confirmedOrder === $order['ding'] ? epay_settle($result) : 'review';
    }
    // 网络请求期间，异步通知可能已经完成入账。
    $current = epay_order($order['ding'], (int) $order['uid']);
    if ($current && (int) $current['pay'] === 1) {
        return 'paid';
    }
    if ((int) ($current['status'] ?? $order['status']) === 0) {
        return 'cancelled';
    }
    if ((int) ($current['pay'] ?? $order['pay']) === 3) {
        return 'review';
    }
    return in_array($result['code'] ?? null, array(1, '1'), true) && in_array($result['status'] ?? null, array(0, '0'), true)
        ? 'pending' : 'unavailable';
}
