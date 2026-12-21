<?php
/**
 * Authenticated App author insights (calendar, work metrics and earnings).
 *
 * Root integration must require this file after author.php and register these
 * routes in the root dispatcher:
 *   author/calendar -> app_api_author_calendar
 *   author/metrics  -> app_api_author_metrics
 *   author/earnings -> app_api_author_earnings
 *
 * The handlers intentionally reuse app_api_author_run() and the ownership
 * helpers from author.php.  Missing optional ledgers are reported explicitly;
 * this file never estimates historical values from cumulative counters.
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_author_insights_require_get()
{
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 请求');
}

function app_api_author_insights_month($raw = '', $default = null)
{
    $timezone = new DateTimeZone('Asia/Shanghai');
    if ($raw === null || $raw === '') {
        $month = $default instanceof DateTimeImmutable
            ? $default->setTimezone($timezone)
            : new DateTimeImmutable('now', $timezone);
        return $month->modify('first day of this month')->setTime(0, 0, 0);
    }
    if (!is_scalar($raw)) app_api_author_error(400, '月份格式有误');
    $value = trim((string) $raw);
    if (!preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/D', $value)) {
        app_api_author_error(400, '月份格式必须为 YYYY-MM');
    }
    $month = DateTimeImmutable::createFromFormat('!Y-m-d', $value . '-01', $timezone);
    if (!$month || $month->format('Y-m') !== $value) app_api_author_error(400, '月份格式必须为 YYYY-MM');
    return $month->setTime(0, 0, 0);
}

function app_api_author_insights_range($raw = '30d')
{
    if (!is_scalar($raw)) app_api_author_error(400, '统计范围无效');
    $range = trim((string) $raw);
    if (!in_array($range, array('7d', '30d', 'month', 'all'), true)) {
        app_api_author_error(400, '统计范围仅支持 7d、30d、month 或 all');
    }
    return $range;
}

function app_api_author_insights_range_window($range, $now = null)
{
    $range = app_api_author_insights_range($range);
    $timezone = new DateTimeZone('Asia/Shanghai');
    $today = $now instanceof DateTimeImmutable
        ? $now->setTimezone($timezone)->setTime(0, 0, 0)
        : new DateTimeImmutable('today', $timezone);
    if ($range === 'all') return array('start' => null, 'end' => null, 'today' => $today);
    if ($range === 'month') $start = $today->modify('first day of this month');
    else $start = $today->modify('-' . ($range === '7d' ? 6 : 29) . ' days');
    return array('start' => $start, 'end' => $today->modify('+1 day'), 'today' => $today);
}

function app_api_author_insights_sql_window($column, $window)
{
    // Query builders below use a fixed table alias (for example b.create_time).
    // Keep the identifier allow-list strict while permitting one such alias.
    if (!is_string($column)
        || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)?\z/D', $column)) {
        app_api_author_error(500, '统计字段无效');
    }
    $sql = '';
    if ($window['start'] instanceof DateTimeImmutable) {
        $sql .= " and $column>='" . $window['start']->format('Y-m-d H:i:s') . "'";
    }
    if ($window['end'] instanceof DateTimeImmutable) {
        $sql .= " and $column<'" . $window['end']->format('Y-m-d H:i:s') . "'";
    }
    return $sql;
}

/**
 * Schema checks use fixed identifiers only.  INFORMATION_SCHEMA turns a
 * missing upgrade into a normal false result instead of querying a missing
 * table and turning an otherwise valid author request into a 500.
 */
