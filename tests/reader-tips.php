<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/include/reader-tip.fun.php';

function tip_assert($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '\nExpected ' . var_export($expected, true) . '\nActual ' . var_export($actual, true));
    }
}

final class ReaderTipResponse extends RuntimeException
{
    public $data;
    public function __construct($code, $message, $data)
    {
        parent::__construct($message, $code);
        $this->data = $data;
    }
}
function app_api_ok($data = null, $msg = 'ok') { throw new ReaderTipResponse(1, $msg, $data); }
function app_api_fail($code, $msg, $data = null) { throw new ReaderTipResponse($code, $msg, $data); }

final class ReaderTipResult
{
    private $row;
    public function __construct($row) { $this->row = $row; }
    public function fetch_assoc()
    {
        return $this->row === null ? null : array_map(function ($value) { return $value === null ? null : (string) $value; }, $this->row);
    }
    public function free() { $this->row = null; }
}

final class ReaderTipDatabase
{
    public $tables = array('ay_member', 'ay_score_ticket_lock', 'ay_reader_tip_event', 'ay_tip_settlement', 'ay_score_ticket_member', 'ay_score_ticket_event', 'ay_login_score_claim');
    public $member = array('id' => 1, 'ucode' => 101, 'status' => 1, 'jinbi' => 1000, 'score' => 99);
    public $books = array(11 => 202, 12 => 203, 13 => 101);
    public $events = array();
    public $inTransaction = false;
    public $transactions = 0;
    public $rollbacks = 0;
    public $failLedger = false;
    public $failLock = false;
    private $snapshot;
    private $locked = false;
    private $lockInserted = false;

