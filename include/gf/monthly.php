<?php

function gf_monthly_valid_period($period)
{
    return is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : false;
}

function gf_monthly_previous_period()
{
    $timezone = new DateTimeZone('Asia/Shanghai');
    $monthStart = (new DateTimeImmutable('now', $timezone))->modify('first day of this month')->setTime(0, 0, 0);
    return $monthStart->modify('-1 month')->format('Y-m');
}

function gf_monthly_period_window($period)
{
    $period = gf_monthly_valid_period($period);
    if (!$period) {
        return false;
    }
    $timezone = new DateTimeZone('Asia/Shanghai');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $period . '-01', $timezone);
    if (!$start) {
        return false;
    }
    return array(
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $start->modify('+1 month')->format('Y-m-d H:i:s')
    );
}

function gf_monthly_tables_ready($dsql)
{
    if (!function_exists('author_fee_monthly_tables_available')) {
        require_once dirname(__DIR__) . '/author-points.fun.php';
    }
    if (function_exists('author_fee_monthly_tables_available')) {
        return author_fee_monthly_tables_available($dsql);
    }
    $eventTable = $dsql->one("SHOW TABLES LIKE 'ay_gf_subscription_event'", 1);
    $statTable = $dsql->one("SHOW TABLES LIKE 'ay_gf_monthly_stat'", 1);
    return !empty($eventTable) && !empty($statTable);
}

function gf_monthly_record_subscription($dsql, $buyIdx, $bookId, $authorUid, $coinAmount, $coinRate, $createTime, $buyerUid = 0)
{
    static $eventTableReady = null;
    if ($eventTableReady === null) {
        $eventTableReady = (bool) $dsql->query("SHOW TABLES LIKE 'ay_gf_subscription_event'", 'master', null, true)->fetch_assoc();
    }
    $buyIdx = intval($buyIdx);
    $bookId = intval($bookId);
    $authorUid = intval($authorUid);
    $coinAmount = intval($coinAmount);
    $coinRate = floatval($coinRate);
    $buyerUid = intval($buyerUid);
    // 排除已核实的渠道账号（书临互动 uid=3386）
    if (!$eventTableReady || !$buyIdx || !$bookId || !$authorUid || $coinAmount <= 0 || $coinRate <= 0 || $buyerUid == 3386) {
        return false;
    }
    $rateSql = number_format($coinRate, 6, '.', '');
    $grossRmb = number_format($coinAmount / $coinRate, 8, '.', '');
    $createTime = escape_string($createTime);
    return $dsql->amd("INSERT IGNORE INTO ay_gf_subscription_event (buy_idx,book_id,author_uid,coin_amount,coin_rate,gross_rmb,create_time) VALUES ($buyIdx,$bookId,$authorUid,$coinAmount,'$rateSql','$grossRmb','$createTime')", null, true);
}

function gf_monthly_channel_fields($dsql)
{
    $fields = array();
    for ($channelId = 1; $channelId <= 5; $channelId++) {
        $field = 'sq_' . $channelId;
        if ($dsql->one("SHOW FIELDS FROM ay_content WHERE Field='$field'", 1)) {
            $fields[] = $field;
        }
    }
    return $fields;
}

function gf_monthly_channel_enabled($book, $fields)
{
    foreach ($fields as $field) {
        if (isset($book[$field]) && intval($book[$field]) === 1) {
            return true;
        }
    }
    return false;
}

function gf_monthly_backfill_legacy($dsql, $window, $coinRate, $bookId = 0)
{
    $coinRate = floatval($coinRate);
    if (!is_finite($coinRate) || $coinRate < 0.000001 || $coinRate >= 100000000) {
        throw new InvalidArgumentException('金币兑人民币比例未配置，无法统计订阅收入。');
    }
    $rateSql = number_format($coinRate, 6, '.', '');
    $start = escape_string($window['start']);
    $end = escape_string($window['end']);
    $bookSql = $bookId ? ' AND b.id=' . intval($bookId) : '';
    // 排除已核实的渠道账号（书临互动 uid=3386），渠道采购额走 qd 而非本站订阅 dy
    return $dsql->amd("INSERT IGNORE INTO ay_gf_subscription_event (buy_idx,book_id,author_uid,coin_amount,coin_rate,gross_rmb,create_time) SELECT b.idx,b.id,c.uid,b.jz,'$rateSql',CAST(b.jz AS DECIMAL(28,8))/CAST('$rateSql' AS DECIMAL(14,6)),b.create_time FROM ay_member_buy b INNER JOIN ay_content c ON c.id=b.id WHERE b.lx=1 AND b.uid!=3386 AND b.jz>0 AND b.create_time>='$start' AND b.create_time<'$end' AND c.uid>4$bookSql", null, true);
}

