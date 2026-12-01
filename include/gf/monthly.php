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
    $eventTable = $dsql->one("SHOW TABLES LIKE 'ay_gf_subscription_event'", 1);
    $statTable = $dsql->one("SHOW TABLES LIKE 'ay_gf_monthly_stat'", 1);
    return !empty($eventTable) && !empty($statTable);
}

function gf_monthly_record_subscription($dsql, $buyIdx, $bookId, $authorUid, $coinAmount, $coinRate, $createTime, $buyerUid = 0)
{
    static $eventTableReady = null;
    if ($eventTableReady === null) {
        $eventTableReady = !empty($dsql->one("SHOW TABLES LIKE 'ay_gf_subscription_event'", 1));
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
    return $dsql->amd("INSERT IGNORE INTO ay_gf_subscription_event (buy_idx,book_id,author_uid,coin_amount,coin_rate,gross_rmb,create_time) VALUES ($buyIdx,$bookId,$authorUid,$coinAmount,'$rateSql','$grossRmb','$createTime')");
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

/**
 * 计算整本购买的新增章节数
 * @param object $dsql 数据库对象
 * @param int $buyIdx 当前购买记录的 idx
 * @param int $bookId 书ID
 * @param int $buyerUid 购买用户ID
 * @param int $currentMaxXid 本次购买时记录的全站最大xid
 * @return int 新增章节数
 */
function gf_monthly_whole_book_chapters($dsql, $buyIdx, $bookId, $buyerUid, $currentMaxXid)
{
    $buyIdx = intval($buyIdx);
    $bookId = intval($bookId);
    $buyerUid = intval($buyerUid);
    $currentMaxXid = intval($currentMaxXid);
    
    // 查找该用户该书的上一次购买记录
    $prevBuy = $dsql->one("SELECT max_xid FROM ay_member_buy WHERE uid=$buyerUid AND id=$bookId AND idx<$buyIdx AND xid=0 ORDER BY idx DESC LIMIT 1", 1);
    
    if (!$prevBuy) {
        // 首次购买，查全部章节数（扣除免费章）
        $book = $dsql->one("SELECT num_dy_first FROM ay_content WHERE id=$bookId LIMIT 1", 1);
        $freeChapters = $book ? intval($book['num_dy_first']) : 0;
        $result = $dsql->one("SELECT COUNT(*) as cnt FROM ay_article WHERE id=$bookId AND status=1", 1);
        $totalChapters = $result ? intval($result['cnt']) : 0;
        return max(0, $totalChapters - $freeChapters);
    } else {
        // 补订，用上次的 max_xid 计算新增章节数
        $prevMaxXid = intval($prevBuy['max_xid']);
        $result = $dsql->one("SELECT COUNT(*) as cnt FROM ay_article WHERE id=$bookId AND xid>$prevMaxXid AND xid<=$currentMaxXid AND status=1", 1);
        return $result ? intval($result['cnt']) : 0;
    }
}

/**
 * 按新公式计算作者所得（单位：分）
 * 新公式：订阅数 × 0.1元 × 80% = 订阅数 × 8分
 * @param int $subscriptionCount 订阅章节总数
 * @return int 作者所得（分）
 */
function gf_monthly_calculated_dy_fen($subscriptionCount)
{
    return intval($subscriptionCount) * 8;
}

function gf_monthly_backfill_legacy($dsql, $window, $coinRate, $bookId = 0)
{
    $coinRate = floatval($coinRate);
    if ($coinRate <= 0) {
        throw new InvalidArgumentException('金币兑人民币比例未配置，无法统计订阅收入。');
    }
    $rateSql = number_format($coinRate, 6, '.', '');
    $start = escape_string($window['start']);
    $end = escape_string($window['end']);
    $bookSql = $bookId ? ' AND b.id=' . intval($bookId) : '';
    // 排除已核实的渠道账号（书临互动 uid=3386），渠道采购额走 qd 而非本站订阅 dy
    return $dsql->amd("INSERT IGNORE INTO ay_gf_subscription_event (buy_idx,book_id,author_uid,coin_amount,coin_rate,gross_rmb,create_time) SELECT b.idx,b.id,c.uid,b.jz,'$rateSql',ROUND(b.jz/$rateSql,8),b.create_time FROM ay_member_buy b INNER JOIN ay_content c ON c.id=b.id WHERE b.lx=1 AND b.uid!=3386 AND b.create_time>='$start' AND b.create_time<'$end' AND c.uid>4$bookSql");
}

function gf_monthly_generate($dsql, $period, $coinRate, $bookId = 0)
{
    $period = gf_monthly_valid_period($period);
    $bookId = intval($bookId);
    $coinRate = floatval($coinRate);
    if (!$period || $coinRate <= 0) {
        throw new InvalidArgumentException('统计月份或金币兑人民币比例无效。');
    }
    if (!gf_monthly_tables_ready($dsql)) {
        throw new RuntimeException('请先执行 sql/20261129_gf_monthly.sql。');
    }
    $window = gf_monthly_period_window($period);
    gf_monthly_backfill_legacy($dsql, $window, $coinRate, $bookId);
    $start = escape_string($window['start']);
    $end = escape_string($window['end']);
    $fields = gf_monthly_channel_fields($dsql);
    $fieldSql = $fields ? ',' . implode(',', $fields) : '';
    $bookSql = $bookId ? ' AND id=' . $bookId : '';
    $books = $dsql->all("SELECT id,title,uid$fieldSql FROM ay_content WHERE uid>4$bookSql", 1);
    $booksById = array();
    foreach ($books as $book) {
        $booksById[intval($book['id'])] = $book;
    }
    // 新公式：统计订阅章节数（不再用金币总额）
    // 从 ay_member_buy 直接计算订阅数
    $buys = $dsql->all("SELECT b.idx,b.uid as buyer_uid,b.id,b.xid,b.max_xid,c.uid as author_uid FROM ay_member_buy b INNER JOIN ay_content c ON c.id=b.id WHERE b.lx=1 AND b.uid!=3386 AND b.create_time>='$start' AND b.create_time<'$end'" . ($bookId ? ' AND b.id=' . $bookId : '') . ' AND c.uid>4', 1);
    
    // 按书统计订阅章节数
    $subscriptionsByBook = array(); // book_id:author_uid => subscription_count
    foreach ($buys as $buy) {
        $buyIdx = intval($buy['idx']);
        $buyerUid = intval($buy['buyer_uid']);
        $rowBookId = intval($buy['id']);
        $authorUid = intval($buy['author_uid']);
        $xid = intval($buy['xid']);
        $maxXid = intval($buy['max_xid']);
        $key = $rowBookId . ':' . $authorUid;
        
        if (!isset($subscriptionsByBook[$key])) {
            $subscriptionsByBook[$key] = 0;
        }
        
        if ($xid > 0) {
            // 单章购买，1笔=1章
            $subscriptionsByBook[$key] += 1;
        } else {
            // 整本购买，计算新增章节数
            $chapters = gf_monthly_whole_book_chapters($dsql, $buyIdx, $rowBookId, $buyerUid, $maxXid);
            $subscriptionsByBook[$key] += $chapters;
        }
    }
    
    $rows = array();
    foreach ($subscriptionsByBook as $key => $subscriptionCount) {
        list($rowBookId, $authorUid) = explode(':', $key);
        $rowBookId = intval($rowBookId);
        $authorUid = intval($authorUid);
        if ($bookId && $rowBookId !== $bookId) {
            continue;
        }
        $book = isset($booksById[$rowBookId]) ? $booksById[$rowBookId] : array();
        $rows[$key] = array(
            'book_id' => $rowBookId,
            'author_uid' => $authorUid,
            'subscription_count' => $subscriptionCount,
            'dy_calculated_fen' => gf_monthly_calculated_dy_fen($subscriptionCount),
            'channel_enabled' => gf_monthly_channel_enabled($book, $fields) ? 1 : 0
        );
    }
    foreach ($booksById as $rowBookId => $book) {
        $channelEnabled = gf_monthly_channel_enabled($book, $fields);
        if (!$channelEnabled && !$bookId) {
            continue;
        }
        $authorUid = intval($book['uid']);
        $key = $rowBookId . ':' . $authorUid;
        if (!isset($rows[$key])) {
            $rows[$key] = array(
                'book_id' => $rowBookId,
                'author_uid' => $authorUid,
                'subscription_count' => 0,
                'dy_calculated_fen' => 0,
                'channel_enabled' => $channelEnabled ? 1 : 0
            );
        } else {
            $rows[$key]['channel_enabled'] = $channelEnabled ? 1 : 0;
        }
    }
    $now = escape_string(date('Y-m-d H:i:s'));
    foreach ($rows as $row) {
        $rowBookId = intval($row['book_id']);
        $authorUid = intval($row['author_uid']);
        $subscriptionCount = intval($row['subscription_count']);
        $grossRmb = number_format($subscriptionCount * 0.1, 8, '.', ''); // 订阅数 × 0.1元，保持向下兼容
        $dyFen = intval($row['dy_calculated_fen']);
        $channelEnabled = intval($row['channel_enabled']);
        $qdFen = $channelEnabled ? 'NULL' : '0';
        $dsql->amd("INSERT INTO ay_gf_monthly_stat (period,book_id,author_uid,gross_rmb,dy_calculated_fen,dy_fen,channel_enabled,qd_fen,formula_version,updated_by,created_at,update_time) VALUES ('$period',$rowBookId,$authorUid,'$grossRmb',$dyFen,$dyFen,$channelEnabled,$qdFen,'subscription-count-v1','monthly-job','$now','$now') ON DUPLICATE KEY UPDATE author_uid=VALUES(author_uid),gross_rmb=VALUES(gross_rmb),dy_calculated_fen=VALUES(dy_calculated_fen),dy_fen=IF(dy_manual=0,VALUES(dy_fen),dy_fen),channel_enabled=VALUES(channel_enabled),qd_fen=IF(qd_manual=1,qd_fen,IF(VALUES(channel_enabled)=1,NULL,0)),formula_version=VALUES(formula_version),updated_by='monthly-job',update_time=VALUES(update_time)");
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
    $updatedBy = escape_string(substr((string) $updatedBy, 0, 100));
    $dsql->amd("UPDATE ay_gf_monthly_stat SET dy_fen=dy_calculated_fen,dy_manual=0,updated_by='$updatedBy',update_time='" . escape_string(date('Y-m-d H:i:s')) . "' WHERE book_id=$bookId AND period='$period' LIMIT 1");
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
