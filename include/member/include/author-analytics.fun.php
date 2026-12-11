<?php

require_once dirname(__DIR__, 2) . '/chapter-publish.fun.php';

function sh_author_activity_stats($dsql, int $bookId, DateTimeImmutable $today)
{
    $today = $today->setTime(0, 0);
    $tomorrow = $today->modify('+1 day')->format('Y-m-d');
    $yesterday = $today->modify('-1 day')->format('Y-m-d');
    $month = $today->modify('first day of this month')->format('Y-m-d');
    $today = $today->format('Y-m-d');

    $sources = array(
        '金币订阅订单' => array("ay_member_buy where id=$bookId and lx=1", 'create_time', '1'),
        '订阅消费金币' => array("ay_member_buy where id=$bookId and lx=1", 'create_time', 'jz'),
        '现有收藏记录' => array("ay_member_stow where id=$bookId", 'create_time', '1'),
        '可见书评' => array("ay_member_comment where contentid=$bookId and status=1", 'create_time', '1')
    );
    if (sh_chapter_publication_ready($dsql)) {
        $sources['已记录的章节首发'] = array("ay_article where id=$bookId and first_published_at is not null", 'first_published_at', '1');
    }
    $stats = array();
    foreach ($sources as $label => list($source, $date, $amount)) {
        $row = $dsql->query("select coalesce(sum($amount),0) as total,
            coalesce(sum(case when $date >= '$today' and $date < '$tomorrow' then $amount end),0) as today,
            coalesce(sum(case when $date >= '$yesterday' and $date < '$today' then $amount end),0) as yesterday,
            coalesce(sum(case when $date >= '$month' and $date < '$tomorrow' then $amount end),0) as month
            from $source")->fetch_assoc();
        $stats[$label] = array_map('intval', $row);
    }
    return $stats;
}

function sh_author_publication_calendar($dsql, int $bookId, DateTimeImmutable $today, $requestedMonth)
{
    $month = $today->modify('first day of this month')->setTime(0, 0);
    if (is_string($requestedMonth) && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $requestedMonth)) {
        $month = DateTimeImmutable::createFromFormat('!Y-m', $requestedMonth, $today->getTimezone());
    }
    $nextMonth = $month->modify('+1 month');
    $start = $month->format('Y-m-d');
    $end = $nextMonth->format('Y-m-d');
    $ready = sh_chapter_publication_ready($dsql);
    $published = array();
    if ($ready) {
        $rows = $dsql->query("select date(first_published_at) as day, count(*) as total from ay_article
            where id=$bookId and first_published_at>='$start' and first_published_at<'$end' group by day");
        while ($row = $rows->fetch_assoc()) {
            $published[$row['day']] = (int) $row['total'];
        }
        $rows->free();
    }
    $scheduled = array();
    $validTime = sh_chapter_valid_appointment_time_sql();
    $rows = $dsql->query("select date(scheduled_at) as day,count(*) as total from (
        select a.xid,max(q.update_time) as scheduled_at from ay_article a
        join ay_member_add_update q on q.xid=a.xid where a.id=$bookId and a.status in (2,3)
        group by a.xid having min($validTime)=1 and scheduled_at>='$start' and scheduled_at<'$end'
        ) schedule group by day");
    while ($row = $rows->fetch_assoc()) {
        $scheduled[$row['day']] = (int) $row['total'];
    }
    $rows->free();
    $days = array();
    for ($day = $month; $day < $nextMonth; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $days[$date] = array('published' => $published[$date] ?? 0, 'scheduled' => $scheduled[$date] ?? 0);
    }
    return array('month' => $month, 'days' => $days, 'ready' => $ready,
        'published' => array_sum($published), 'scheduled' => array_sum($scheduled));
}
