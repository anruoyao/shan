<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/scripts/tip-settlement.php';

$failures = 0;
function tip_check($condition, $message)
{
    global $failures;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $message . "\n");
    if (!$condition) {
        $failures++;
    }
}

class TipTestResult
{
    private $rows;
    public function __construct($rows) { $this->rows = $rows; }
    public function fetch_assoc() { return array_shift($this->rows); }
}

class TipTestDatabase
{
    public $events = array();
    public $statements = array();
    public $queries = array();
    public $hasEvents = true;
    public $hasStatements = true;
    public $failInsert = false;
    public $commits = 0;
    public $rollbacks = 0;
    private $priorStatements;

    public function begin_transaction() { $this->priorStatements = $this->statements; }
    public function commit() { $this->commits++; }
    public function rollback() { $this->statements = $this->priorStatements; $this->rollbacks++; }
    public function isExist($sql) { $this->queries[] = $sql; return true; }
    public function one($sql, $type = 1)
    {
        if (strpos($sql, 'ay_reader_tip_event') !== false) {
            return $this->hasEvents ? array('table' => 'ay_reader_tip_event') : array();
        }
        return $this->hasStatements ? array('table' => 'ay_tip_settlement') : array();
    }
    public function all($sql, $type = 1)
    {
        $this->queries[] = $sql;
        preg_match('/author_uid=(\d+)/', $sql, $author);
        $uid = intval($author[1]);
        if (strpos($sql, 'FROM ay_tip_settlement') !== false) {
            return array_values(array_filter($this->statements, function ($row) use ($uid) { return $row['author_uid'] === $uid; }));
        }
        preg_match('/book_id=(\d+)/', $sql, $book);
        $rows = array();
        foreach ($this->events as $event) {
            if ($event['author_uid'] !== $uid || ($book && $event['book_id'] !== intval($book[1]))) {
                continue;
            }
            $period = substr($event['created_at'], 0, 7);
            if (!isset($rows[$period])) {
                $rows[$period] = array('period' => $period, 'amount_fen' => 0);
            }
            $rows[$period]['amount_fen'] += $event['author_fen'];
        }
        return array_values($rows);
    }
    public function query($sql)
    {
        $this->queries[] = $sql;
        if (strpos($sql, 'information_schema') !== false) {
            return new TipTestResult(array(array('total' => 2)));
        }
        if (strpos($sql, 'GET_LOCK') !== false) {
            return new TipTestResult(array(array('acquired' => 1)));
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) {
            return new TipTestResult(array(array('released' => 1)));
        }
        preg_match("/created_at>='([^']+)' AND created_at<'([^']+)'/", $sql, $bounds);
        $period = substr($bounds[1], 0, 7);
        $totals = array();
        foreach ($this->events as $event) {
            if ($event['created_at'] >= $bounds[1] && $event['created_at'] < $bounds[2]) {
                $uid = $event['author_uid'];
                $totals[$uid] = ($totals[$uid] ?? 0) + $event['author_fen'];
            }
        }
        if (strpos($sql, 'INSERT INTO') === 0) {
            foreach ($totals as $uid => $amount) {
                $key = $uid . ':' . $period;
                if (!isset($this->statements[$key]) && $amount > 0) {
                    $this->statements[$key] = array('author_uid' => $uid, 'period' => $period, 'amount_fen' => $amount, 'status' => 'pending', 'paid_at' => null);
                }
            }
            if ($this->failInsert) {
                throw new RuntimeException('Injected insert failure');
            }
            return true;
        }
        $rows = array();
        foreach ($totals as $uid => $amount) {
            $statement = $this->statements[$uid . ':' . $period] ?? null;
            $rows[] = array('author_uid' => $uid, 'accrued_fen' => $amount,
                'statement_fen' => $statement ? $statement['amount_fen'] : null, 'status' => $statement ? $statement['status'] : null);
        }
        return new TipTestResult($rows);
    }
}

$now = new DateTimeImmutable('2026-12-10 00:00:00', new DateTimeZone('Asia/Shanghai'));
$window = gf_tips_period_window('2026-11', $now);
tip_check($window === array('start' => '2026-11-01 00:00:00', 'end' => '2026-12-01 00:00:00'), 'closed month has half-open Shanghai bounds');
$leap = gf_tips_period_window('2024-02', $now);
tip_check($leap['end'] === '2024-03-01 00:00:00', 'leap month ends at next month start');
foreach (array('2026-12', '2027-01', '2026-00', '2026-13', '2026-1', "2026-11'", '0000-01') as $invalid) {
    try {
        gf_tips_period_window($invalid, $now);
        tip_check(false, 'reject ' . $invalid);
    } catch (InvalidArgumentException $exception) {
        tip_check(true, 'reject ' . $invalid);
    }
}
$utcBoundary = new DateTimeImmutable('2026-11-30 16:00:00', new DateTimeZone('UTC'));
tip_check(gf_tips_period_window('2026-11', $utcBoundary) === $window, 'month closes at Shanghai midnight even when caller uses UTC');

