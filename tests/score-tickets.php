<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('IS_INDEX', true);
require dirname(__DIR__) . '/api/v1/app/score-tickets.php';

function check_tickets($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected " . var_export($expected, true) . "\nActual " . var_export($actual, true));
    }
}

// The real API helpers exit. Throw a dedicated response to stop execution at the same point.
final class ScoreTicketResponse extends RuntimeException
{
    public $data;

    public function __construct($code, $message, $data)
    {
        parent::__construct($message, $code);
        $this->data = $data;
    }
}

function app_api_ok($data = null, $msg = 'ok') { throw new ScoreTicketResponse(1, $msg, $data); }
function app_api_fail($code, $msg, $data = null) { throw new ScoreTicketResponse($code, $msg, $data); }
function app_api_current_user($required = true) { return $GLOBALS['ticketUser']; }
function app_api_body() { return $GLOBALS['ticketBody']; }
function app_api_require_post()
{
    if ($GLOBALS['ticketMethod'] !== 'POST') {
        app_api_fail(405, 'POST required');
    }
}

final class ScoreTicketResult
{
    private $row;

    public function __construct(?array $row)
    {
        $this->row = $row;
    }

    public function fetch_assoc(): ?array
    {
        // mysqli ordinarily represents numeric columns as strings.
        return $this->row === null ? null : array_map(static function ($value) {
            return $value === null ? null : (string) $value;
        }, $this->row);
    }

    public function free(): void
    {
        $this->row = null;
    }
}

// This fake accepts only the SQL used by the shared service and performs all writes in memory.
final class ScoreTicketDatabase
{
    public $tables = ['ay_score_ticket_member', 'ay_score_ticket_event', 'ay_score_ticket_lock', 'ay_login_score_claim', 'ay_member'];
    public $members = [101 => ['id' => 1, 'status' => 1, 'score' => 605, 'jinbi' => 1000], 202 => ['id' => 2, 'status' => 1, 'score' => 10, 'jinbi' => 1000]];
    public $tickets = [];
    public $events = [];
    public $claims = [];
    public $transactions = 0;
    public $commits = 0;
    public $inTransaction = false;
    public $failEventWrite = false;
    private $snapshot;
    private $lockRow;
    private $lockedMember;
    private $books = [11 => 1, 12 => 1, 13 => 0];

    public function begin(): void
    {
        check_tickets(false, $this->inTransaction, 'Transactions must not nest');
        $this->inTransaction = true;
        $this->transactions++;
        $this->snapshot = [$this->members, $this->tickets, $this->events, $this->claims];
    }

    public function commit(): void
    {
        check_tickets(true, $this->inTransaction, 'Commit requires an open transaction');
        check_tickets($this->lockRow, $this->lockedMember, 'The upserted lock row must have been selected FOR UPDATE');
        $this->lockRow = $this->lockedMember = null;
        $this->inTransaction = false;
        $this->commits++;
    }

    private function requireLock(int $ucode): void
    {
        check_tickets($ucode, $this->lockedMember, 'Member lock must precede the reward operation');
    }

    public function query($sql, $type = 'master'): ScoreTicketResult
    {
        check_tickets('master', $type, 'Single-row reads use the primary connection');
        if ($sql === 'ROLLBACK') {
            [$this->members, $this->tickets, $this->events, $this->claims] = $this->snapshot;
            return new ScoreTicketResult(null);
        }
        return new ScoreTicketResult($this->selectRow($sql));
    }

