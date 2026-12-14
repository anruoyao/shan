<?php

/**
 * 排行榜公共查询工具。
 *
 * 日榜、周榜、月榜均按北京时间自然周期统计：
 * - 日榜：当天 00:00 至下一天 00:00
 * - 周榜：本周一 00:00 至当前自然日结束
 * - 月榜：本月 1 日 00:00 至当前自然日结束
 * - 总榜：不限制时间
 */

function sh_rank_period_window($period, $now = null)
{
    $timezone = new DateTimeZone('Asia/Shanghai');
    if ($now instanceof DateTimeInterface) {
        $now = new DateTimeImmutable($now->format('Y-m-d H:i:s'), $now->getTimezone());
        $now = $now->setTimezone($timezone);
    } else {
        $now = new DateTimeImmutable('now', $timezone);
    }

    if ($period === 'all') {
        return array('start' => null, 'end' => null);
    }
    if ($period === 'day') {
        $start = $now->setTime(0, 0, 0);
    } elseif ($period === 'month') {
        $start = $now->modify('first day of this month')->setTime(0, 0, 0);
    } else {
        $start = $now->modify('monday this week')->setTime(0, 0, 0);
    }

    return array(
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $now->modify('+1 day')->setTime(0, 0, 0)->format('Y-m-d H:i:s')
    );
}

function sh_rank_period_sql($column, $period, $alias = '')
{
    $window = sh_rank_period_window($period);
    if (!$window['start']) {
        return '';
    }
    $column = trim((string) $column);
    $alias = trim((string) $alias);
    $qualifiedColumn = $alias === '' ? $column : $alias . '.' . $column;
    return " and $qualifiedColumn>='" . $window['start'] . "' and $qualifiedColumn<'" . $window['end'] . "'";
}

function sh_rank_limit($limit)
{
    return max(1, min(100, intval($limit)));
}

/**
 * 查询畅销榜。
 *
 * 周期榜按金币订阅订单数排序，与作者端“金币订阅订单”统计口径一致；
 * 总榜继续使用作品累计订阅章节数 num_dy，保持历史页面口径。
 */
function sh_rank_sale_rows($dsql, $period = 'week', $bookScope = '', $fields = 'b.*', $limit = 50)
{
    $limit = sh_rank_limit($limit);
    $fields = trim((string) $fields);
    if ($fields === '') {
        $fields = 'b.*';
    }

    if ($period === 'all') {
        return $dsql->all("select $fields,b.num_dy as rank_metric
            from ay_content b
            where b.status=1 $bookScope
            order by b.num_dy desc,b.visits desc,b.id desc limit $limit", 1);
    }

    $dateFilter = sh_rank_period_sql('create_time', $period, 'o');
    $source = "select o.id,count(*) as rank_metric
        from ay_member_buy o
        where o.lx='1'$dateFilter
        group by o.id";
    return $dsql->all("select $fields,r.rank_metric
        from ay_content b
        inner join ($source) r on r.id=b.id
        where b.status=1 $bookScope
        order by r.rank_metric desc,b.num_dy desc,b.visits desc,b.id desc limit $limit", 1);
}

/**
 * 查询收藏榜。
 *
 * 收藏表保存的是当前收藏记录，create_time 会在读者重新收藏时刷新；
 * 周期榜因此统计所选自然周期内仍存在的新增/刷新收藏人数。
 */
function sh_rank_favorite_rows($dsql, $period = 'week', $bookScope = '', $fields = 'b.*', $limit = 50)
{
    $limit = sh_rank_limit($limit);
    $fields = trim((string) $fields);
    if ($fields === '') {
        $fields = 'b.*';
    }
    $dateFilter = sh_rank_period_sql('create_time', $period, 's');
    $source = "select s.id,count(distinct s.uid) as rank_metric
        from ay_member_stow s
        where 1=1$dateFilter
        group by s.id";
    return $dsql->all("select $fields,r.rank_metric
        from ay_content b
        inner join ($source) r on r.id=b.id
        where b.status=1 $bookScope
        order by r.rank_metric desc,b.id desc limit $limit", 1);
}
