<?php
/**
 * App API：充值、支付状态、章节/全本订阅。
 * 订单、金币、作者分成与渠道收入全部沿用现有逻辑，不新增资金口径。
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_epay_config()
{
    global $pay_appid, $pay_appsecret;
    // 必须关闭自动加载：框架自动加载器会把未命名空间的类映射到 core/basic/
    if (!class_exists('EpayCore', false)) {
        require ROOT_PATH . '/pay/epay/api.php';
        return $epay_config;
    }
    return array(
        'apiurl' => 'https://zpayz.cn/',
        'pid' => $pay_appid,
        'key' => $pay_appsecret
    );
}

// 与现有 pay/epay/query.php 一致，使用 out_trade_no 查询订单
function app_api_epay_query($ding)
{
    $config = app_api_epay_config();
    $url = rtrim($config['apiurl'], '/') . '/api.php?act=order&pid=' . rawurlencode($config['pid'])
        . '&key=' . rawurlencode($config['key']) . '&out_trade_no=' . rawurlencode($ding);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        $response = curl_exec($ch);
        curl_close($ch);
    } else {
        $response = @file_get_contents($url);
    }
    if ($response === false) {
        return null;
    }
    $result = json_decode($response, true);
    return is_array($result) ? $result : null;
}

function app_api_pay_link($ding, $amount, $lx, $name)
{
    $config = app_api_epay_config();
    $epay = new EpayCore($config);
    return $epay->getPayLink(array(
        'pid' => $config['pid'],
        'type' => $lx === 1 ? 'wxpay' : 'alipay',
        'out_trade_no' => $ding,
        'name' => $name,
        'money' => $amount,
        'notify_url' => pcbase('all') . 'pay/epay/notify.php',
        'return_url' => pcbase('all') . 'api/v1/index.php?r=pay/return'
    ));
}

function app_api_pay_options()
{
    global $rmb2jinbi, $jinbi2jifen, $pay_je, $pay_btn, $chapter_jb, $free_chapter, $ding_xxx, $vip_all;

    $user = app_api_current_user(false);
    $methods = array();
    $button = intval($pay_btn);
    if ($button === 1 || $button === 2) {
        $methods[] = array('code' => 'wechat', 'name' => '微信支付', 'type' => 1);
    }
    if ($button === 1 || $button === 3) {
        $methods[] = array('code' => 'alipay', 'name' => '支付宝', 'type' => 2);
    }

    $tiers = array();
    foreach (explode(',', (string) $pay_je) as $value) {
        if (is_numeric($value) && floatval($value) > 0) {
            $tiers[] = array(
                'amount' => floatval($value),
                'jinbi' => intval(ceil(floatval($value) * floatval($rmb2jinbi)))
            );
        }
    }

    app_api_ok(array(
        'methods' => $methods,
        'tiers' => $tiers,
        // 会员卡购买暂未开放；pay_ka 配置后可通过后续版本追加
        'cards' => array(),
        'rmb_to_jinbi' => floatval($rmb2jinbi),
        'jinbi_to_score' => floatval($jinbi2jifen),
        'chapter_price' => intval($chapter_jb),
        'free_chapters' => intval($free_chapter),
        'subscribe_mode' => intval($ding_xxx),
        'vip_all' => $vip_all,
        'balance' => $user ? intval($user['jinbi']) : 0,
        'score' => $user ? intval($user['score']) : 0
    ));
}

function app_api_pay_recharge()
{
    global $dsql, $rmb2jinbi, $pay_btn, $ready_pay_num;

    $user = app_api_current_user(true);
    app_api_require_post();

    $amount = floatval(app_api_input('amount'));
    $method = app_api_str('method', 'alipay');
    $lx = ($method === 'wechat' || $method === 'wxpay' || $method === '1') ? 1 : 2;

    $button = intval($pay_btn);
    if (($button === 2 && $lx !== 1) || ($button === 3 && $lx !== 2)) {
        app_api_fail(400, '该支付方式暂不可用');
    }
    if ($amount < 0.01 || $amount > 10000) {
        app_api_fail(400, '充值金额需在 0.01 - 10000 元之间');
    }

    $ucode = intval($user['ucode']);
    $maxUnpaid = intval($ready_pay_num);
    if ($maxUnpaid > 0) {
        $count = $dsql->one("select count(*) as c from ay_member_money where uid=$ucode and status=1 and pay in (0,2)", 1);
        if ($count && intval($count['c']) >= $maxUnpaid) {
            app_api_fail(429, '未支付订单过多，请稍后再试');
        }
    }

    $je = sprintf('%.2f', $amount);
    $jb = intval(ceil($amount * floatval($rmb2jinbi)));
    if (!maxjie_com(0, '', $je, $jb, $lx, 0, 0)) {
        app_api_fail(500, '创建订单失败，请稍后重试');
    }

    $sessionText = paysession(1);
    $parts = explode('{697}', (string) $sessionText);
    $ding = isset($parts[0]) ? trim($parts[0]) : '';
    if ($ding === '') {
        app_api_fail(500, '创建订单失败，请稍后重试');
    }
    $order = $dsql->one("select ding,je,jb from ay_member_money where ding='" . addslashes($ding) . "' limit 1", 1);
    $jinbi = $order ? intval($order['jb']) : $jb;
    $payUrl = app_api_pay_link($ding, $je, $lx, '金币充值');

    app_api_ok(array(
        'ding' => $ding,
        'amount' => $je,
        'jinbi' => $jinbi,
        'method' => $lx === 1 ? 'wechat' : 'alipay',
        'pay_url' => $payUrl
    ), '订单创建成功');
}

function app_api_pay_status()
{
    global $dsql;

    $user = app_api_current_user(true);
    $ding = app_api_str('ding');
    if ($ding === '') {
        app_api_fail(400, '缺少订单号');
    }
    $ucode = intval($user['ucode']);
    $dingSql = addslashes($ding);
    $order = $dsql->one("select idx,uid,ding,je,jb,status,pay,create_time from ay_member_money where ding='$dingSql' limit 1", 1);
    if (!$order || intval($order['uid']) !== $ucode) {
        app_api_fail(404, '订单不存在');
    }

    if (intval($order['pay']) !== 1) {
        $result = app_api_epay_query($ding);
        if (is_array($result) && isset($result['status']) && intval($result['status']) === 1) {
            maxjie_com(1, $ding, '', '', '', 1, '');
            $order = $dsql->one("select ding,je,jb,status,pay from ay_member_money where ding='$dingSql' limit 1", 1);
        }
    }

    $member = $dsql->one("select jinbi,score from ay_member where ucode=$ucode limit 1", 1);
    $paid = $order && intval($order['pay']) === 1;
    app_api_ok(array(
        'ding' => $ding,
        'paid' => $paid,
        'status' => $paid ? 'paid' : 'pending',
        'amount' => $order ? $order['je'] : '0.00',
        'jinbi' => $order ? intval($order['jb']) : 0,
        'balance' => $member ? intval($member['jinbi']) : 0,
        'score' => $member ? intval($member['score']) : 0
    ));
}

function app_api_pay_subscribe()
{
    global $dsql, $chapter_jb, $free_chapter, $vip_all;

    $user = app_api_current_user(true);
    app_api_require_post();

    $bookId = app_api_int('book_id');
    if (!$bookId) {
        $bookId = app_api_int('bookId');
    }
    $xid = app_api_int('chapter_id');
    if (!$xid) {
        $xid = app_api_int('chapterId');
    }
    if ($bookId <= 0) {
        app_api_fail(400, '缺少作品ID');
    }

    $book = $dsql->one("select id,title,gid from ay_content where status=1 and id=$bookId limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }
    $ucode = intval($user['ucode']);
    $balance = intval($user['jinbi']);

    if (!$xid) {
        $xid = 0;
    } else {
        $chapter = $dsql->one("select xid from ay_article where xid=$xid and id=$bookId and status=1 limit 1", 1);
        if (!$chapter) {
            app_api_fail(404, '章节不存在');
        }
    }

    $paidBook = intval($book['gid']) > 0 || $vip_all !== '';
    if (!$paidBook) {
        app_api_ok(array('already' => true, 'free' => true, 'balance' => $balance), '本书免费阅读');
    }

    $count = $dsql->one("select count(*) as c from ay_article where status=1 and id=$bookId", 1);
    $chapterCount = $count ? intval($count['c']) : 0;
    $needChapters = 0;

    if ($xid) {
        $own = $dsql->one("select idx from ay_member_buy where uid=$ucode and id=$bookId and (xid=$xid or xid=0) limit 1", 1);
        if ($own) {
            app_api_ok(array('already' => true, 'balance' => $balance), '本章已订阅');
        }
        // 免费章节直接返回，避免误扣金币
        $position = $dsql->one("select count(*) as c from ay_article where status=1 and id=$bookId and xid<=$xid", 1);
        if ($position && intval($position['c']) <= intval($free_chapter)) {
            app_api_ok(array('already' => true, 'free' => true, 'balance' => $balance), '免费章节无需订阅');
        }
        $needChapters = 1;
    } else {
        $last = $dsql->one("select idx,max_xid from ay_member_buy where id=$bookId and xid=0 and uid=$ucode order by idx desc limit 1", 1);
        if ($last) {
            $maxXid = intval($last['max_xid']);
            if (!$maxXid) {
                app_api_ok(array('already' => true, 'balance' => $balance), '当前内容已经订阅过啦');
            }
            $newCount = $dsql->one("select count(*) as c from ay_article where status=1 and id=$bookId and xid>$maxXid", 1);
            if (!$newCount || intval($newCount['c']) <= 0) {
                app_api_ok(array('already' => true, 'balance' => $balance), '当前内容已经订阅过啦');
            }
            $extra = $dsql->one("select count(*) as c from ay_member_buy where id=$bookId and uid=$ucode and idx>" . intval($last['idx']), 1);
            $needChapters = intval($newCount['c']) - ($extra ? intval($extra['c']) : 0);
            if ($needChapters <= 0) {
                app_api_ok(array('already' => true, 'balance' => $balance), '当前内容已经订阅过啦');
            }
        } else {
            $bought = $dsql->one("select count(*) as c from ay_member_buy where id=$bookId and uid=$ucode", 1);
            $needChapters = max(0, $chapterCount - intval($free_chapter) - ($bought ? intval($bought['c']) : 0));
            if ($needChapters <= 0) {
                app_api_ok(array('already' => true, 'balance' => $balance), '当前内容已经订阅过啦');
            }
        }
    }

    $needJinbi = $needChapters * intval($chapter_jb);
    $result = dycontent('jb', $bookId, $xid);
    if ($result === false) {
        app_api_fail(402, '金币不足或本书暂不可订阅', array(
            'balance' => $balance,
            'need_jinbi' => $needJinbi,
            'message' => '请先充值金币后再订阅'
        ));
    }

    $parts = explode('{697}', (string) $result);
    $fresh = $dsql->one("select jinbi,score from ay_member where ucode=$ucode limit 1", 1);
    app_api_ok(array(
        'already' => false,
        'book_id' => $bookId,
        'chapter_id' => $xid,
        'title' => isset($parts[1]) ? app_api_text($parts[1]) : app_api_text($book['title']),
        'jinbi_cost' => isset($parts[3]) ? intval($parts[3]) : $needJinbi,
        'score_cost' => isset($parts[2]) ? intval($parts[2]) : 0,
        'balance' => $fresh ? intval($fresh['jinbi']) : 0,
        'score_balance' => $fresh ? intval($fresh['score']) : 0,
        'time' => isset($parts[4]) ? $parts[4] : ''
    ), '订阅成功');
}

function app_api_pay_return()
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>支付结果</title></head>'
        . '<body style="margin:0;padding:48px 24px;font-family:-apple-system,BlinkMacSystemFont,\'PingFang SC\',sans-serif;background:#f7f8fa;text-align:center;color:#222">'
        . '<h2 style="font-size:20px;margin:0 0 12px">支付已完成</h2>'
        . '<p style="font-size:14px;color:#666;line-height:1.7;margin:0">请返回 App 查看充值结果。<br>若余额未更新，请稍等片刻后重试。</p>'
        . '</body></html>';
    exit;
}