    private function selectRow(string $sql): ?array
    {
        if (preg_match("/^select count\(\*\) as total from information_schema\.TABLES where TABLE_SCHEMA=database\(\) and TABLE_NAME in \(([^)]+)\) and TABLE_TYPE='BASE TABLE' and ENGINE='InnoDB'$/D", $sql, $m)) {
            $requested = explode(',', str_replace("'", '', $m[1]));
            return ['total' => count(array_intersect($this->tables, $requested))];
        }
        if (preg_match('/^select ucode from ay_score_ticket_lock where ucode=(\d+) for update$/D', $sql, $m)) {
            check_tickets(true, $this->inTransaction, 'FOR UPDATE requires an open transaction');
            check_tickets((int) $m[1], $this->lockRow, 'The lock row must be upserted before selecting it');
            $this->lockedMember = (int) $m[1];
            return ['ucode' => $this->lockedMember];
        }
        if (preg_match('/^select score,jinbi from ay_member where ucode=(\d+) limit 1$/D', $sql, $m)) {
            return isset($this->members[$m[1]]) ? ['score' => $this->members[$m[1]]['score'], 'jinbi' => $this->members[$m[1]]['jinbi']] : null;
        }
        if (preg_match('/^select score from ay_member where id=(\d+) and ucode=(\d+) and status=1 limit 1$/D', $sql, $m)) {
            $this->requireLock((int) $m[2]);
            $member = $this->members[$m[2]] ?? null;
            return $member && $member['id'] === (int) $m[1] && $member['status'] === 1 ? ['score' => $member['score']] : null;
        }
        if (preg_match('/^select tickets_recommend,tickets_urge,tickets_monthly,checked_in_date from ay_score_ticket_member where ucode=(\d+) limit 1$/D', $sql, $m)) {
            return $this->tickets[$m[1]] ?? null;
        }
        if (preg_match('/^select checked_in_date from ay_score_ticket_member where ucode=(\d+) limit 1 for update$/D', $sql, $m)) {
            $this->requireLock((int) $m[1]);
            return isset($this->tickets[$m[1]]) ? ['checked_in_date' => $this->tickets[$m[1]]['checked_in_date']] : null;
        }
        if (preg_match('/^select `(tickets_\w+)` as quantity from ay_score_ticket_member where ucode=(\d+) for update$/D', $sql, $m)) {
            $this->requireLock((int) $m[2]);
            return isset($this->tickets[$m[2]]) ? ['quantity' => $this->tickets[$m[2]][$m[1]]] : null;
        }
        if (preg_match("/^select id,action,ticket_type,book_id,payload_hash from ay_score_ticket_event where ucode=(\d+) and request_id='([0-9a-f]+)' limit 1$/D", $sql, $m)) {
            $this->requireLock((int) $m[1]);
            return $this->events[$m[1]][$m[2]] ?? null;
        }
        if (preg_match('/^select id from ay_content where status=1 and id=(\d+) limit 1$/D', $sql, $m)) {
            return ($this->books[$m[1]] ?? 0) === 1 ? ['id' => $m[1]] : null;
        }
        if (preg_match('/^select likes from ay_content where id=(\d+) limit 1$/D', $sql, $m)) {
            return isset($this->books[$m[1]]) ? ['likes' => (int) $m[1] === 12 ? 6 : 0] : null;
        }
        throw new RuntimeException('Unexpected query: ' . $sql);
    }

    public function all($sql, $type = null): array
    {
        check_tickets(1, $type, 'Grouped reads request associative rows');
        if (!preg_match("/^select ticket_type,\s*sum\(case when ticket_type='monthly' and created_at>='[^']+' and created_at<'[^']+' then 1\s+when ticket_type<>'monthly' then 1 else 0 end\) as total\s+from ay_score_ticket_event where book_id=(\d+) and action='vote' group by ticket_type$/D", $sql, $m)) {
            throw new RuntimeException('Unexpected grouped query: ' . $sql);
        }
        $counts = [];
        foreach ($this->events as $memberEvents) {
            foreach ($memberEvents as $event) {
                if ($event['book_id'] === (int) $m[1] && $event['action'] === 'vote') {
                    $type = $event['ticket_type'];
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                }
            }
        }
        $rows = [];
        foreach ($counts as $type => $total) {
            $rows[] = ['ticket_type' => $type, 'total' => (string) $total];
        }
        return $rows;
    }

