<?php

function gf_tips_period_window($period, $now = null)
{
    if (!is_string($period) || !preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/', $period)) {
        throw new InvalidArgumentException('月份格式必须为 YYYY-MM。');
    }
    $timezone = new DateTimeZone('Asia/Shanghai');
    $now = $now === null ? new DateTimeImmutable('now', $timezone) : $now->setTimezone($timezone);
    $start = new DateTimeImmutable($period . '-01 00:00:00', $timezone);
    $end = $start->modify('+1 month');
    if ($end > $now->modify('first day of this month')->setTime(0, 0, 0)) {
        throw new InvalidArgumentException('仅可生成上海时区已结束月份的结算单。');
    }
    return array('start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s'));
}

function gf_tips_author_data($dsql, $uid, $bookId = 0)
{
    $data = array('available' => false, 'rows' => array(), 'total_fen' => 0,
        'pending_fen' => 0, 'paid_fen' => 0, 'this_month_fen' => 0, 'last_month_fen' => 0,
        'book_id' => intval($bookId));
    $uid = intval($uid);
    if ($uid <= 0 || !is_object($dsql) || !method_exists($dsql, 'one')) {
        return $data;
    }
    if (!$dsql->one("SHOW TABLES LIKE 'ay_reader_tip_event'", 1)) {
        return $data;
    }
    $hasStatements = !empty($dsql->one("SHOW TABLES LIKE 'ay_tip_settlement'", 1));
    $data['available'] = true;
    $where = 'author_uid=' . $uid;
    if ($data['book_id']) {
        $where .= ' AND book_id=' . $data['book_id'];
    }
    $accruals = $dsql->all("SELECT DATE_FORMAT(created_at,'%Y-%m') AS period,SUM(author_fen) AS amount_fen FROM ay_reader_tip_event WHERE $where GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY period DESC", 1);
    $statements = $hasStatements ? $dsql->all("SELECT period,amount_fen,status,paid_at FROM ay_tip_settlement WHERE author_uid=$uid ORDER BY period DESC", 1) : array();
    $byPeriod = array();
    foreach ((array) $statements as $statement) {
        $byPeriod[$statement['period']] = $statement;
        // Statements are author-wide, so their amounts do not belong to a single-book total.
        if (!$data['book_id'] && in_array($statement['status'], array('pending', 'paid'), true)) {
            $data[$statement['status'] . '_fen'] += intval($statement['amount_fen']);
        }
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
    $current = $now->format('Y-m');
    $previous = $now->modify('first day of this month')->modify('-1 month')->format('Y-m');
    $rows = array();
    foreach ((array) $accruals as $accrual) {
        $period = $accrual['period'];
        $amount = intval($accrual['amount_fen']);
        $data['total_fen'] += $amount;
        if ($period === $current) {
            $data['this_month_fen'] = $amount;
        }
        if ($period === $previous) {
            $data['last_month_fen'] = $amount;
        }
        $rows[$period] = array('period' => $period, 'accrued_fen' => $amount);
    }
    if (!$data['book_id']) {
        foreach ($byPeriod as $period => $statement) {
            if (!isset($rows[$period])) {
                $rows[$period] = array('period' => $period, 'accrued_fen' => 0);
            }
        }
    }
    krsort($rows);
    foreach ($rows as $period => $row) {
        $statement = isset($byPeriod[$period]) ? $byPeriod[$period] : null;
        $row['status'] = $statement ? $statement['status'] : ($period >= $current ? 'accruing' : 'unstatemented');
        $row['statement_fen'] = $statement ? intval($statement['amount_fen']) : null;
        $row['paid_at'] = $statement ? $statement['paid_at'] : null;
        $data['rows'][] = $row;
    }
    return $data;
}

function gf_tips_money($fen)
{
    return number_format(intval($fen) / 100, 2, '.', '');
}

function gf_tips_author_html($data)
{
    if (empty($data['available'])) {
        return '';
    }
    $escape = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
    $html = '<section class="aw-card aw-section"><div class="aw-card__head"><h2 class="aw-card__title">打赏收入</h2></div><div style="padding:16px">';
    $html .= '<p>累计打赏分成 ¥' . gf_tips_money($data['total_fen']) . '，本月 ¥' . gf_tips_money($data['this_month_fen']) . '，上月 ¥' . gf_tips_money($data['last_month_fen']) . '。</p>';
    if (empty($data['book_id'])) {
        $html .= '<p>打赏结算单待支付 ¥' . gf_tips_money($data['pending_fen']) . '，已支付 ¥' . gf_tips_money($data['paid_fen']) . '。</p>';
    } else {
        $html .= '<p>收入为本书分成。结算单按作者整月汇总，下表结算单金额及状态对应作者当月全部作品。</p>';
    }
    $html .= '<p>打赏按交易时金币兑人民币比例折算，作者获得 80%，分成金额以交易记录的分为单位累计。打赏收入单独列示，上方稿费汇总按原稿费单统计。已结束月份生成待支付结算单，已支付状态以财务记录为准。</p>';
    if (empty($data['rows'])) {
        return $html . '<p>暂无打赏记录。</p></div></section>';
    }
    $html .= '<div style="overflow-x:auto"><table class="aw-table"><thead><tr><th>月份</th><th>实际累计分成</th><th>结算单金额</th><th>状态</th><th>支付时间</th></tr></thead><tbody>';
    $labels = array('pending' => '待支付', 'paid' => '已支付', 'accruing' => '进行中', 'unstatemented' => '待生成结算单');
    foreach ($data['rows'] as $row) {
        $status = isset($labels[$row['status']]) ? $labels[$row['status']] : '状态待核实';
        $html .= '<tr><td>' . $escape($row['period']) . '</td><td>¥' . gf_tips_money($row['accrued_fen']) . '</td><td>' . ($row['statement_fen'] === null ? '—' : '¥' . gf_tips_money($row['statement_fen'])) . '</td><td>' . $status . '</td><td>' . $escape($row['paid_at'] ?: '—') . '</td></tr>';
    }
    return $html . '</tbody></table></div></div></section>';
}

function gf_tips_mark_paid($db, $period, $authorUid, $amountFen)
{
    gf_tips_period_window($period);
    $authorUid = filter_var($authorUid, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 4294967295)));
    $amountFen = filter_var($amountFen, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    if ($authorUid === false || $amountFen === false) {
        throw new InvalidArgumentException('作者编号或付款金额无效。');
    }
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
    $where = "author_uid=$authorUid AND period='$period' AND amount_fen=$amountFen";
    $db->query("UPDATE ay_tip_settlement SET status='paid',paid_at='$now' WHERE $where AND status='pending'");
    $statement = $db->query("SELECT status,paid_at FROM ay_tip_settlement WHERE $where")->fetch_assoc();
    if (!$statement || $statement['status'] !== 'paid') {
        throw new InvalidArgumentException('找不到金额一致的结算单。');
    }
    return array('period' => $period, 'author_uid' => $authorUid, 'amount_fen' => $amountFen, 'status' => 'paid', 'paid_at' => $statement['paid_at']);
}

