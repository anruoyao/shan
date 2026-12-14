<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/include/rank.fun.php';

function rank_check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$timezone = new DateTimeZone('Asia/Shanghai');
$now = new DateTimeImmutable('2026-12-16 13:14:15', $timezone);
$day = sh_rank_period_window('day', $now);
$week = sh_rank_period_window('week', $now);
$month = sh_rank_period_window('month', $now);
$all = sh_rank_period_window('all', $now);

rank_check($day === array('start' => '2026-12-16 00:00:00', 'end' => '2026-12-17 00:00:00'), '日榜应按北京时间自然日切分');
rank_check($week === array('start' => '2026-12-14 00:00:00', 'end' => '2026-12-17 00:00:00'), '周榜应从周一开始并截止到当前自然日结束');
rank_check($month === array('start' => '2026-12-01 00:00:00', 'end' => '2026-12-17 00:00:00'), '月榜应从当月一日开始');
rank_check($all === array('start' => null, 'end' => null), '总榜不应有时间窗口');

final class RankPeriodDatabase
{
    public $sql = array();

    public function all($sql, $mode)
    {
        $this->sql[] = $sql;
        return array(array('id' => 11, 'rank_metric' => 3));
    }
}

$db = new RankPeriodDatabase();
sh_rank_sale_rows($db, 'day', ' and b.scode=12', 'b.id,b.title,b.num_dy', 500);
$saleSql = end($db->sql);
$runtimeDay = sh_rank_period_window('day');
rank_check(strpos($saleSql, 'from ay_member_buy o') !== false, '畅销榜应读取订阅流水');
rank_check(strpos($saleSql, "o.lx='1'") !== false, '畅销榜应只统计金币订阅订单');
rank_check(strpos($saleSql, "o.create_time>='" . $runtimeDay['start'] . "'") !== false, '畅销日榜应使用北京时间起点');
rank_check(strpos($saleSql, "o.create_time<'" . $runtimeDay['end'] . "'") !== false, '畅销日榜应使用半开结束区间');
rank_check(strpos($saleSql, 'limit 100') !== false, '排行榜查询上限应限制为 100');

sh_rank_sale_rows($db, 'all', '', 'b.id,b.title,b.num_dy', 50);
$allSaleSql = end($db->sql);
rank_check(strpos($allSaleSql, 'b.num_dy as rank_metric') !== false, '畅销总榜应保留历史累计订阅口径');
rank_check(strpos($allSaleSql, 'ay_member_buy') === false, '畅销总榜不应扫描订阅流水');

sh_rank_favorite_rows($db, 'month', ' and b.scode=12', 'b.id,b.title', 50);
$favSql = end($db->sql);
$runtimeMonth = sh_rank_period_window('month');
rank_check(strpos($favSql, 'from ay_member_stow s') !== false, '收藏榜应读取收藏记录');
rank_check(strpos($favSql, 'count(distinct s.uid) as rank_metric') !== false, '收藏榜应按读者人数聚合');
rank_check(strpos($favSql, "s.create_time>='" . $runtimeMonth['start'] . "'") !== false, '收藏月榜应使用北京时间起点');
rank_check(strpos($favSql, "s.create_time<'" . $runtimeMonth['end'] . "'") !== false, '收藏月榜应使用半开结束区间');

sh_rank_favorite_rows($db, 'all', '', 'b.id,b.title', 50);
$allFavSql = end($db->sql);
rank_check(strpos($allFavSql, 'ay_member_stow s') !== false, '收藏总榜应读取收藏记录');
rank_check(strpos($allFavSql, 's.create_time>=') === false, '收藏总榜不应添加时间过滤');

print "Ranking natural-period windows and sale/favorite aggregations passed.\n";