    public function begin()
    {
        tip_assert(false, $this->inTransaction, 'Transaction nesting');
        $this->transactions++;
        $this->inTransaction = true;
        $this->snapshot = array($this->member, $this->events);
    }
    public function commit()
    {
        tip_assert(true, $this->inTransaction, 'Commit needs transaction');
        $this->inTransaction = false;
        $this->locked = $this->lockInserted = false;
    }
    private function requireLock()
    {
        tip_assert(true, $this->inTransaction && $this->locked, 'Mutation and idempotency checks need member lock');
    }
    public function query($sql, $type = 'master')
    {
        tip_assert('master', $type, 'Read uses primary');
        if ($sql === 'ROLLBACK') {
            tip_assert(true, $this->inTransaction, 'Rollback needs transaction');
            list($this->member, $this->events) = $this->snapshot;
            $this->rollbacks++;
            return new ReaderTipResult(null);
        }
        if (strpos($sql, 'select count(*) as total from information_schema.TABLES') === 0) {
            preg_match('/TABLE_NAME in \(([^)]+)\)/', $sql, $m);
            $requested = explode(',', str_replace("'", '', $m[1]));
            return new ReaderTipResult(array('total' => count(array_intersect($this->tables, $requested))));
        }
        if ($sql === 'select ucode from ay_score_ticket_lock where ucode=101 for update') {
            tip_assert(true, $this->inTransaction && $this->lockInserted, 'Lock row upsert precedes FOR UPDATE');
            $this->locked = !$this->failLock;
            return new ReaderTipResult($this->locked ? array('ucode' => 101) : null);
        }
        if (preg_match("/^select payload_hash,coins,author_fen from ay_reader_tip_event where ucode=101 and request_id='([0-9a-f]{32})' limit 1$/D", $sql, $m)) {
            $this->requireLock();
            return new ReaderTipResult($this->events[$m[1]] ?? null);
        }
        if (preg_match('/^select b.id,b.uid from ay_content b inner join ay_member a on a.ucode=b.uid and a.status=1 where b.id=(\d+) and b.status=1 and b.uid>4 limit 1$/D', $sql, $m)) {
            $this->requireLock();
            return new ReaderTipResult(isset($this->books[$m[1]]) ? array('id' => $m[1], 'uid' => $this->books[$m[1]]) : null);
        }
        if (preg_match('/^select likes from ay_content where id=(\d+) limit 1$/D', $sql, $m)) {
            return new ReaderTipResult(isset($this->books[$m[1]]) ? array('likes' => 6) : null);
        }
        if ($sql === 'select score,jinbi from ay_member where ucode=101 limit 1') {
            return new ReaderTipResult(array('score' => $this->member['score'], 'jinbi' => $this->member['jinbi']));
        }
        if ($sql === 'select tickets_recommend,tickets_urge,tickets_monthly,checked_in_date from ay_score_ticket_member where ucode=101 limit 1') {
            return new ReaderTipResult(null);
        }
        if (preg_match('/^select coalesce\(sum\(coins\),0\) as coins from ay_reader_tip_event where book_id=(\d+)$/D', $sql, $m)) {
            $sum = 0;
            foreach ($this->events as $event) {
                if ($event['book_id'] === (int) $m[1]) { $sum += $event['coins']; }
            }
            return new ReaderTipResult(array('coins' => $sum));
        }
        throw new RuntimeException('Unexpected query ' . $sql);
    }
    public function all($sql, $type = null)
    {
        tip_assert(1, $type, 'Grouped reads use associative rows');
        if (strpos($sql, 'from ay_score_ticket_event where book_id=') !== false || strpos($sql, 'select sum(t.coins)') === 0) {
            return array();
        }
        throw new RuntimeException('Unexpected grouped query ' . $sql);
    }
    public function amd($sql)
    {
        tip_assert(true, $this->inTransaction, 'Writes need transaction');
        if (strpos($sql, 'insert into ay_score_ticket_lock (ucode,updated_at) values (101,') === 0) {
            $this->lockInserted = true;
            return 1;
        }
        $this->requireLock();
        if (preg_match('/^update ay_member set jinbi=jinbi-(\d+) where id=(\d+) and ucode=101 and status=1 and jinbi>=\1 limit 1$/D', $sql, $m)) {
            $amount = (int) $m[1];
            if ($this->member['id'] !== (int) $m[2] || $this->member['status'] !== 1 || $this->member['jinbi'] < $amount) { return 0; }
            $this->member['jinbi'] -= $amount;
            return 1;
        }
        if (preg_match("/^insert into ay_reader_tip_event \(ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at\) values \(101,'([0-9a-f]{32})','([0-9a-f]{64})',(\d+),(\d+),(\d+),'([0-9.]+)',(\d+),(\d+),'([^']+)'\)$/D", $sql, $m)) {
            if ($this->failLedger) { return 0; }
            tip_assert(false, isset($this->events[$m[1]]), 'Unique request ledger');
            $this->events[$m[1]] = array('payload_hash' => $m[2], 'book_id' => (int) $m[3], 'author_uid' => (int) $m[4], 'coins' => (int) $m[5], 'coin_rate' => $m[6], 'gross_fen' => (int) $m[7], 'author_fen' => (int) $m[8], 'created_at' => $m[9]);
            return 1;
        }
        throw new RuntimeException('Unexpected write ' . $sql);
    }
}

function reader_tip_request($db, $book = 11, $coins = 10, $request = null, $code = 1, $user = null)
{
    $request = $request ?? str_repeat('a', 32);
    try {
        sh_reader_tip_mutate($db, $user ?? array('id' => 1, 'ucode' => 101), $book, $coins, $request);
    } catch (ReaderTipResponse $response) {
        tip_assert($code, $response->getCode(), $response->getMessage());
        tip_assert(false, $db->inTransaction, 'Response must close transaction');
        return $response;
    }
    throw new RuntimeException('Missing terminating API response');
}