    public function amd($sql): int
    {
        check_tickets(true, $this->inTransaction, 'Reward writes require an open transaction');
        if (preg_match("/^insert into ay_score_ticket_lock \(ucode,updated_at\) values \((\d+),'[^']+'\) on duplicate key update updated_at=values\(updated_at\)$/D", $sql, $m)) {
            $this->lockRow = (int) $m[1];
            return 1;
        }
        if (preg_match("/^insert ignore into ay_login_score_claim \(ucode,claim_date,score,created_at\) values \((\d+),'([^']+)',(\d+),'[^']+'\)$/D", $sql, $m)) {
            [, $ucode, $day, $score] = $m;
            $this->requireLock((int) $ucode);
            if (isset($this->claims[$ucode][$day])) {
                return 0;
            }
            $this->claims[$ucode][$day] = (int) $score;
            return 1;
        }
        if (preg_match('/^update ay_member set score=score([+-]\\d+) where id=(\\d+) and ucode=(\\d+)( and status=1)?(?: and score>=(\\d+))? limit 1$/D', $sql, $m)) {
            [, $delta, $id, $ucode] = $m;
            $this->requireLock((int) $ucode);
            $member = $this->members[$ucode] ?? null;
            if (!$member || $member['id'] !== (int) $id || (!empty($m[4]) && $member['status'] !== 1) || $member['score'] < (int) ($m[5] ?? 0)) return 0;
            $this->members[$ucode]['score'] += (int) $delta;
            return 1;
        }
        if (preg_match('/^update ay_member set (score|jinbi)=\\1-([0-9]+) where id=(\\d+) and ucode=(\\d+) and status=1 and \\1>=([0-9]+) limit 1$/D', $sql, $m)) {
            [, $balance, $cost, $id, $ucode, $required] = $m;
            $this->requireLock((int) $ucode);
            $member = $this->members[$ucode] ?? null;
            if (!$member || $member['id'] !== (int) $id || $member['status'] !== 1 || $member[$balance] < (int) $required) return 0;
            $this->members[$ucode][$balance] -= (int) $cost;
            return 1;
        }
        if (preg_match("/^insert into ay_score_ticket_member \\(ucode,`(tickets_\\w+)`,updated_at\\) values \\((\\d+),1,'[^']+'\\) on duplicate key update `\\1`=`\\1`\\+1,updated_at=values\\(updated_at\\)$/D", $sql, $m)) {
            $ucode = (int) $m[2]; $this->requireLock($ucode);
            $this->tickets[$ucode] = $this->tickets[$ucode] ?? array_fill_keys(['tickets_recommend', 'tickets_urge', 'tickets_monthly'], 0) + ['checked_in_date' => null];
            $this->tickets[$ucode][$m[1]]++;
            return 1;
        }
        if (preg_match("/^insert into ay_score_ticket_member \(ucode,(checked_in_date,)?updated_at\) values \((\d+),(?:'([^']+)',)?'[^']+'\) on duplicate key update (checked_in_date=values\(checked_in_date\),)?updated_at=values\(updated_at\)$/D", $sql, $m)) {
            $ucode = (int) $m[2];
            $this->requireLock($ucode);
            $existing = isset($this->tickets[$ucode]);
            $this->tickets[$ucode] = $this->tickets[$ucode] ?? array_fill_keys(['tickets_recommend', 'tickets_urge', 'tickets_monthly'], 0) + ['checked_in_date' => null];
            if ($m[1] && (!$existing || !empty($m[4]))) {
                $this->tickets[$ucode]['checked_in_date'] = $m[3];
            }
            return $existing ? 2 : 1;
        }
        if (preg_match("/^update ay_score_ticket_member set `(tickets_\w+)`=`\\1`([+-]1),updated_at='[^']+' where ucode=(\d+)( and `\\1`>0)? limit 1$/D", $sql, $m)) {
            [, $column, $delta, $ucode] = $m;
            $this->requireLock((int) $ucode);
            if (!isset($this->tickets[$ucode]) || (!empty($m[4]) && $this->tickets[$ucode][$column] === 0)) {
                return 0;
            }
            $this->tickets[$ucode][$column] += (int) $delta;
            return 1;
        }
        if (preg_match("/^insert into ay_score_ticket_event \\(ucode,request_id,action,payload_hash,ticket_type,book_id,score_delta,ticket_delta,created_at(?:,coin_delta)?\\) values \\((\\d+), '([0-9a-f]{32})', '(\\w+)', '([0-9a-f]{64})', '(\\w+)', (\\d+), (-?\\d+), (-?\\d+), '[^']+'(?:,(-?\\d+))?\\)$/D", $sql, $m)) {
            [, $ucode, $request, $action, $hash, $type, $book, $score, $quantity] = $m;
            $this->requireLock((int) $ucode);
            check_tickets(false, isset($this->events[$ucode][$request]), 'Event request ID is unique per member');
            if ($this->failEventWrite) return 0;
            $this->events[$ucode][$request] = ['action' => $action, 'payload_hash' => $hash, 'ticket_type' => $type,
                'book_id' => (int) $book, 'score_delta' => (int) $score, 'ticket_delta' => (int) $quantity, 'coin_delta' => (int) ($m[9] ?? 0)];
            return 1;
        }
        throw new RuntimeException('Unexpected write: ' . $sql);
    }
}

