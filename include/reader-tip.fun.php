<?php

require_once __DIR__ . '/score-ticket.fun.php';

function sh_reader_tip_ready($dsql)
{
    $row = sh_score_ticket_row($dsql, "select count(*) as total from information_schema.TABLES where TABLE_SCHEMA=database() and TABLE_NAME in ('ay_member','ay_score_ticket_lock','ay_reader_tip_event','ay_tip_settlement') and TABLE_TYPE='BASE TABLE' and ENGINE='InnoDB'");
    return $row && (int) $row['total'] === 4;
}

function sh_reader_tip_fail($code, $message, $web)
{
    if ($web) {
        sh_score_ticket_web_fail($code, $message);
    }
    app_api_fail($code, $message);
}

function sh_reader_tip_amounts($coins, $rate)
{
    // Six decimal places match the immutable rate snapshot in the ledger.
    if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0 || (float) $rate > 1000000) {
        throw new InvalidArgumentException('金币兑换比例无效');
    }
    $rateUnits = (int) round((float) $rate * 1000000);
    if ($rateUnits < 1 || $coins < 1 || $coins > 1000000) {
        throw new InvalidArgumentException('打赏金额有误');
    }
    $gross = intdiv($coins * 100000000 + intdiv($rateUnits, 2), $rateUnits);
    $author = intdiv($coins * 80000000 + intdiv($rateUnits, 2), $rateUnits);
    return array('gross_fen' => $gross, 'author_fen' => $author, 'coin_rate' => number_format($rateUnits / 1000000, 6, '.', ''));
}

function sh_reader_tip_mutate($dsql, $user, $bookId, $coins, $requestId, $web = false)
{
    global $rmb2jinbi;
    if (!sh_reader_tip_ready($dsql) || !sh_score_ticket_ready($dsql)) {
        sh_reader_tip_fail(503, '打赏服务暂不可用', $web);
    }
    $bookId = filter_var($bookId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 4294967295)));
    $coins = filter_var($coins, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 1000000)));
    if ($bookId === false || $coins === false || !is_string($requestId) || !preg_match('/^[0-9a-f]{32}$/D', $requestId)) {
        sh_reader_tip_fail(400, '打赏参数有误', $web);
    }
    $ucode = (int) $user['ucode'];
    $memberId = (int) $user['id'];
    $hash = hash('sha256', json_encode(array('tip', $bookId, $coins)));
    $transaction = sh_score_ticket_begin($dsql);
    if (!sh_score_ticket_lock_member($dsql, $ucode)) {
        sh_score_ticket_rollback($dsql, $transaction);
        sh_reader_tip_fail(503, '打赏暂时失败，请重试', $web);
    }
    $existing = sh_score_ticket_row($dsql, "select payload_hash,coins,author_fen from ay_reader_tip_event where ucode=$ucode and request_id='$requestId' limit 1");
    if ($existing) {
        sh_score_ticket_commit($dsql, $transaction);
        if (!hash_equals($existing['payload_hash'], $hash)) {
            sh_reader_tip_fail(409, '请求编号已用于其他打赏', $web);
        }
        sh_score_ticket_ok(sh_score_ticket_result($dsql, $ucode, $bookId), '打赏已处理', $web);
    }
    $book = sh_score_ticket_row($dsql, "select b.id,b.uid from ay_content b inner join ay_member a on a.ucode=b.uid and a.status=1 where b.id=$bookId and b.status=1 and b.uid>4 limit 1");
    if (!$book || (int) $book['uid'] === $ucode) {
        sh_score_ticket_rollback($dsql, $transaction);
        sh_reader_tip_fail(409, '当前作品无法接受此笔打赏', $web);
    }
    try {
        $amounts = sh_reader_tip_amounts($coins, $rmb2jinbi);
    } catch (InvalidArgumentException $error) {
        sh_score_ticket_rollback($dsql, $transaction);
        sh_reader_tip_fail(503, '金币兑换配置有误', $web);
    }
    $authorUid = (int) $book['uid'];
    $created = sh_score_ticket_now('Y-m-d H:i:s');
    $rate = $amounts['coin_rate'];
    $gross = $amounts['gross_fen'];
    $author = $amounts['author_fen'];
    try {
        $debited = $dsql->amd("update ay_member set jinbi=jinbi-$coins where id=$memberId and ucode=$ucode and status=1 and jinbi>=$coins limit 1");
        $recorded = $debited && $dsql->amd("insert into ay_reader_tip_event (ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at) values ($ucode,'$requestId','$hash',$bookId,$authorUid,$coins,'$rate',$gross,$author,'$created')");
        if ($recorded) $notice = sh_score_ticket_notify($dsql, 'tip', $bookId, $ucode, $requestId, $coins, $authorUid);
    } catch (Throwable $error) {
        sh_score_ticket_rollback($dsql, $transaction);
        sh_reader_tip_fail(503, '打赏暂时失败，请重试', $web);
    }
    if (!$recorded) {
        sh_score_ticket_rollback($dsql, $transaction);
        if (!$debited) {
            sh_reader_tip_fail(409, '金币不足，请先充值', $web);
        }
        sh_reader_tip_fail(503, '打赏暂时失败，请重试', $web);
    }
    sh_score_ticket_commit($dsql, $transaction);
    $notice?->auditReader($dsql, $web);
    sh_score_ticket_ok(sh_score_ticket_result($dsql, $ucode, $bookId, array('action' => 'tip', 'coins' => $coins)), '打赏成功', $web);
}