function gf_monthly_generate($dsql, $period, $coinRate, $bookId = 0)
{
    $period = gf_monthly_valid_period($period);
    $bookId = intval($bookId);
    $coinRate = floatval($coinRate);
    if (!$period || !is_finite($coinRate) || $coinRate < 0.000001 || $coinRate >= 100000000) {
        throw new InvalidArgumentException('统计月份或金币兑人民币比例无效。');
    }
    if (!gf_monthly_tables_ready($dsql)) {
        throw new RuntimeException('请先执行 sql/20261129_gf_monthly.sql。');
    }
    if (!$dsql->one("SHOW TABLES LIKE 'ay_reader_tip_event'", 1) || !$dsql->one("SHOW TABLES LIKE 'ay_score_ticket_event'", 1)) {
        throw new RuntimeException('缺少打赏或月票流水表，不能生成完整的本站稿费统计。');
    }
    $window = gf_monthly_period_window($period);
    gf_monthly_backfill_legacy($dsql, $window, $coinRate, $bookId);
    $start = $window['start'];
    $end = $window['end'];
    $fields = gf_monthly_channel_fields($dsql);
    $bookFilter = $bookId ? ' AND book_id=' . $bookId : '';
    $contentFilter = $bookId ? ' AND c.id=' . $bookId : '';
    $channelExpr = $fields ? '(c.' . implode('=1 OR c.', $fields) . '=1)' : '0';

    // Vote events represent one cast vote each and lack author snapshots. Unlike subscriptions
    // and tips, they can only be attributed to the book's current owner.
    $sources = "SELECT book_id,author_uid,SUM(gross_rmb) AS subscription_rmb,0 AS tip_fen,0 AS votes
        FROM ay_gf_subscription_event e
        WHERE author_uid>4 AND create_time>='$start' AND create_time<'$end'$bookFilter
          AND NOT EXISTS (SELECT 1 FROM ay_member_buy b WHERE b.idx=e.buy_idx AND b.uid=3386)
        GROUP BY book_id,author_uid
        UNION ALL
        SELECT book_id,author_uid,0,SUM(gross_fen),0 FROM ay_reader_tip_event
        WHERE author_uid>4 AND created_at>='$start' AND created_at<'$end'$bookFilter
        GROUP BY book_id,author_uid
        UNION ALL
        SELECT c.id,c.uid,0,0,COUNT(*) FROM ay_score_ticket_event v JOIN ay_content c ON c.id=v.book_id
        WHERE c.uid>4 AND v.action='vote' AND v.ticket_type='monthly'
          AND v.created_at>='$start' AND v.created_at<'$end'$contentFilter
        GROUP BY c.id,c.uid
        UNION ALL
        SELECT c.id,c.uid,0,0,0 FROM ay_content c
        WHERE c.uid>4$contentFilter AND " . ($bookId ? '1' : $channelExpr) . "
        UNION ALL
        SELECT book_id,author_uid,0,0,0 FROM ay_gf_monthly_stat
        WHERE period='$period'$bookFilter";

    // Round only the combined fee, after applying both shares to their gross amounts.
    // Use the writer connection so recently backfilled subscriptions are visible.
    $result = $dsql->query("SELECT r.book_id,r.author_uid,SUM(r.subscription_rmb) AS gross_rmb,
        ROUND(SUM(r.subscription_rmb)*80 + SUM(r.tip_fen)*0.8) + SUM(r.votes)*400 AS calculated_fen,
        MAX(COALESCE($channelExpr,0)) AS channel_enabled
        FROM ($sources) r LEFT JOIN ay_content c ON c.id=r.book_id AND c.uid=r.author_uid
        GROUP BY r.book_id,r.author_uid", 'master');
    $rows = $result instanceof PDOStatement ? $result->fetchAll(PDO::FETCH_ASSOC) : $result->fetch_all(MYSQLI_ASSOC);
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
    foreach ($rows as $row) {
        $rowBookId = intval($row['book_id']);
        $authorUid = intval($row['author_uid']);
        $grossRmb = $row['gross_rmb']; // SQL DECIMAL; retain its scale without converting to float.
        $dyFen = intval($row['calculated_fen']);
        $channelEnabled = intval($row['channel_enabled']);
        $qdFen = $channelEnabled ? 'NULL' : '0';
        $dsql->amd("INSERT INTO ay_gf_monthly_stat (period,book_id,author_uid,gross_rmb,dy_calculated_fen,dy_fen,channel_enabled,qd_fen,formula_version,updated_by,created_at,update_time)
            VALUES ('$period',$rowBookId,$authorUid,'$grossRmb',$dyFen,$dyFen,$channelEnabled,$qdFen,'site-revenue-v2','monthly-job','$now','$now')
            ON DUPLICATE KEY UPDATE gross_rmb=VALUES(gross_rmb),dy_calculated_fen=VALUES(dy_calculated_fen),
                dy_fen=IF(dy_manual=0,VALUES(dy_fen),dy_fen),channel_enabled=VALUES(channel_enabled),
                qd_fen=IF(qd_manual=1,qd_fen,IF(VALUES(channel_enabled)=1,NULL,0)),formula_version=VALUES(formula_version),
                updated_by=IF(dy_manual=1 OR qd_manual=1,updated_by,VALUES(updated_by)),update_time=VALUES(update_time)", null, true);
    }
    return count($rows);
}

function gf_monthly_get_stat($dsql, $bookId, $period)
{
    $bookId = intval($bookId);
    $period = gf_monthly_valid_period($period);
    if (!$bookId || !$period) {
        return array();
    }
    $book = $dsql->one("SELECT uid FROM ay_content WHERE id=$bookId LIMIT 1", 1);
    if (!$book) {
        return array();
    }
    $authorUid = intval($book['uid']);
    return $dsql->one("SELECT * FROM ay_gf_monthly_stat WHERE book_id=$bookId AND author_uid=$authorUid AND period='$period' LIMIT 1", 1);
}

function gf_monthly_parse_money_fen($value)
{
    if (is_array($value) || is_object($value)) {
        return false;
    }
    $value = trim((string) $value);
    if ($value === '' || !preg_match('/^(\d{1,10}|\d{1,3}(,\d{3})+)(\.\d{1,2})?$/', $value)) {
        return false;
    }
    $integerPart = explode('.', $value, 2)[0];
    if (strlen(str_replace(',', '', $integerPart)) > 10) {
        return false;
    }
    $value = str_replace(',', '', $value);
    return (int) round((float) $value * 100, 0, PHP_ROUND_HALF_UP);
}

function gf_monthly_save_stat($dsql, $bookId, $period, $dyFen, $qdFen, $updatedBy)
{
    $bookId = intval($bookId);
    $period = gf_monthly_valid_period($period);
    $dyFen = intval($dyFen);
    if (!$bookId || !$period || $dyFen < 0) {
        throw new InvalidArgumentException('统计数据无效。');
    }
    $stat = gf_monthly_get_stat($dsql, $bookId, $period);
    if (empty($stat['idx'])) {
        throw new RuntimeException('该月份尚未生成统计记录，请先重新统计。');
    }
    $fields = gf_monthly_channel_fields($dsql);
    $book = $dsql->one('SELECT id,uid' . ($fields ? ',' . implode(',', $fields) : '') . " FROM ay_content WHERE id=$bookId LIMIT 1", 1);
    if (!$book) {
        throw new RuntimeException('作品不存在，无法修改统计数据。');
    }
    $channelEnabled = gf_monthly_channel_enabled($book, $fields);
    if (!$channelEnabled) {
        if (!empty($stat['qd_manual'])) {
            $qdUpdate = '';
        } else {
            $qdUpdate = 'qd_fen=0,qd_manual=0,';
        }
    } elseif ($qdFen === null) {
        $qdSql = 'NULL';
        $qdManual = 0;
        $qdUpdate = "qd_fen=$qdSql,qd_manual=$qdManual,";
    } else {
        $qdFen = intval($qdFen);
        if ($qdFen < 0) {
            throw new InvalidArgumentException('渠道账单金额不能为负数。');
        }
        $qdSql = (string) $qdFen;
        $qdManual = 1;
        $qdUpdate = "qd_fen=$qdSql,qd_manual=$qdManual,";
    }
    $updatedBy = escape_string(substr((string) $updatedBy, 0, 100));
    $idx = intval($stat['idx']);
    $dsql->amd("UPDATE ay_gf_monthly_stat SET dy_fen=$dyFen,dy_manual=1,{$qdUpdate}channel_enabled=" . ($channelEnabled ? 1 : 0) . ",updated_by='$updatedBy',update_time='" . escape_string(date('Y-m-d H:i:s')) . "' WHERE idx=$idx AND book_id=$bookId AND period='$period' LIMIT 1");
    return true;
}

function gf_monthly_reset_dy($dsql, $bookId, $period, $updatedBy)
{
    $bookId = intval($bookId);
    $period = gf_monthly_valid_period($period);
    if (!$bookId || !$period) {
        throw new InvalidArgumentException('统计数据无效。');
    }
    $stat = gf_monthly_get_stat($dsql, $bookId, $period);
    if (empty($stat['idx'])) {
        throw new RuntimeException('该月份尚未生成统计记录，请先重新统计。');
    }
    $idx = intval($stat['idx']);
    $updatedBy = escape_string(substr((string) $updatedBy, 0, 100));
    $dsql->amd("UPDATE ay_gf_monthly_stat SET dy_fen=dy_calculated_fen,dy_manual=0,updated_by='$updatedBy',update_time='" . escape_string(date('Y-m-d H:i:s')) . "' WHERE idx=$idx AND book_id=$bookId AND period='$period' LIMIT 1");
}

/**
 * 只保存渠道账单，不改动订阅统计与 dy_manual。
 * 单独拆出，避免“填渠道金额”把订阅值顺带标记成人工修改。
 */
function gf_monthly_save_qd($dsql, $bookId, $period, $qdFen, $updatedBy)
{
    $bookId = intval($bookId);
    $period = gf_monthly_valid_period($period);
    if (!$bookId || !$period) {
        throw new InvalidArgumentException('统计数据无效。');
    }
    $stat = gf_monthly_get_stat($dsql, $bookId, $period);
    if (empty($stat['idx'])) {
        throw new RuntimeException('该月份尚未生成统计记录，请先重新统计。');
    }
    $fields = gf_monthly_channel_fields($dsql);
    $book = $dsql->one('SELECT id,uid' . ($fields ? ',' . implode(',', $fields) : '') . " FROM ay_content WHERE id=$bookId LIMIT 1", 1);
    if (!$book) {
        throw new RuntimeException('作品不存在，无法保存渠道账单。');
    }
    if (!gf_monthly_channel_enabled($book, $fields)) {
        throw new RuntimeException('该作品未开启渠道授权，不能填写渠道账单。');
    }
    if ($qdFen === null) {
        $qdUpdate = 'qd_fen=NULL,qd_manual=0';
    } else {
        $qdFen = intval($qdFen);
        if ($qdFen < 0) {
            throw new InvalidArgumentException('渠道账单金额不能为负数。');
        }
        $qdUpdate = "qd_fen=$qdFen,qd_manual=1";
    }
    $updatedBy = escape_string(substr((string) $updatedBy, 0, 100));
    $idx = intval($stat['idx']);
    $dsql->amd("UPDATE ay_gf_monthly_stat SET $qdUpdate,updated_by='$updatedBy',update_time='" . escape_string(date('Y-m-d H:i:s')) . "' WHERE idx=$idx AND book_id=$bookId AND period='$period' LIMIT 1");
    return true;
}

function gf_monthly_fen_text($fen)
{
    return number_format(intval($fen) / 100, 2, '.', '');
}