function app_api_author_insights_schema($table, $columns = array())
{
    global $dsql;
    if (!is_object($dsql) || !is_string($table)
        || !preg_match('/\Aay_[a-zA-Z0-9_]+\z/D', $table)
        || !is_array($columns)) return false;
    foreach ($columns as $column) {
        if (!is_string($column) || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/D', $column)) return false;
    }
    try {
        $tableRow = app_api_author_one("select table_name from information_schema.tables
            where table_schema=database() and table_name='$table' and table_type='BASE TABLE' limit 1");
        if (!$tableRow) return false;
        foreach ($columns as $column) {
            if (!app_api_author_one("select column_name from information_schema.columns
                where table_schema=database() and table_name='$table' and column_name='$column' limit 1")) {
                return false;
            }
        }
        return true;
    } catch (Throwable $error) {
        return false;
    }
}

function app_api_author_insights_rows($sql, &$failed = false)
{
    $failed = false;
    try {
        $result = app_api_author_query($sql);
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        if (method_exists($result, 'free')) $result->free();
        return $rows;
    } catch (Throwable $error) {
        $failed = true;
        return array();
    }
}

function app_api_author_insights_day_rows(&$series, $rows, $field, $scale = 1)
{
    if (!is_array($rows)) return;
    foreach ($rows as $row) {
        $day = (string) ($row['day'] ?? '');
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $day)) continue;
        if (!isset($series[$day])) {
            $series[$day] = array('date' => $day, 'readers' => 0, 'visitors' => 0,
                'comments' => 0, 'favorites' => 0, 'revenue' => 0.0, '_revenue_fen' => 0);
        }
        $amount = is_numeric($row['amount'] ?? null) ? (float) $row['amount'] : 0;
        if ($field === 'revenue') {
            $series[$day]['_revenue_fen'] += (int) round($amount * $scale);
            $series[$day]['revenue'] = round($series[$day]['_revenue_fen'] / 100, 2);
        } else {
            $series[$day][$field] += (int) round($amount * $scale);
        }
    }
}

function app_api_author_insights_skeleton($window)
{
    $series = array();
    if (!($window['start'] instanceof DateTimeImmutable) || !($window['end'] instanceof DateTimeImmutable)) {
        return $series;
    }
    for ($day = $window['start']; $day < $window['end']; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $series[$date] = array('date' => $date, 'readers' => 0, 'visitors' => 0,
            'comments' => 0, 'favorites' => 0, 'revenue' => 0.0, '_revenue_fen' => 0);
    }
    return $series;
}

function app_api_author_insights_summary($series)
{
    $summary = array('readers' => 0, 'visitors' => 0, 'comments' => 0, 'favorites' => 0, 'revenue' => 0.0);
    foreach ((array) $series as $row) {
        foreach (array('readers', 'visitors', 'comments', 'favorites') as $field) {
            $summary[$field] += (int) ($row[$field] ?? 0);
        }
        $summary['revenue'] += (float) ($row['revenue'] ?? 0);
    }
    $summary['revenue'] = round($summary['revenue'], 2);
    return $summary;
}

function app_api_author_insights_series_list($series)
{
    $rows = array_values((array) $series);
    usort($rows, function ($left, $right) { return strcmp($left['date'], $right['date']); });
    foreach ($rows as &$row) {
        // favorites contributes to summary but is intentionally not part of
        // the public per-day metrics contract.
        unset($row['_revenue_fen'], $row['favorites']);
        $row['readers'] = (int) ($row['readers'] ?? 0);
        $row['visitors'] = (int) ($row['visitors'] ?? 0);
        $row['comments'] = (int) ($row['comments'] ?? 0);
        $row['revenue'] = round((float) ($row['revenue'] ?? 0), 2);
    }
    unset($row);
    return $rows;
}

function app_api_author_insights_availability($available, $reason = '')
{
    return array('available' => (bool) $available, 'reason' => (string) $reason);
}

function app_api_author_insights_availability_result($availability)
{
    $reasons = array();
    foreach ((array) $availability as $name => $state) {
        if (empty($state['available'])) {
            $reasons[] = $name . '：' . ($state['reason'] ?? '数据暂不可用');
        }
    }
    return array('available' => !$reasons, 'reason' => implode('；', $reasons));
}

function app_api_author_calendar_payload($uid, $requestedMonth = '')
{
    global $dsql;
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Shanghai'));
    $month = app_api_author_insights_month($requestedMonth, $today);
    $days = array();
    for ($day = $month; $day < $month->modify('+1 month'); $day = $day->modify('+1 day')) {
        $days[$day->format('Y-m-d')] = array('date' => $day->format('Y-m-d'), 'words' => 0, 'chapters' => 0);
    }
    $available = false;
    $reason = '码字日历字段尚未升级（writing_submitted_at/writing_words）';
    try {
        if (function_exists('sh_author_writing_ready') && sh_author_writing_ready($dsql)) {
            $calendar = sh_author_writing_calendar($dsql, (int) $uid, $today, $month->format('Y-m'));
            foreach ((array) ($calendar['days'] ?? array()) as $date => $value) {
                if (!isset($days[$date])) continue;
                $days[$date]['words'] = max(0, (int) ($value['words'] ?? 0));
                $days[$date]['chapters'] = max(0, (int) ($value['chapters'] ?? 0));
            }
            $available = !empty($calendar['ready']);
            if (!$available && !empty($calendar['reason'])) $reason = (string) $calendar['reason'];
        }
    } catch (Throwable $error) {
        $available = false;
        $reason = '码字日历数据暂不可用';
    }
    $totalWords = 0;
    $totalChapters = 0;
    $writingDays = 0;
    foreach ($days as $value) {
        if ($available) {
            $totalWords += $value['words'];
            $totalChapters += $value['chapters'];
            if ($value['chapters'] > 0) $writingDays++;
        }
    }
    return array(
        'month' => $month->format('Y-m'),
        'days' => array_values($days),
        'total_words' => $totalWords,
        'total_chapters' => $totalChapters,
        'writing_days' => $writingDays,
        'available' => $available,
        'reason' => $available ? '' : $reason
    );
}

function app_api_author_metrics_payload($uid, $bookId, $range = '30d')
{
    $bookId = app_api_author_id($bookId, '作品ID');
    $range = app_api_author_insights_range($range);
    app_api_author_owned_book($uid, $bookId);
    $window = app_api_author_insights_range_window($range);
    $series = app_api_author_insights_skeleton($window);
    $availability = array(
        'readers' => app_api_author_insights_availability(
            app_api_author_insights_schema('ay_member_buy', array('id', 'lx', 'create_time')),
            '订阅订单流水表或字段不可用'
        ),
        'visitors' => app_api_author_insights_availability(false,
            '没有按日访客流水表；ay_content.visits 仅保存累计值，不能还原历史序列'),
        'comments' => app_api_author_insights_availability(
            app_api_author_insights_schema('ay_member_comment', array('contentid', 'status', 'create_time')),
            '书评表或字段不可用'
        ),
        'favorites' => app_api_author_insights_availability(
            app_api_author_insights_schema('ay_member_stow', array('id', 'create_time')),
            '收藏表或字段不可用'
        )
    );
    $revenueSchema = array(
        'subscription' => app_api_author_insights_schema('ay_gf_subscription_event', array('buy_idx', 'book_id', 'author_uid', 'gross_rmb', 'create_time')),
        'tip' => app_api_author_insights_schema('ay_reader_tip_event', array('book_id', 'author_uid', 'gross_fen', 'created_at')),
        'monthly' => app_api_author_insights_schema('ay_score_ticket_event', array('book_id', 'action', 'ticket_type', 'created_at'))
    );
    $missingRevenue = array();
    foreach ($revenueSchema as $source => $ready) if (!$ready) $missingRevenue[] = $source;
    $availability['revenue'] = app_api_author_insights_availability(
        !$missingRevenue,
        $missingRevenue ? '收益流水表或字段不可用：' . implode(',', $missingRevenue) : ''
    );
    $whereBuy = app_api_author_insights_sql_window('b.create_time', $window);
    $failed = false;
    if ($availability['readers']['available']) {
        $rows = app_api_author_insights_rows("select date(b.create_time) as day,count(distinct b.uid) as amount
            from ay_member_buy b inner join ay_content c on c.id=b.id and c.uid=" . (int) $uid . "
            where b.id=$bookId and b.lx=1$whereBuy group by date(b.create_time)", $failed);
        if ($failed) $availability['readers'] = app_api_author_insights_availability(false, '订阅订单统计暂不可用');
        else app_api_author_insights_day_rows($series, $rows, 'readers');
    }
    if ($availability['comments']['available']) {
        $failed = false;
        $where = app_api_author_insights_sql_window('m.create_time', $window);
        $rows = app_api_author_insights_rows("select date(m.create_time) as day,count(*) as amount
            from ay_member_comment m inner join ay_content c on c.id=m.contentid and c.uid=" . (int) $uid . "
            where m.contentid=$bookId and m.status=1$where group by date(m.create_time)", $failed);
        if ($failed) $availability['comments'] = app_api_author_insights_availability(false, '书评统计暂不可用');
        else app_api_author_insights_day_rows($series, $rows, 'comments');
    }
    if ($availability['favorites']['available']) {
        $failed = false;
        $where = app_api_author_insights_sql_window('s.create_time', $window);
        $rows = app_api_author_insights_rows("select date(s.create_time) as day,count(*) as amount
            from ay_member_stow s inner join ay_content c on c.id=s.id and c.uid=" . (int) $uid . "
            where s.id=$bookId$where group by date(s.create_time)", $failed);
        if ($failed) $availability['favorites'] = app_api_author_insights_availability(false, '收藏统计暂不可用');
        else app_api_author_insights_day_rows($series, $rows, 'favorites');
    }
    if ($availability['revenue']['available']) {
        $revenueRows = array();
        $revenueFailed = false;
        $where = app_api_author_insights_sql_window('e.create_time', $window);
        $revenueRows = array_merge($revenueRows, app_api_author_insights_rows("select date(e.create_time) as day,round(coalesce(sum(e.gross_rmb),0)*80,0) as amount
            from ay_gf_subscription_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.author_uid=" . (int) $uid . "$where
              and not exists (select 1 from ay_member_buy b where b.idx=e.buy_idx and b.uid=3386)
            group by date(e.create_time)", $failed));
        $revenueFailed = $failed;
        $where = app_api_author_insights_sql_window('e.created_at', $window);
        $tipRows = app_api_author_insights_rows("select date(e.created_at) as day,round(coalesce(sum(e.gross_fen),0)*0.8,0) as amount
            from ay_reader_tip_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.author_uid=" . (int) $uid . "$where group by date(e.created_at)", $failed);
        $revenueFailed = $revenueFailed || $failed;
        $voteRows = app_api_author_insights_rows("select date(e.created_at) as day,count(*)*400 as amount
            from ay_score_ticket_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.action='vote' and e.ticket_type='monthly'$where group by date(e.created_at)", $failed);
        $revenueFailed = $revenueFailed || $failed;
        if ($revenueFailed) {
            $availability['revenue'] = app_api_author_insights_availability(false, '收益统计暂不可用');
        } else {
            // Amounts follow the monthly settlement share rules, rounded per day
            // here so this trend remains an estimate rather than a final statement.
            app_api_author_insights_day_rows($series, $revenueRows, 'revenue');
            app_api_author_insights_day_rows($series, $tipRows, 'revenue');
            app_api_author_insights_day_rows($series, $voteRows, 'revenue');
        }
    }
    if (!$availability['readers']['available']) foreach ($series as &$row) $row['readers'] = 0;
    if (!$availability['comments']['available']) foreach ($series as &$row) $row['comments'] = 0;
    if (!$availability['favorites']['available']) foreach ($series as &$row) $row['favorites'] = 0;
    if (!$availability['revenue']['available']) foreach ($series as &$row) { $row['revenue'] = 0.0; $row['_revenue_fen'] = 0; }
    unset($row);
    $result = app_api_author_insights_availability_result($availability);
    return array(
        'book_id' => (int) $bookId,
        'range' => $range,
        'summary' => app_api_author_insights_summary($series),
        'series' => app_api_author_insights_series_list($series),
        'available' => $result['available'],
        'reason' => $result['reason'],
        'availability' => $availability
    );
}

function app_api_author_earnings_payload($uid, $bookId, $requestedMonth = '')
{
    $bookId = app_api_author_id($bookId, '作品ID');
    $month = app_api_author_insights_month($requestedMonth);
    app_api_author_owned_book($uid, $bookId);
    $end = $month->modify('+1 month');
    $days = array();
    for ($day = $month; $day < $end; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $days[$date] = array('date' => $date, 'reading' => 0.0, 'interaction' => 0.0,
            'total' => 0.0, '_reading_fen' => 0, '_interaction_fen' => 0);
    }
    $subscriptionReady = app_api_author_insights_schema('ay_gf_subscription_event', array('buy_idx', 'book_id', 'author_uid', 'gross_rmb', 'create_time'));
    $tipReady = app_api_author_insights_schema('ay_reader_tip_event', array('book_id', 'author_uid', 'gross_fen', 'created_at'));
    $monthlyReady = app_api_author_insights_schema('ay_score_ticket_event', array('book_id', 'action', 'ticket_type', 'created_at'));
    $availability = array(
        'reading' => app_api_author_insights_availability($subscriptionReady, '订阅收益流水表或字段不可用'),
        'interaction' => app_api_author_insights_availability($tipReady && $monthlyReady, (!$tipReady || !$monthlyReady) ? '打赏或月票流水表或字段不可用' : '')
    );
    $failed = false;
    if ($subscriptionReady) {
        $start = $month->format('Y-m-d H:i:s');
        $finish = $end->format('Y-m-d H:i:s');
        $rows = app_api_author_insights_rows("select date(e.create_time) as day,round(coalesce(sum(e.gross_rmb),0)*80,0) as amount
            from ay_gf_subscription_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.author_uid=" . (int) $uid . " and e.create_time>='$start' and e.create_time<'$finish'
              and not exists (select 1 from ay_member_buy b where b.idx=e.buy_idx and b.uid=3386)
            group by date(e.create_time)", $failed);
        if ($failed) $availability['reading'] = app_api_author_insights_availability(false, '订阅收益统计暂不可用');
        else {
            foreach ($rows as $row) {
                $date = (string) ($row['day'] ?? '');
                if (!isset($days[$date])) continue;
                $days[$date]['_reading_fen'] += (int) round((float) ($row['amount'] ?? 0));
            }
        }
    }
    if ($tipReady && $monthlyReady) {
        $start = $month->format('Y-m-d H:i:s');
        $finish = $end->format('Y-m-d H:i:s');
        $tipRows = app_api_author_insights_rows("select date(e.created_at) as day,round(coalesce(sum(e.gross_fen),0)*0.8,0) as amount
            from ay_reader_tip_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.author_uid=" . (int) $uid . " and e.created_at>='$start' and e.created_at<'$finish'
            group by date(e.created_at)", $failed);
        $interactionFailed = $failed;
        $voteRows = app_api_author_insights_rows("select date(e.created_at) as day,count(*)*400 as amount
            from ay_score_ticket_event e inner join ay_content c on c.id=e.book_id and c.uid=" . (int) $uid . "
            where e.book_id=$bookId and e.action='vote' and e.ticket_type='monthly' and e.created_at>='$start' and e.created_at<'$finish'
            group by date(e.created_at)", $failed);
        $interactionFailed = $interactionFailed || $failed;
        if ($interactionFailed) $availability['interaction'] = app_api_author_insights_availability(false, '互动收益统计暂不可用');
        else {
            foreach (array($tipRows, $voteRows) as $rows) foreach ($rows as $row) {
                $date = (string) ($row['day'] ?? '');
                if (!isset($days[$date])) continue;
                $days[$date]['_interaction_fen'] += (int) round((float) ($row['amount'] ?? 0));
            }
        }
    }
    $total = 0.0;
    $reading = 0.0;
    $interaction = 0.0;
    foreach ($days as &$day) {
        if (!$availability['reading']['available']) $day['_reading_fen'] = 0;
        if (!$availability['interaction']['available']) $day['_interaction_fen'] = 0;
        $day['reading'] = round($day['_reading_fen'] / 100, 2);
        $day['interaction'] = round($day['_interaction_fen'] / 100, 2);
        $day['total'] = round($day['reading'] + $day['interaction'], 2);
        $reading += $day['reading'];
        $interaction += $day['interaction'];
        $total += $day['total'];
        unset($day['_reading_fen'], $day['_interaction_fen']);
    }
    unset($day);
    $result = app_api_author_insights_availability_result($availability);
    return array(
        'book_id' => (int) $bookId,
        'month' => $month->format('Y-m'),
        'total' => round($total, 2),
        'reading' => round($reading, 2),
        'interaction' => round($interaction, 2),
        'days' => array_values($days),
        'available' => $result['available'],
        'reason' => $result['reason'],
        'availability' => $availability
    );
}

function app_api_author_calendar()
{
    app_api_author_private_headers();
    app_api_author_insights_require_get();
    // Keep the raw value so arrays/objects fail validation instead of silently
    // falling back to the current month.
    $month = app_api_input('month', '');
    app_api_author_run(function ($uid) use ($month) {
        return app_api_author_calendar_payload($uid, $month);
    });
}

function app_api_author_metrics()
{
    app_api_author_private_headers();
    app_api_author_insights_require_get();
    $bookId = app_api_input('book_id');
    $range = app_api_input('range', '30d');
    app_api_author_run(function ($uid) use ($bookId, $range) {
        return app_api_author_metrics_payload($uid, $bookId, $range);
    });
}

function app_api_author_earnings()
{
    app_api_author_private_headers();
    app_api_author_insights_require_get();
    $bookId = app_api_input('book_id');
    $month = app_api_input('month', '');
    app_api_author_run(function ($uid) use ($bookId, $month) {
        return app_api_author_earnings_payload($uid, $bookId, $month);
    });
}
