<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/include/score-ticket.fun.php';

final class TicketRankResult
{
    public function fetch_assoc()
    {
        return array('total' => 5);
    }

    public function free() {}
}

final class TicketRankDatabase
{
    public $sql;

    public function query($sql, $role)
    {
        return new TicketRankResult();
    }

    public function all($sql, $mode)
    {
        $this->sql = $sql;
        return array(array('id' => 11, 'rank_metric' => 3));
    }
}

$db = new TicketRankDatabase();
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
$starts = array(
    'day' => $now->setTime(0, 0),
    'week' => $now->modify('monday this week')->setTime(0, 0),
    'month' => $now->modify('first day of this month')->setTime(0, 0)
);
foreach (array('vote' => 'recommend', 'month' => 'monthly', 'urge' => 'urge') as $type => $ticket) {
    foreach (array('day', 'week', 'month', 'all') as $period) {
        $rows = sh_score_ticket_rank_rows($db, $type, $period, 500, ' and b.scode=12');
        $expected = array("action='vote'", "ticket_type='$ticket'", 'b.status=1', 'and b.scode=12', 'limit 100', 'order by v.rank_metric desc,b.id desc');
        if ($period !== 'all') {
            $expected[] = "created_at>='" . $starts[$period]->format('Y-m-d H:i:s') . "'";
            $expected[] = "created_at<'" . $now->modify('tomorrow')->setTime(0, 0)->format('Y-m-d H:i:s') . "'";
        } elseif (strpos($db->sql, 'created_at') !== false) {
            throw new RuntimeException('All-time rankings must include all vote dates');
        }
        foreach ($expected as $fragment) {
            if (strpos($db->sql, $fragment) === false) {
                throw new RuntimeException('Missing ranking SQL fragment ' . $fragment);
            }
        }
        if ($rows[0]['rank_metric'] !== 3) {
            throw new RuntimeException('Ranking must retain its actual vote total');
        }
    }
}
if (sh_score_ticket_rank_rows($db, 'invalid', 'all') !== array()) {
    throw new RuntimeException('Unknown ticket types must be rejected');
}
print "Ticket ranking types, calendar periods, category scope, and limits passed.\n";