$rmb2jinbi = 3;
$db = new ReaderTipDatabase();
$response = reader_tip_request($db);
$event = $db->events[str_repeat('a', 32)];
tip_assert(990, $db->member['jinbi'], 'Debit requested live coins');
tip_assert(99, $db->member['score'], 'Score preserved');
tip_assert(333, $event['gross_fen'], 'Gross rounds to nearest fen');
tip_assert(267, $event['author_fen'], '80 percent calculated before rounding to fen');
tip_assert('3.000000', $event['coin_rate'], 'Rate captured with six decimals');
tip_assert(202, $event['author_uid'], 'Captured author retained');
tip_assert(10, $response->data['book']['tips']['coins'], 'Normal response includes book tip total');
tip_assert(6, $response->data['book']['recommend'], 'Tipping preserves the recommendation total');
$prior = array($db->member, $db->events);
$rmb2jinbi = 20;
$db->books[11] = 204;
reader_tip_request($db);
tip_assert($prior, array($db->member, $db->events), 'Replay preserves debit and ledger even after live rate and ownership change');
reader_tip_request($db, 11, 11, null, 409);
reader_tip_request($db, 12, 10, null, 409);
tip_assert($prior, array($db->member, $db->events), 'Conflicting amount and book preserve balances');
reader_tip_request($db, 11, 10, str_repeat('b', 32));
tip_assert('20.000000', $db->events[str_repeat('b', 32)]['coin_rate'], 'New request uses current live rate');
tip_assert(40, $db->events[str_repeat('b', 32)]['author_fen'], 'New rate applies 80 percent');
tip_assert(204, $db->events[str_repeat('b', 32)]['author_uid'], 'New request captures current owner');

foreach (array('insufficient', 'ledger', 'self', 'invalid-book', 'lock', 'inactive', 'identity') as $scenario) {
    $db = new ReaderTipDatabase();
    $book = 11;
    $user = null;
    $code = 409;
    if ($scenario === 'insufficient') { $db->member['jinbi'] = 9; }
    if ($scenario === 'ledger') { $db->failLedger = true; $code = 503; }
    if ($scenario === 'self') { $book = 13; }
    if ($scenario === 'invalid-book') { $book = 999; }
    if ($scenario === 'lock') { $db->failLock = true; $code = 503; }
    if ($scenario === 'inactive') { $db->member['status'] = 0; }
    if ($scenario === 'identity') { $user = array('id' => 2, 'ucode' => 101); }
    $prior = array($db->member, $db->events);
    reader_tip_request($db, $book, 10, null, $code, $user);
    tip_assert($prior, array($db->member, $db->events), $scenario . ' preserves state');
    tip_assert(1, $db->rollbacks, $scenario . ' rolls back');
}
foreach (array(array(0, 1, str_repeat('a', 32)), array(4294967296, 1, str_repeat('a', 32)), array(11, 0, str_repeat('a', 32)), array(11, -1, str_repeat('a', 32)), array(11, 1000001, str_repeat('a', 32)), array(11, '1.5', str_repeat('a', 32)), array(11, array(), str_repeat('a', 32)), array(11, 1, 'short'), array(11, 1, str_repeat('A', 32)), array(11, 1, array())) as $args) {
    $db = new ReaderTipDatabase();
    reader_tip_request($db, $args[0], $args[1], $args[2], 400);
    tip_assert(0, $db->transactions, 'Invalid arguments rejected before transaction');
}
foreach (array('ay_member', 'ay_score_ticket_lock', 'ay_reader_tip_event', 'ay_tip_settlement', 'ay_score_ticket_member', 'ay_score_ticket_event', 'ay_login_score_claim') as $table) {
    $db = new ReaderTipDatabase();
    $db->tables = array_diff($db->tables, array($table));
    reader_tip_request($db, 11, 10, null, 503);
    tip_assert(0, $db->transactions, 'Missing ' . $table . ' rejected before transaction');
}
foreach (array(0, -1, INF, NAN, 'bad', 0.0000001, 1000001) as $rate) {
    $db = new ReaderTipDatabase();
    $rmb2jinbi = $rate;
    reader_tip_request($db, 11, 10, null, 503);
    tip_assert(1000, $db->member['jinbi'], 'Invalid exchange config preserves coins');
    tip_assert(array(), $db->events, 'Invalid exchange config creates no ledger');
    tip_assert(1, $db->rollbacks, 'Invalid exchange config rolls back');
}
$rmb2jinbi = 6.1234567;
$db = new ReaderTipDatabase();
reader_tip_request($db, 11, 1);
tip_assert('6.123457', $db->events[str_repeat('a', 32)]['coin_rate'], 'Live fractional rate quantized to ledger precision');
tip_assert(16, $db->events[str_repeat('a', 32)]['gross_fen'], 'Fractional-rate gross rounding');
tip_assert(13, $db->events[str_repeat('a', 32)]['author_fen'], 'Fractional-rate author rounding');
fwrite(STDOUT, "PASS reader tipping transactional service regressions\n");