function sh_reader_support_stats($dsql, $bookId)
{
    $bookId = (int) $bookId;
    $stats = array();
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
    $today = $now->setTime(0, 0);
    $windows = array(
        'today' => array($today, $today->modify('+1 day')),
        'yesterday' => array($today->modify('-1 day'), $today),
        'month' => array($today->modify('first day of this month'), $today->modify('first day of next month'))
    );
    $columns = array('count(*) as total');
    foreach ($windows as $key => $window) {
        $start = $window[0]->format('Y-m-d H:i:s');
        $end = $window[1]->format('Y-m-d H:i:s');
        $columns[] = "sum(case when created_at>='$start' and created_at<'$end' then 1 else 0 end) as $key";
    }
    if (sh_score_ticket_ready($dsql)) {
        foreach (array('recommend', 'urge', 'monthly') as $type) {
            $stats[$type] = array('total' => 0, 'today' => 0, 'yesterday' => 0, 'month' => 0);
        }
        $rows = $dsql->all('select ticket_type,' . implode(',', $columns) . " from ay_score_ticket_event where book_id=$bookId and action='vote' group by ticket_type", 1);
        foreach ((array) $rows as $row) {
            if (isset($stats[$row['ticket_type']])) {
                foreach ($stats[$row['ticket_type']] as $key => $value) $stats[$row['ticket_type']][$key] = (int) $row[$key];
            }
        }
    }
    if (sh_reader_tip_ready($dsql)) {
        $columns = array('coalesce(sum(coins),0) as total');
        foreach ($windows as $key => $window) {
            $start = $window[0]->format('Y-m-d H:i:s');
            $end = $window[1]->format('Y-m-d H:i:s');
            $columns[] = "coalesce(sum(case when created_at>='$start' and created_at<'$end' then coins else 0 end),0) as $key";
        }
        $row = sh_score_ticket_row($dsql, 'select ' . implode(',', $columns) . " from ay_reader_tip_event where book_id=$bookId");
        $stats['tip'] = array_map('intval', $row);
    }
    return $stats;
}

function sh_reader_tip_book($dsql, $bookId)
{
    $bookId = (int) $bookId;
    $total = sh_score_ticket_row($dsql, "select coalesce(sum(coins),0) as coins from ay_reader_tip_event where book_id=$bookId");
    $fans = $dsql->all("select sum(t.coins) as coins,m.nickname from ay_reader_tip_event t inner join ay_member m on m.ucode=t.ucode and m.status=1 where t.book_id=$bookId group by t.ucode,m.nickname order by coins desc,t.ucode asc limit 10", 1);
    return array('coins' => (int) $total['coins'], 'fans' => (array) $fans);
}