// The CLI uses mysqli. Keeping this entry point independent of site bootstrap avoids web-side effects.
function gf_tips_settle($db, $period, $apply = false, $now = null)
{
    $window = gf_tips_period_window($period, $now);
    $lockName = 'shbook-tip-settlement-' . $period;
    $locked = false;
    $transaction = false;
    try {
        if ($apply) {
            $engine = $db->query("SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ay_reader_tip_event','ay_tip_settlement') AND ENGINE='InnoDB'")->fetch_assoc();
            if (intval($engine['total']) !== 2) {
                throw new RuntimeException('打赏流水及结算表必须使用 InnoDB。');
            }
            $lock = $db->query("SELECT GET_LOCK('$lockName',10) AS acquired")->fetch_assoc();
            if (intval($lock['acquired']) !== 1) {
                throw new RuntimeException('该月份正在生成结算单，请稍后重试。');
            }
            $locked = true;
            $db->begin_transaction();
            $transaction = true;
            // A duplicate preserves every historical statement field, including pending amounts.
            $db->query("INSERT INTO ay_tip_settlement (author_uid,period,amount_fen,status,created_at) SELECT author_uid,'$period',SUM(author_fen),'pending',CONVERT_TZ(UTC_TIMESTAMP(),'+00:00','+08:00') FROM ay_reader_tip_event WHERE created_at>='{$window['start']}' AND created_at<'{$window['end']}' GROUP BY author_uid HAVING SUM(author_fen)>0 ON DUPLICATE KEY UPDATE id=ay_tip_settlement.id");
        }
        $result = $db->query("SELECT e.author_uid,e.amount_fen AS accrued_fen,s.amount_fen AS statement_fen,s.status FROM (SELECT author_uid,SUM(author_fen) AS amount_fen FROM ay_reader_tip_event WHERE created_at>='{$window['start']}' AND created_at<'{$window['end']}' GROUP BY author_uid) e LEFT JOIN ay_tip_settlement s ON s.author_uid=e.author_uid AND s.period='$period' ORDER BY e.author_uid");
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = array('author_uid' => intval($row['author_uid']), 'accrued_fen' => intval($row['accrued_fen']),
                'statement_fen' => $row['statement_fen'] === null ? null : intval($row['statement_fen']), 'status' => $row['status']);
        }
        if ($transaction) {
            $db->commit();
            $transaction = false;
        }
        return array('period' => $period, 'mode' => $apply ? 'apply' : 'dry-run', 'rows' => $rows);
    } catch (Throwable $exception) {
        if ($transaction) {
            $db->rollback();
        }
        throw $exception;
    } finally {
        if ($locked) {
            $db->query("SELECT RELEASE_LOCK('$lockName')");
        }
    }
}
