<?php
/**
 * App API：充值、支付状态、章节/全本订阅。
 * 充值订单统一由 pay/epay 处理，使用现有金币账户。
 */
defined('IS_INDEX') || exit('Forbidden');

require_once ROOT_PATH . '/pay/epay/orders.php';

function app_api_pay_options()
{
    global $rmb2jinbi, $chapter_jb, $free_chapter, $ding_xxx, $vip_all;

    $user = app_api_current_user(false);
    $methods = epay_ready() ? array_values(epay_methods()) : array();
    app_api_ok(array(
        'methods' => $methods,
        'tiers' => epay_tiers(),
        // 会员卡购买暂未开放；pay_ka 配置后可通过后续版本追加
        'cards' => array(),
        'rmb_to_jinbi' => floatval($rmb2jinbi),
        'jinbi_to_score' => 0.0, // Deprecated; coin-to-score conversion is disabled.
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
    $user = app_api_current_user(true);
    app_api_require_post();

    $method = app_api_str('method', 'alipay');
    $channels = array('wechat' => 1, 'wxpay' => 1, '1' => 1, 'alipay' => 2, '2' => 2);
    if (!isset($channels[$method])) {
        app_api_fail(400, '该支付方式暂不可用');
    }
    try {
        $order = epay_create_order((int) $user['ucode'], app_api_input('amount'), $channels[$method]);
    } catch (DomainException $error) {
        app_api_fail($error->getCode() === 429 ? 429 : 400, $error->getMessage());
    } catch (Throwable $error) {
        error_log('易支付 App 下单失败，错误码：' . $error->getCode());
        app_api_fail(503, '暂时无法创建充值订单，请稍后重试');
    }

    $returnUrl = pcbase('all') . 'api/v1/index.php?r=pay/return';
    $payUrl = epay_gateway()->getPayLink(epay_payment_parameters($order, '金币充值', $returnUrl));
    app_api_ok(array(
        'ding' => $order['ding'],
        'amount' => $order['je'],
        'jinbi' => $order['jb'],
        'method' => $order['lx'] === 1 ? 'wechat' : 'alipay',
        'pay_url' => $payUrl
    ), '订单创建成功');
}

function app_api_pay_status()
{
    $user = app_api_current_user(true);
    $ding = app_api_str('ding');
    if (!epay_order_number($ding)) {
        app_api_fail(400, '订单号无效');
    }
    $uid = (int) $user['ucode'];
    try {
        $order = epay_order($ding, $uid);
        if ($order) {
            $status = epay_check_order($order);
            $member = epay_sql(epay_db(), "SELECT jinbi,score FROM ay_member WHERE ucode=$uid LIMIT 1")->fetch_assoc();
        }
    } catch (Throwable $error) {
        error_log('易支付 App 查单失败，错误码：' . $error->getCode());
        app_api_fail(503, '暂时无法确认订单，请稍后重试');
    }
    if (!$order) {
        app_api_fail(404, '订单不存在');
    }
    app_api_ok(array(
        'ding' => $ding,
        'paid' => $status === 'paid',
        'status' => $status,
        'amount' => $order['je'],
        'jinbi' => (int) $order['jb'],
        'balance' => (int) ($member['jinbi'] ?? 0),
        'score' => (int) ($member['score'] ?? 0)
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
        . '<h2 style="font-size:20px;margin:0 0 12px">等待确认支付结果</h2>'
        . '<p style="font-size:14px;color:#666;line-height:1.7;margin:0">请返回 App 查看订单状态。<br>金币到账后，余额会更新。</p>'
        . '</body></html>';
    exit;
}