function ticket_response(callable $handler, int $code): ScoreTicketResponse
{
    global $dsql;
    try {
        $handler();
    } catch (ScoreTicketResponse $response) {
        check_tickets($code, $response->getCode(), $response->getMessage());
        check_tickets(false, $dsql->inTransaction, 'The request must finish its transaction before responding');
        return $response;
    }
    throw new RuntimeException('Handler returned without an API response');
}

function ticket_request(string $handler, array $body = [], int $code = 1, string $method = 'POST'): ScoreTicketResponse
{
    $GLOBALS['ticketBody'] = $body;
    $GLOBALS['ticketMethod'] = $method;
    return ticket_response($handler, $code);
}

$dsql = new ScoreTicketDatabase();
$ticketUser = ['id' => 1, 'ucode' => 101];
$zero = ['recommend' => 0, 'urge' => 0, 'monthly' => 0];
$costs = ['recommend' => 10, 'urge' => 100, 'monthly' => 500];
$today = sh_score_ticket_now('Y-m-d');
$yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');

// Check each migration dependency separately. The SQL file is reviewed separately for DDL and indexes.
$tables = $dsql->tables;
foreach ($tables as $missing) {
    $dsql->tables = array_diff($tables, [$missing]);
    ticket_request('app_api_score_wallet', [], 503, 'GET');
    ticket_request('app_api_score_checkin', [], 503);
    check_tickets(false, sh_score_ticket_login_claim($dsql, 101, 1, 5), 'Login reward is skipped when ' . $missing . ' is missing');
}
check_tickets(0, $dsql->transactions, 'Missing migrations must stop writes before a transaction starts');
$dsql->tables = $tables;

$wallet = ticket_request('app_api_score_wallet', [], 1, 'GET')->data;
check_tickets(['wallet' => ['score' => 605, 'coins' => 1000, 'tickets' => $zero, 'checked_in' => false], 'book' => $zero, 'costs' => $costs, 'cost_currencies' => ['recommend' => 'score', 'urge' => 'score', 'monthly' => 'coins'], 'reward' => null], $wallet, 'Legacy account starts with its existing score and empty inventory');
$claimStart = $dsql->transactions;
check_tickets(false, sh_score_ticket_login_claim($dsql, 101, 1, 0), 'Zero login reward is ignored');
check_tickets(false, sh_score_ticket_login_claim($dsql, 0, 1, 5), 'Invalid login member code is ignored');
check_tickets($claimStart, $dsql->transactions, 'Invalid claims do not start a transaction');
$dsql->claims[101][$yesterday] = 5;
check_tickets(true, sh_score_ticket_login_claim($dsql, 101, 1, 5), 'A prior-day login claim allows a new claim today');
check_tickets(false, sh_score_ticket_login_claim($dsql, 101, 1, 99), 'Repeated login on the same day does not award more points');
check_tickets(true, sh_score_ticket_login_claim($dsql, 202, 2, 5), 'A second member can claim on the same day');
check_tickets([101 => [$yesterday => 5, $today => 5], 202 => [$today => 5]], $dsql->claims, 'Login claim ledger has one entry per member and date');
check_tickets(610, $dsql->members[101]['score'], 'Login points are credited exactly once');
check_tickets(15, $dsql->members[202]['score'], 'Login points are credited to the matching member');

$checkedIn = ticket_request('app_api_score_checkin')->data;
check_tickets(['action' => 'checkin', 'score' => 50], $checkedIn['reward'], 'Check-in awards 50 points');
check_tickets(['score' => 660, 'coins' => 1000, 'tickets' => $zero, 'checked_in' => true], $checkedIn['wallet'], 'Check-in returns updated wallet and daily status');
check_tickets($today, $dsql->tickets[101]['checked_in_date'], 'Check-in stores the site date');
$duplicate = ticket_request('app_api_score_checkin', [], 409)->data;
check_tickets($checkedIn['wallet'], $duplicate['wallet'], 'Duplicate check-in preserves the wallet');
check_tickets(null, $duplicate['reward'], 'Duplicate check-in has no reward');
$dsql->tickets[101]['checked_in_date'] = $yesterday;
check_tickets(false, ticket_request('app_api_score_wallet', [], 1, 'GET')->data['wallet']['checked_in'], 'Yesterday’s check-in is not current');
check_tickets(710, ticket_request('app_api_score_checkin')->data['wallet']['score'], 'A prior-day check-in allows another award');

