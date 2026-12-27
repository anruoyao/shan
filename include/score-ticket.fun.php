<?php

require_once __DIR__ . '/author-notice.fun.php';

/** A rolling upgrade without the inbox must not disable existing reader payments.
 * Once installed, the receipt is part of the same transaction as the immutable event. */
function sh_score_ticket_notify($dsql, $type, $bookId, $ucode, $requestId, $coins = 0, $authorUid = 0)
{
    $ready = sh_score_ticket_row($dsql, "select count(*) as total from information_schema.TABLES where TABLE_SCHEMA=database() and TABLE_NAME in ('ay_author_notice') and TABLE_TYPE='BASE TABLE' and ENGINE='InnoDB'");
    if (empty($ready['total'])) return;
    $prefix = $type === 'tip' ? 'tip' : 'vote';
    return sh_author_notice_reader($dsql, $type, (int)$bookId, (int)$ucode, "$prefix:$ucode:$requestId", $coins, $authorUid, true);
}

function sh_score_ticket_now($format)
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format($format);
}

function sh_score_ticket_costs()
{
    return array('recommend' => 10, 'urge' => 100, 'monthly' => 500);
}

function sh_score_ticket_cost_currencies()
{
    return array('recommend' => 'score', 'urge' => 'score', 'monthly' => 'coins');
}

function sh_score_ticket_row($dsql, $sql)
{
    $result = $dsql->query($sql, 'master');
    if (!$result || !method_exists($result, 'fetch_assoc')) {
        return null;
    }
    $row = $result->fetch_assoc();
    $result->free();
    return $row;
}

function sh_score_ticket_state($dsql, $ucode)
{
    sh_score_ticket_require_ready($dsql);
    $ucode = (int) $ucode;
    if ($ucode <= 0) {
        return array('score' => 0, 'coins' => 0, 'tickets' => array('recommend' => 0, 'urge' => 0, 'monthly' => 0), 'checked_in' => false);
    }
    $member = sh_score_ticket_row($dsql, "select score,jinbi from ay_member where ucode=$ucode limit 1");
    $ticket = sh_score_ticket_row($dsql, "select tickets_recommend,tickets_urge,tickets_monthly,checked_in_date from ay_score_ticket_member where ucode=$ucode limit 1");
    return array(
        'score' => $member ? (int) $member['score'] : 0,
        'coins' => $member ? (int) $member['jinbi'] : 0,
        'tickets' => array(
            'recommend' => $ticket ? (int) $ticket['tickets_recommend'] : 0,
            'urge' => $ticket ? (int) $ticket['tickets_urge'] : 0,
            'monthly' => $ticket ? (int) $ticket['tickets_monthly'] : 0
        ),
        'checked_in' => $ticket && $ticket['checked_in_date'] === sh_score_ticket_now('Y-m-d')
    );
}

