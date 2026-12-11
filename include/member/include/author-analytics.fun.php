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

function sh_author_writing_ready($dsql)
{
    $result = $dsql->query("show columns from ay_article where Field in ('writing_submitted_at','writing_words')");
    $ready = $result->num_rows === 2;
    $result->free();
    return $ready;
}

function sh_author_writing_calendar($dsql, int $uid, DateTimeImmutable $today, $requestedMonth = null)
{
    $month = $today->modify('first day of this month')->setTime(0, 0);
    if (is_string($requestedMonth) && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $requestedMonth)) {
        $month = DateTimeImmutable::createFromFormat('!Y-m', $requestedMonth, $today->getTimezone());
    }
    $next = $month->modify('+1 month');
    $start = $month->format('Y-m-d');
    $end = $next->format('Y-m-d');
    $days = array();
    for ($day = $month; $day < $next; $day = $day->modify('+1 day')) {
        $days[$day->format('Y-m-d')] = array('words' => 0, 'chapters' => 0);
    }
    $ready = sh_author_writing_ready($dsql);
    if (!$ready) return array('month' => $month, 'days' => $days, 'ready' => false, 'words' => 0, 'chapters' => 0);
    $rows = $dsql->query("select date(a.writing_submitted_at) as day, sum(a.writing_words) as words, count(*) as chapters
        from ay_article a inner join ay_content b on b.id=a.id
        where b.uid=$uid and a.status<>4 and a.writing_submitted_at>='$start' and a.writing_submitted_at<'$end'
        group by date(a.writing_submitted_at)");
    while ($row = $rows->fetch_assoc()) {
        $days[$row['day']] = array('words' => (int)$row['words'], 'chapters' => (int)$row['chapters']);
    }
    $rows->free();
    $words = 0; $chapters = 0;
    foreach ($days as $data) { $words += $data['words']; $chapters += $data['chapters']; }
    return array('month' => $month, 'days' => $days, 'ready' => true, 'words' => $words, 'chapters' => $chapters);
}