$balance = ['score' => 710, 'coins' => 1000];
$inventory = $zero;
$requestIds = ['recommend' => str_repeat('a', 32), 'urge' => str_repeat('b', 32), 'monthly' => str_repeat('c', 32)];
foreach ($costs as $type => $cost) {
    $body = ['type' => $type, 'request_id' => $requestIds[$type], 'currency' => $type === 'monthly' ? 'coins' : 'score'];
    $currency = $body['currency'];
    $balance[$currency] -= $cost;
    $inventory[$type]++;
    $exchange = ticket_request('app_api_score_exchange', $body)->data;
    check_tickets($balance + ['tickets' => $inventory, 'checked_in' => true], $exchange['wallet'], 'Exchange debits the price and adds one ' . $type . ' ticket');
    check_tickets(['action' => 'exchange', 'type' => $type, 'tickets' => 1, $currency => -$cost], $exchange['reward'], 'Exchange reports the price paid');
    $event = $dsql->events[101][$requestIds[$type]];
    check_tickets(['exchange', $type, 0, $currency === 'score' ? -$cost : 0, $currency === 'coins' ? -$cost : 0, 1], [$event['action'], $event['ticket_type'], $event['book_id'], $event['score_delta'], $event['coin_delta'], $event['ticket_delta']], 'Exchange is recorded in the ledger');
    $replay = ticket_request('app_api_score_exchange', $body)->data;
    check_tickets($exchange['wallet'], $replay['wallet'], 'Replayed exchange does not change the wallet');
    check_tickets(null, $replay['reward'], 'Replayed exchange does not return a second reward');
}
check_tickets(3, count($dsql->events[101]), 'Each successful exchange writes one event');
check_tickets(['tickets' => $inventory, 'wallet' => $exchange['wallet']], ticket_request('app_api_score_inventory', [], 1, 'GET')->data, 'Inventory endpoint agrees with the wallet');
$tooExpensive = ['type' => 'monthly', 'request_id' => str_repeat('d', 32)];
check_tickets($exchange['wallet'], ticket_request('app_api_score_exchange', $tooExpensive, 409)->data['wallet'], 'Legacy monthly exchange cannot spend coins');
check_tickets($exchange['wallet'], ticket_request('app_api_score_exchange', $tooExpensive + ['currency' => 'score'], 409)->data['wallet'], 'A points-priced monthly exchange cannot spend coins');
$dsql->members[101]['jinbi'] = 499;
check_tickets(499, ticket_request('app_api_score_exchange', $tooExpensive + ['currency' => 'coins'], 409)->data['wallet']['coins'], 'Insufficient coins preserve the balance');
$dsql->members[101]['jinbi'] = 500;
check_tickets(false, isset($dsql->events[101][$tooExpensive['request_id']]), 'A failed exchange does not consume its request ID');
$dsql->failEventWrite = true;
$failedWrite = $tooExpensive + ['currency' => 'coins'];
ticket_request('app_api_score_exchange', $failedWrite, 503);
$dsql->failEventWrite = false;
check_tickets($exchange['wallet'], ticket_request('app_api_score_wallet', [], 1, 'GET')->data['wallet'], 'A ledger write failure rolls back the coin debit and ticket credit');
check_tickets(false, isset($dsql->events[101][$failedWrite['request_id']]), 'Rolled-back exchange can be retried');
$recommend = ['type' => 'recommend', 'request_id' => $requestIds['recommend']];
ticket_request('app_api_score_exchange', ['type' => 'urge'] + $recommend, 409);
ticket_request('app_api_ticket_redeem', ['book_id' => 11] + $recommend, 409);
check_tickets($exchange['wallet'], ticket_request('app_api_score_wallet', [], 1, 'GET')->data['wallet'], 'Conflicting reuses of an exchange ID leave the wallet intact');