$db = new TipTestDatabase();
$db->events = array(
    array('author_uid' => 9, 'book_id' => 10, 'author_fen' => 80, 'created_at' => '2026-11-01 00:00:00'),
    array('author_uid' => 9, 'book_id' => 11, 'author_fen' => 160, 'created_at' => '2026-11-30 23:59:59'),
    array('author_uid' => 10, 'book_id' => 10, 'author_fen' => 40, 'created_at' => '2026-11-10 00:00:00'),
    array('author_uid' => 9, 'book_id' => 10, 'author_fen' => 500, 'created_at' => '2026-10-31 23:59:59'),
    array('author_uid' => 9, 'book_id' => 10, 'author_fen' => 800, 'created_at' => '2026-12-01 00:00:00')
);
$report = gf_tips_settle($db, '2026-11', false, $now);
tip_check($report['mode'] === 'dry-run' && !$db->statements && !$db->commits, 'dry-run never writes statements or starts a write transaction');
tip_check($report['rows'][0]['accrued_fen'] === 240 && count($report['rows']) === 2, 'captured authors aggregated across books within exact bounds');
$report = gf_tips_settle($db, '2026-11', true, $now);
tip_check($db->commits === 1 && $db->statements['9:2026-11']['amount_fen'] === 240, 'apply creates pending statements transactionally');
$db->statements['9:2026-11']['status'] = 'paid';
$db->statements['9:2026-11']['paid_at'] = '2026-12-05 12:00:00';
$prior = $db->statements;
gf_tips_settle($db, '2026-11', true, $now);
tip_check($db->statements === $prior, 'rerun preserves pending and paid statements including timestamps');
$db->events[] = array('author_uid' => 9, 'book_id' => 10, 'author_fen' => 1, 'created_at' => '2026-11-11 12:00:00');
$report = gf_tips_settle($db, '2026-11', true, $now);
tip_check($report['rows'][0]['accrued_fen'] === 241 && $report['rows'][0]['statement_fen'] === 240, 'later accrual differences are reported while historical statement stays fixed');
$db->failInsert = true;
$db->events[] = array('author_uid' => 11, 'book_id' => 12, 'author_fen' => 10, 'created_at' => '2026-11-11 12:00:00');
try {
    gf_tips_settle($db, '2026-11', true, $now);
    tip_check(false, 'failure rolls back');
} catch (RuntimeException $exception) {
    tip_check($db->rollbacks === 1 && $db->statements === $prior, 'partial failure rolls back and preserves prior statements');
}
tip_check(strpos(end($db->queries), 'RELEASE_LOCK') !== false, 'failure releases monthly concurrency lock');
$data = gf_tips_author_data($db, 9);
tip_check($data['total_fen'] === 1541 && $data['paid_fen'] === 240, 'author report separates actual accrued total from paid statement totals');
$html = gf_tips_author_html($data);
tip_check(strpos($html, '80%') !== false && strpos($html, '已支付') !== false && strpos($html, '¥2.40') !== false && strpos($html, '2026-12-05 12:00:00') !== false, 'author table displays share and real paid state');
$book = gf_tips_author_data($db, 9, 10);
tip_check($book['total_fen'] === 1381 && $book['paid_fen'] === 0, 'single-book report filters captured author and book without adding author-wide settlements');
$db->hasStatements = false;
$data = gf_tips_author_data($db, 9);
tip_check($data['available'] && $data['paid_fen'] === 0, 'events remain readable when settlement table is absent');
$db->hasEvents = false;
$data = gf_tips_author_data($db, 9);
tip_check(!$data['available'] && gf_tips_author_html($data) === '', 'missing tip table gracefully hides report');
tip_check(!gf_tips_author_data(new stdClass(), 9)['available'], 'legacy fake database without one method is supported');
$source = file_get_contents(dirname(__DIR__) . '/include/gf/tips.php');
tip_check(strpos($source, 'ON DUPLICATE KEY UPDATE id=ay_tip_settlement.id') !== false && strpos($source, 'JOIN ay_content') === false, 'SQL preserves existing statements and uses captured ownership');
function is_mobile() { return false; }
require_once dirname(__DIR__) . '/include/member/include/member.fun.php';
class TipAuthorIntegrationDatabase extends TipTestDatabase
{
    public function all($sql, $type = 1)
    {
        if (strpos($sql, 'FROM ay_reader_tip_event') !== false || strpos($sql, 'FROM ay_tip_settlement') !== false) {
            return parent::all($sql, $type);
        }
        return array();
    }
}
$dsql = new TipAuthorIntegrationDatabase();
$dsql->events = $db->events;
$dsql->statements = $db->statements;
$integrated = author_gf_data(9, 10);
tip_check($integrated['tips']['total_fen'] === 1381 && $integrated['total'] === 0 && $integrated['settled'] === 0, 'normal author entry point includes tips without counting them again in legacy royalty totals');
tip_check(strpos(author_gf_summary_html($integrated), '打赏收入') !== false, 'existing author templates render tips through summary entry point');
exit($failures ? 1 : 0);