function sh_score_ticket_book_counts($dsql, $bookId)
{
    $bookId = (int) $bookId;
    $count = array('recommend' => 0, 'urge' => 0, 'monthly' => 0);
    if ($bookId <= 0) {
        return $count;
    }
    $monthStart = sh_score_ticket_now('Y-m-01 00:00:00');
    $monthEnd = (new DateTimeImmutable(sh_score_ticket_now('Y-m-01 00:00:00'), new DateTimeZone('Asia/Shanghai')))->modify('+1 month')->format('Y-m-d H:i:s');
    $monthStart = addslashes($monthStart);
    $monthEnd = addslashes($monthEnd);
    $rows = $dsql->all("select ticket_type,
            sum(case when ticket_type='monthly' and created_at>='$monthStart' and created_at<'$monthEnd' then 1
                when ticket_type<>'monthly' then 1 else 0 end) as total
        from ay_score_ticket_event where book_id=$bookId and action='vote' group by ticket_type", 1);
    foreach ((array) $rows as $row) {
        if (isset($count[$row['ticket_type']])) {
            $count[$row['ticket_type']] = (int) $row['total'];
        }
    }
    return $count;
}

function sh_score_ticket_rank_rows($dsql, $type, $period, $limit = 50, $bookScope = '')
{
    $ticketTypes = array('vote' => 'recommend', 'urge' => 'urge', 'month' => 'monthly', 'tip' => 'tip');
    if (!isset($ticketTypes[$type]) || !sh_score_ticket_ready($dsql)) {
        return array();
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
    $end = $now->modify('tomorrow')->setTime(0, 0);
    $starts = array(
        'day' => $now->setTime(0, 0),
        'week' => $now->modify('monday this week')->setTime(0, 0),
        'month' => $now->modify('first day of this month')->setTime(0, 0)
    );
    $dateFilter = '';
    if ($period !== 'all') {
        $start = isset($starts[$period]) ? $starts[$period] : $starts['week'];
        $dateFilter = " and created_at>='" . $start->format('Y-m-d H:i:s') . "' and created_at<'" . $end->format('Y-m-d H:i:s') . "'";
    }
    $ticketType = $ticketTypes[$type];
    $source = "select book_id,count(*) as rank_metric from ay_score_ticket_event where action='vote' and ticket_type='$ticketType' $dateFilter group by book_id";
    if ($type === 'tip') {
        require_once __DIR__ . '/reader-tip.fun.php';
        if (!sh_reader_tip_ready($dsql)) return array();
        $source = "select book_id,sum(coins) as rank_metric from ay_reader_tip_event where 1=1 $dateFilter group by book_id";
    }
    $limit = max(1, min(100, (int) $limit));
    return $dsql->all("select b.*,v.rank_metric from ay_content b
        inner join ($source) v on v.book_id=b.id
        where b.status=1 $bookScope order by v.rank_metric desc,b.id desc limit $limit", 1);
}

function sh_score_ticket_wallet($dsql, $ucode)
{
    return sh_score_ticket_state($dsql, $ucode);
}

function sh_score_ticket_web_user($dsql)
{
    $ucode = isset($_SESSION['pboot_ucode']) ? (int) $_SESSION['pboot_ucode'] : 0;
    $memberId = isset($_SESSION['pboot_uid']) ? (int) $_SESSION['pboot_uid'] : 0;
    if ($ucode <= 0 || $memberId <= 0) {
        return null;
    }
    return sh_score_ticket_row($dsql, "select id,ucode from ay_member where id=$memberId and ucode=$ucode and status=1 limit 1");
}

function sh_score_ticket_ready($dsql)
{
    $row = sh_score_ticket_row($dsql, "select count(*) as total from information_schema.TABLES where TABLE_SCHEMA=database() and TABLE_NAME in ('ay_score_ticket_member','ay_score_ticket_event','ay_score_ticket_lock','ay_login_score_claim','ay_member') and TABLE_TYPE='BASE TABLE' and ENGINE='InnoDB'");
    return $row && (int) $row['total'] === 5;
}

function sh_score_ticket_web_fail($code, $msg, $data = null)
{
    if (!headers_sent()) {
        http_response_code((int) $code);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(array('code' => (int) $code, 'msg' => (string) $msg, 'data' => $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sh_score_ticket_require_ready($dsql, $web = false)
{
    if (!sh_score_ticket_ready($dsql)) {
        if ($web) {
            sh_score_ticket_web_fail(503, '奖励服务暂不可用');
        }
        app_api_fail(503, '奖励服务暂不可用');
    }
}

function sh_score_ticket_write_event($dsql, $ucode, $requestId, $action, $type, $bookId, $scoreDelta, $ticketDelta, $payloadHash, $coinDelta = 0)
{
    $created = sh_score_ticket_now('Y-m-d H:i:s');
    $coinColumn = $coinDelta ? ',coin_delta' : '';
    $coinValue = $coinDelta ? ',' . (int) $coinDelta : '';
    return $dsql->amd("insert into ay_score_ticket_event (ucode,request_id,action,payload_hash,ticket_type,book_id,score_delta,ticket_delta,created_at$coinColumn) values (" .
        (int) $ucode . ", '" . addslashes($requestId) . "', '" . addslashes($action) . "', '" . addslashes($payloadHash) . "', '" . addslashes($type) . "', " .
        (int) $bookId . ", " . (int) $scoreDelta . ", " . (int) $ticketDelta . ", '$created'$coinValue)", null, true);
}

function sh_score_ticket_begin($dsql)
{
    if (class_exists('\\core\\basic\\Config') && \core\basic\Config::get('database.transaction')) {
        return false;
    }
    if (method_exists($dsql, 'begin')) {
        $dsql->begin();
        return true;
    }
    return false;
}

function sh_score_ticket_commit($dsql, $started)
{
    if ($started && method_exists($dsql, 'commit')) {
        $dsql->commit();
    }
}

function sh_score_ticket_rollback($dsql, $started)
{
    $dsql->query('ROLLBACK', 'master');
    sh_score_ticket_commit($dsql, $started);
}

function sh_score_ticket_lock_member($dsql, $ucode)
{
    $ucode = (int) $ucode;
    $now = sh_score_ticket_now('Y-m-d H:i:s');
    $dsql->amd("insert into ay_score_ticket_lock (ucode,updated_at) values ($ucode,'$now') on duplicate key update updated_at=values(updated_at)");
    return sh_score_ticket_row($dsql, "select ucode from ay_score_ticket_lock where ucode=$ucode for update");
}

function sh_score_ticket_book_support($dsql, $bookId)
{
    $book = sh_score_ticket_ready($dsql) ? sh_score_ticket_book_counts($dsql, $bookId) : array();
    if ($bookId > 0) {
        $id = (int) $bookId;
        $legacy = sh_score_ticket_row($dsql, "select likes from ay_content where id=$id limit 1");
        $book['recommend'] = ($book['recommend'] ?? 0) + (int) ($legacy['likes'] ?? 0);
        require_once __DIR__ . '/reader-tip.fun.php';
        if (sh_reader_tip_ready($dsql)) {
            $book['tips'] = sh_reader_tip_book($dsql, $bookId);
        }
    }
    return $book;
}

function sh_score_ticket_result($dsql, $ucode, $bookId, $reward = null)
{
    return array(
        'wallet' => sh_score_ticket_wallet($dsql, $ucode),
        'book' => sh_score_ticket_book_support($dsql, $bookId),
        'costs' => sh_score_ticket_costs(),
        'cost_currencies' => sh_score_ticket_cost_currencies(),
        'reward' => $reward
    );
}

function sh_score_ticket_ok($data, $msg = 'ok', $web = false)
{
    if (!$web) {
        app_api_ok($data, $msg);
    }
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(array('code' => 1, 'msg' => (string) $msg, 'data' => $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sh_score_ticket_login_claim($dsql, $ucode, $memberId, $score)
{
    if (!sh_score_ticket_ready($dsql)) {
        return false;
    }
    $score = (int) $score;
    if ($score <= 0 || (int) $ucode <= 0) {
        return false;
    }
    $date = sh_score_ticket_now('Y-m-d');
    $created = sh_score_ticket_now('Y-m-d H:i:s');
    $transaction = sh_score_ticket_begin($dsql);
    sh_score_ticket_lock_member($dsql, $ucode);
    $inserted = $dsql->amd("insert ignore into ay_login_score_claim (ucode,claim_date,score,created_at) values (" . (int) $ucode . ",'$date',$score,'$created')");
    if ($inserted > 0) {
        if (!$dsql->amd("update ay_member set score=score+$score where id=" . (int) $memberId . " and ucode=" . (int) $ucode . " and status=1 limit 1")) {
            sh_score_ticket_rollback($dsql, $transaction);
            return false;
        }
    }
    sh_score_ticket_commit($dsql, $transaction);
    return $inserted > 0;
}

function sh_score_ticket_mutate($dsql, $user, $action, $type, $bookId, $requestId, $web = false, $currency = '')
{
    sh_score_ticket_require_ready($dsql, $web);
    if ($web && (!headers_sent())) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $ucode = (int) $user['ucode'];
    $memberId = (int) $user['id'];
    $costs = sh_score_ticket_costs();
    if (!in_array($action, array('checkin', 'exchange', 'vote'), true) ||
        ($action !== 'checkin' && !in_array($type, array('recommend', 'urge', 'monthly'), true)) ||
        (($action === 'exchange' || $action === 'vote') && !preg_match('/^[0-9a-f]{32}$/D', (string) $requestId)) ||
        ($action === 'vote' && (int) $bookId <= 0) || ($action === 'exchange' && (int) $bookId !== 0) || ($action === 'checkin' && (int) $bookId !== 0)) {
        if ($web) {
            sh_score_ticket_web_fail(400, '奖励参数有误');
        }
        app_api_fail(400, '奖励参数有误');
    }
    if ($action === 'vote' && !sh_score_ticket_row($dsql, "select id from ay_content where status=1 and id=" . (int) $bookId . ' limit 1')) {
        if ($web) {
            sh_score_ticket_web_fail(404, '作品不存在');
        }
        app_api_fail(404, '作品不存在');
    }
    $transaction = sh_score_ticket_begin($dsql);
    if (!sh_score_ticket_lock_member($dsql, $ucode)) {
        sh_score_ticket_rollback($dsql, $transaction);
        if ($web) {
            sh_score_ticket_web_fail(503, '奖励操作暂时失败，请重试');
        }
        app_api_fail(503, '奖励操作暂时失败，请重试');
    }
    $payloadHash = hash('sha256', json_encode(array($action, $type, (int) $bookId), JSON_UNESCAPED_SLASHES));
    $reward = null;
    $notice = null;
    if ($action === 'checkin') {
        $row = sh_score_ticket_row($dsql, "select checked_in_date from ay_score_ticket_member where ucode=$ucode limit 1 for update");
        if ($row && $row['checked_in_date'] === sh_score_ticket_now('Y-m-d')) {
            sh_score_ticket_commit($dsql, $transaction);
            $data = sh_score_ticket_result($dsql, $ucode, 0);
            if ($web) {
                sh_score_ticket_web_fail(409, '今日已签到', $data);
            }
            app_api_fail(409, '今日已签到', $data);
        }
        $dsql->amd("insert into ay_score_ticket_member (ucode,checked_in_date,updated_at) values ($ucode,'" . sh_score_ticket_now('Y-m-d') . "','" . sh_score_ticket_now('Y-m-d H:i:s') . "') on duplicate key update checked_in_date=values(checked_in_date),updated_at=values(updated_at)");
        if (!$dsql->amd("update ay_member set score=score+50 where id=$memberId and ucode=$ucode and status=1 limit 1")) {
            sh_score_ticket_rollback($dsql, $transaction);
            if ($web) {
                sh_score_ticket_web_fail(401, '请先登录');
            }
            app_api_fail(401, '请先登录');
        }
        $reward = array('action' => 'checkin', 'score' => 50);
    } else {
        $existing = sh_score_ticket_row($dsql, "select id,action,ticket_type,book_id,payload_hash from ay_score_ticket_event where ucode=$ucode and request_id='" . addslashes($requestId) . "' limit 1");
        if ($existing) {
            sh_score_ticket_commit($dsql, $transaction);
            if ($existing['action'] !== $action || $existing['ticket_type'] !== $type || (int) $existing['book_id'] !== (int) ($action === 'vote' ? $bookId : 0) || !hash_equals((string) $existing['payload_hash'], $payloadHash)) {
                if ($web) {
                    sh_score_ticket_web_fail(409, '请求编号已用于其他操作');
                }
                app_api_fail(409, '请求编号已用于其他操作');
            }
            sh_score_ticket_ok(sh_score_ticket_result($dsql, $ucode, $action === 'vote' ? $bookId : 0), '操作已处理', $web);
        }
        $column = 'tickets_' . $type;
        if ($action === 'exchange') {
            $cost = $costs[$type];
            $expectedCurrency = sh_score_ticket_cost_currencies()[$type];
            $usesCoins = $expectedCurrency === 'coins';
            // Require opt-in for coin spending; older points clients can still redeem other tickets.
            if ($currency !== $expectedCurrency && ($usesCoins || $currency !== '')) {
                sh_score_ticket_rollback($dsql, $transaction);
                $data = sh_score_ticket_result($dsql, $ucode, 0);
                $message = $usesCoins ? '月票兑换现需使用 500 金币，请更新页面或客户端后重试' : '兑换币种有误';
                if ($web) {
                    sh_score_ticket_web_fail(409, $message, $data);
                }
                app_api_fail(409, $message, $data);
            }
            $balance = $usesCoins ? 'jinbi' : 'score';
            try {
                $debited = $dsql->amd("update ay_member set $balance=$balance-$cost where id=$memberId and ucode=$ucode and status=1 and $balance>=$cost limit 1", null, true);
                if ($debited) {
                    $now = sh_score_ticket_now('Y-m-d H:i:s');
                    $credited = $dsql->amd("insert into ay_score_ticket_member (ucode,`$column`,updated_at) values ($ucode,1,'$now') on duplicate key update `$column`=`$column`+1,updated_at=values(updated_at)", null, true);
                    if (!$credited || !sh_score_ticket_write_event($dsql, $ucode, $requestId, 'exchange', $type, 0, $usesCoins ? 0 : -$cost, 1, $payloadHash, $usesCoins ? -$cost : 0)) {
                        throw new RuntimeException('Ticket exchange could not be recorded');
                    }
                }
            } catch (Throwable $error) {
                sh_score_ticket_rollback($dsql, $transaction);
                if ($web) {
                    sh_score_ticket_web_fail(503, '兑换暂时失败，请重试');
                }
                app_api_fail(503, '兑换暂时失败，请重试');
            }
            if (!$debited) {
                sh_score_ticket_rollback($dsql, $transaction);
                $data = sh_score_ticket_result($dsql, $ucode, 0);
                $message = $usesCoins ? '金币不足，请先充值' : '积分不足';
                if ($web) {
                    sh_score_ticket_web_fail(409, $message, $data);
                }
                app_api_fail(409, $message, $data);
            }
            $reward = array('action' => 'exchange', 'type' => $type, 'tickets' => 1, $expectedCurrency => -$cost);
        } else {
            $dsql->amd("insert into ay_score_ticket_member (ucode,updated_at) values ($ucode,'" . sh_score_ticket_now('Y-m-d H:i:s') . "') on duplicate key update updated_at=values(updated_at)");
            $inventory = sh_score_ticket_row($dsql, "select `$column` as quantity from ay_score_ticket_member where ucode=$ucode for update");
            if (!$inventory || (int) $inventory['quantity'] < 1) {
                sh_score_ticket_commit($dsql, $transaction);
                $data = sh_score_ticket_result($dsql, $ucode, $bookId);
                if ($web) {
                    sh_score_ticket_web_fail(409, '票券不足', $data);
                }
                app_api_fail(409, '票券不足', $data);
            }
            try {
                $consumed = $dsql->amd("update ay_score_ticket_member set `$column`=`$column`-1,updated_at='" . sh_score_ticket_now('Y-m-d H:i:s') . "' where ucode=$ucode and `$column`>0 limit 1", null, true);
                if (!$consumed || !sh_score_ticket_write_event($dsql, $ucode, $requestId, 'vote', $type, $bookId, 0, -1, $payloadHash)) {
                    throw new RuntimeException('Ticket vote could not be recorded');
                }
                $notice = sh_score_ticket_notify($dsql, $type, $bookId, $ucode, $requestId);
            } catch (Throwable $error) {
                sh_score_ticket_rollback($dsql, $transaction);
                if ($web) {
                    sh_score_ticket_web_fail(503, '投票暂时失败，请重试');
                }
                app_api_fail(503, '投票暂时失败，请重试');
            }
            $reward = array('action' => 'vote', 'type' => $type, 'tickets' => -1, 'book_id' => (int) $bookId);
        }
    }
    sh_score_ticket_commit($dsql, $transaction);
    $notice?->auditReader($dsql, $web);
    sh_score_ticket_ok(sh_score_ticket_result($dsql, $ucode, $action === 'vote' ? $bookId : 0, $reward), 'ok', $web);
}

function sh_score_ticket_handle_web($dsql)
{
    header('Cache-Control: private, no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(405);
        exit;
    }
    $method = app_api_method();
    if ($method === 'GET') {
        sh_score_ticket_require_ready($dsql, true);
        $bookId = 0;
        if (isset($_GET['book_id']) && $_GET['book_id'] !== '') {
            $bookId = filter_var($_GET['book_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 4294967295)));
            if ($bookId === false || !sh_score_ticket_row($dsql, "select id from ay_content where status=1 and id=" . (int) $bookId . ' limit 1')) {
                sh_score_ticket_web_fail(404, '作品不存在');
            }
        }
        $user = sh_score_ticket_web_user($dsql);
        $book = sh_score_ticket_book_support($dsql, $bookId);
        sh_score_ticket_ok(array('wallet' => $user ? sh_score_ticket_wallet($dsql, (int) $user['ucode']) : null, 'book' => $book, 'costs' => sh_score_ticket_costs(), 'cost_currencies' => sh_score_ticket_cost_currencies(), 'reward' => null), 'ok', true);
    }
    if ($method !== 'POST') {
        sh_score_ticket_web_fail(405, '请使用 GET 或 POST 请求');
    }
    if (($_SERVER['HTTP_X_SHBOOK_REWARDS'] ?? '') !== '1' || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        sh_score_ticket_web_fail(403, '请求来源有误');
    }
    sh_score_ticket_require_ready($dsql, true);
    $user = sh_score_ticket_web_user($dsql);
    if (!$user) {
        sh_score_ticket_web_fail(401, '请先登录');
    }
    $body = app_api_body();
    $bookId = filter_var($body['book_id'] ?? 0, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => 4294967295)));
    if ($bookId === false) {
        sh_score_ticket_web_fail(400, '奖励参数有误');
    }
    $action = isset($body['action']) && is_string($body['action']) ? $body['action'] : '';
    $type = isset($body['type']) && is_string($body['type']) ? $body['type'] : '';
    $requestId = isset($body['request_id']) && is_string($body['request_id']) ? $body['request_id'] : '';
    if ($action === 'tip') {
        require_once __DIR__ . '/reader-tip.fun.php';
        sh_reader_tip_mutate($dsql, $user, $bookId, $body['coins'] ?? null, $requestId, true);
    }
    $currency = isset($body['currency']) && is_string($body['currency']) ? $body['currency'] : '';
    sh_score_ticket_mutate($dsql, $user, $action, $type, $bookId, $requestId, true, $currency);
}