$bookCounts = $zero;
foreach (['recommend' => '1', 'urge' => '2', 'monthly' => '3'] as $type => $digit) {
    $vote = ['type' => $type, 'book_id' => '11', 'request_id' => str_repeat($digit, 32)];
    if ($type === 'monthly') {
        $dsql->failEventWrite = true;
        ticket_request('app_api_ticket_redeem', $vote, 503);
        $dsql->failEventWrite = false;
        check_tickets($inventory, ticket_request('app_api_score_inventory', [], 1, 'GET')->data['tickets'], 'A vote ledger write failure rolls back ticket consumption');
        check_tickets($bookCounts, sh_score_ticket_book_counts($dsql, 11), 'A rolled-back vote does not change book counts');
        check_tickets(false, isset($dsql->events[101][$vote['request_id']]), 'A rolled-back vote leaves no ledger event and can be retried');
    }
    $inventory[$type]--;
    $bookCounts[$type]++;
    $result = ticket_request('app_api_ticket_redeem', $vote)->data;
    check_tickets($balance + ['tickets' => $inventory, 'checked_in' => true], $result['wallet'], 'Voting consumes one ticket without spending score');
    check_tickets($bookCounts, $result['book'], 'Voting increments the matching book count');
    check_tickets(['action' => 'vote', 'type' => $type, 'tickets' => -1, 'book_id' => 11], $result['reward'], 'Voting reports the ticket and book');
    $event = $dsql->events[101][$vote['request_id']];
    check_tickets(['vote', $type, 11, 0, -1], [$event['action'], $event['ticket_type'], $event['book_id'], $event['score_delta'], $event['ticket_delta']], 'Vote is recorded in the ledger');
    check_tickets(array_replace($result, ['reward' => null]), ticket_request('app_api_ticket_redeem', $vote)->data, 'Replayed vote succeeds even after spending the last ticket');
    ticket_request('app_api_ticket_redeem', ['book_id' => 12] + $vote, 409);
    $emptyVote = ['request_id' => str_repeat($digit, 31) . 'f'] + $vote;
    $emptyResult = ticket_request('app_api_ticket_redeem', $emptyVote, 409)->data;
    check_tickets(array_replace($result, ['reward' => null]), $emptyResult, 'A fresh vote with no inventory returns the current wallet and book counts');
    check_tickets(false, isset($dsql->events[101][$emptyVote['request_id']]), 'A failed vote does not consume its request ID');
}
check_tickets(6, count($dsql->events[101]), 'Retries and conflicts leave a single event for each successful action');
check_tickets($zero, sh_score_ticket_book_counts($dsql, 12), 'Votes do not change other books');
check_tickets(6, sh_score_ticket_book_support($dsql, 12)['recommend'], 'Public recommendations include historical likes');
check_tickets($inventory, ticket_request('app_api_score_inventory', [], 1, 'GET')->data['tickets'], 'Inventory reflects all votes');

// Request IDs are scoped to accounts even though book totals are shared.
$ticketUser = ['id' => 2, 'ucode' => 202];
check_tickets(5, ticket_request('app_api_score_exchange', $recommend)->data['wallet']['score'], 'A different member can use the same exchange ID');
$secondVote = ['type' => 'recommend', 'book_id' => 11, 'request_id' => str_repeat('1', 32)];
check_tickets(['recommend' => 2, 'urge' => 1, 'monthly' => 1], ticket_request('app_api_ticket_redeem', $secondVote)->data['book'], 'Different members’ votes contribute to the same book');
check_tickets(600, $dsql->members[101]['score'], 'A second member’s exchange leaves the first member’s score intact');
$ticketUser = ['id' => 1, 'ucode' => 101];

$beforeInvalid = [$dsql->members, $dsql->tickets, $dsql->events, $dsql->claims, $dsql->transactions];
foreach ([['type' => 'other'], ['type' => ['recommend']], ['request_id' => ''], ['request_id' => str_repeat('A', 32)], ['request_id' => $recommend['request_id'] . "\n"]] as $bad) {
    ticket_request('app_api_score_exchange', $bad + $recommend, 400);
}
foreach ([null, [], 0, -1, '1.5', '4294967296'] as $badBook) {
    ticket_request('app_api_ticket_redeem', ['book_id' => $badBook] + $recommend, 400);
}
foreach ([13, 99] as $unavailableBook) {
    ticket_request('app_api_ticket_redeem', ['book_id' => $unavailableBook] + $recommend, 404);
}
ticket_request('app_api_score_exchange', $recommend, 405, 'GET');
ticket_response(static function () use ($dsql, $ticketUser) {
    sh_score_ticket_mutate($dsql, $ticketUser, 'unknown', 'recommend', 0, str_repeat('9', 32));
}, 400);
check_tickets($beforeInvalid, [$dsql->members, $dsql->tickets, $dsql->events, $dsql->claims, $dsql->transactions], 'Invalid requests never start a transaction or change state');
check_tickets($dsql->transactions, $dsql->commits, 'Every started transaction was committed');

echo "Score ticket state, rewards, idempotency, and request validation passed.\n";
