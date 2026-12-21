<?php
// Run on a network-disabled MySQL test instance with an empty content_purchase_test database.
// php tests/content-purchase.php /tmp/shbook-schedule-mysql.XXXXXX/mysqld.sock
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
define('IS_INDEX', true);
$_SERVER['HTTP_HOST'] = 'fixture.invalid';
$_SERVER['SERVER_PORT'] = 80;
$PC_URL = 'http://fixture.invalid/';
$WAP_URL = 'http://fixture.invalid/wap/';
function is_https() { return false; }
set_error_handler(static function ($level, $message, $file) {
    return $file === ROOT_PATH.'/include/pbcode.fun.php' && $message === 'Undefined variable $x';
});
require ROOT_PATH.'/include/pbcode.fun.php';
restore_error_handler();
require ROOT_PATH.'/api/v1/app/pay.php';

class PurchaseTestResponse extends RuntimeException
{
    public $data;
    public function __construct(int $code, string $message, array $data = array())
    {
        parent::__construct($message, $code);
        $this->data = $data;
    }
}

function app_api_current_user($required) { return array('ucode' => 6, 'jinbi' => 50); }
function app_api_require_post() {}
function app_api_input($key, $default = '') { return $GLOBALS['purchaseInput'][$key] ?? $default; }
function app_api_text($value) { return $value; }
function app_api_ok($data, $msg) { throw new PurchaseTestResponse(0, $msg, $data); }
function app_api_fail($code, $msg, $data = array()) { throw new PurchaseTestResponse($code, $msg, $data); }
function session($key) { return $key === 'pboot_ucode' ? 6 : null; }
function get_datetime() { return '2030-01-01 09:00:00'; }
function escape_string($value) { return $value; }

function app_purchase(array $input): PurchaseTestResponse
{
    $GLOBALS['purchaseInput'] = $input;
    try {
        app_api_pay_subscribe();
    } catch (PurchaseTestResponse $response) {
        return $response;
    }
    throw new RuntimeException('No App response');
}

class PurchaseTestDb
{
    private $db;
    public $beforeWrite;
    public function __construct(string $socket)
    {
        $this->db = new mysqli('localhost', 'root', '', 'content_purchase_test', 0, $socket);
    }
    public function query($sql, $role = 'master', $dbname = null, $throw = false) { return $this->db->query($sql); }
    public function insertId() { return $this->db->insert_id; }
    public function amd($sql, $dbname = null, $throw = false)
    {
        if ($this->beforeWrite) {
            ($this->beforeWrite)($sql);
        }
        $this->query($sql);
        return $this->db->affected_rows;
    }
    public function value($sql) { return $this->query($sql)->fetch_row()[0]; }
}

function purchase_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$socket = realpath($argv[1] ?? '') ?: '';
if (!preg_match('~^/tmp/shbook-schedule-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('Provide the disposable MySQL instance socket');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dsql = new PurchaseTestDb($socket);
$chapter_jb = 7;
$free_chapter = 1;
$vip_all = '';
$vip_to_author = '50%';
$rmb2jinbi = 10;

if (($argv[2] ?? '') === 'race') {
    echo $dsql->value('select connection_id()'), "\n";
    echo json_encode(sh_purchase_content(6, 'jb', 1, (int) $argv[3], true)), "\n";
    exit;
}

function purchase_race(int $first, int $second): array
{
    global $dsql, $socket;
    $process = null;
    $pipes = array();
    $blocked = false;
    $dsql->beforeWrite = static function ($sql) use ($dsql, $socket, $second, &$process, &$pipes, &$blocked) {
        if (strpos($sql, 'insert into ay_member_buy') !== 0 || $process !== null) {
            return;
        }
        $process = proc_open(array(PHP_BINARY, __FILE__, $socket, 'race', (string) $second), array(1 => array('pipe', 'w')), $pipes);
        purchase_check(is_resource($process), 'Could not start a concurrent buyer');
        $id = (int) fgets($pipes[1]);
        $deadline = microtime(true) + 3;
        do {
            foreach ($dsql->query('show full processlist')->fetch_all(MYSQLI_ASSOC) as $connection) {
                if ((int) $connection['Id'] === $id && stripos((string) $connection['State'], 'user lock') !== false) {
                    $blocked = true;
                    return;
                }
            }
        } while (microtime(true) < $deadline);
    };
    try {
        $lead = sh_purchase_content(6, 'jb', 1, $first, true);
    } finally {
        $dsql->beforeWrite = null;
        if ($process) {
            $other = json_decode((string) fgets($pipes[1]), true);
            fclose($pipes[1]);
            purchase_check(proc_close($process) === 0, 'Concurrent buyer failed');
        }
    }
    purchase_check($blocked, 'Competing purchase did not wait for the shared DB lock');
    return array($lead, $other);
}

$schema = array(
    'ay_member' => 'ucode int primary key, status int default 1, jinbi int, score int',
    'ay_content' => 'id int primary key, title varchar(80), jifen int, gid int, uid int, status int default 1, num_dy int default 0, num_dy_first int default 0',
    'ay_article' => 'xid int primary key, id int, status int default 1, key (id,status,xid)',
    'ay_member_add_update' => 'idx int primary key, xid int',
    'ay_member_buy' => 'idx int auto_increment primary key, uid int, id int, xid int, jz int, lx int, create_time datetime, max_xid int, key (uid,id,xid)',
    'ay_gf_subscription_event' => 'buy_idx int primary key, book_id int, author_uid int, coin_amount int, coin_rate decimal(12,6), gross_rmb decimal(16,8), create_time datetime',
);
purchase_check($dsql->query('show tables')->num_rows === 0, 'Test database must be empty');
$created = array();
try {
    foreach ($schema as $table => $columns) {
        $dsql->query("create table $table ($columns) engine=InnoDB");
        $created[] = $table;
    }
    $dsql->query("insert into ay_content (id,title,jifen,gid,uid) values (1,'Book',4,1,5),(2,'Free book',0,0,0)");
    $dsql->query('insert into ay_article (xid,id) values (10,1),(20,1),(30,1),(31,2)');
    $dsql->query('insert into ay_member (ucode,jinbi,score) values (5,0,0),(6,50,30)');

    purchase_check(app_purchase(array('book_id' => 1, 'chapter_id' => 'bad'))->getCode() === 400, 'Malformed chapter must not buy the whole book');
    purchase_check(app_purchase(array('bookId' => 2))->data['free'] && app_purchase(array('bookId' => 1, 'chapterId' => 10))->data['free'], 'Free books and chapters cannot debit');
    purchase_check(app_purchase(array('book_id' => 1, 'chapter_id' => 31))->getCode() === 404, 'Unrelated chapter cannot be purchased');

    list($first, $duplicate) = purchase_race(20, 20);
    purchase_check($first['status'] === 'purchased' && $first['balance'] === 43 && $duplicate['status'] === 'already' && $duplicate['balance'] === 43, 'Repeated chapter must only debit once');
    purchase_check((int) $dsql->value('select count(*) from ay_member_buy') === 1 && (int) $dsql->value('select jinbi from ay_member where ucode=5') === 4, 'Duplicate must not create a receipt or author credit');
    list($full, $duplicate) = purchase_race(0, 0);
    purchase_check($full['status'] === 'purchased' && $full['jinbi_cost'] === 7 && $duplicate['status'] === 'already' && $duplicate['balance'] === 36, 'Repeated full-book purchase must only charge for the remaining chapter');

    $dsql->query('insert into ay_article (xid,id) values (40,1),(50,1),(60,1),(61,2)');
    list($chapter, $topUp) = purchase_race(50, 0);
    purchase_check($chapter['status'] === 'purchased' && $chapter['balance'] === 29 && $topUp['status'] === 'purchased' && $topUp['jinbi_cost'] === 14 && $topUp['balance'] === 15, 'A chapter purchase racing a full-book purchase must not double-charge that chapter');
    purchase_check((int) $dsql->value('select max(max_xid) from ay_member_buy where xid=0') === 60, 'Top-up watermark must be the latest published chapter of this book');
    purchase_check(app_purchase(array('bookId' => 1, 'chapterId' => 60))->data['already'], 'App must return JSON already for a chapter covered by the full book');
    purchase_check((int) $dsql->value('select count(*) from ay_gf_subscription_event') === 4, 'Author settlement must only record committed purchases');

    $dsql->query('insert into ay_article (xid,id) values (70,1)');
    $dsql->query('insert into ay_article (xid,id) values (71,1),(72,1)');
    $insufficient = app_purchase(array('book_id' => 1));
    purchase_check($insufficient->getCode() === 402 && $insufficient->data['need_jinbi'] === 21 && $insufficient->data['balance'] === 15, 'Low balance must use the exact locked quote');
    $dsql->query("create trigger purchase_failure before insert on ay_member_buy for each row signal sqlstate '45000' set message_text='fixture insert failure'");
    try {
        $failed = app_purchase(array('book_id' => 1, 'chapter_id' => 70));
        purchase_check($failed->getCode() === 503 && (int) $dsql->value('select jinbi from ay_member where ucode=6') === 15, 'A failed receipt insert must roll back the InnoDB debit');
        purchase_check((int) $dsql->value('select count(*) from ay_member_buy') === 4 && (int) $dsql->value('select count(*) from ay_gf_subscription_event') === 4, 'A failed purchase must not create an entitlement or author settlement');
        $dsql->query('alter table ay_member_buy engine=MyISAM');
        purchase_check(app_purchase(array('book_id' => 1, 'chapter_id' => 70))->getCode() === 503 && (int) $dsql->value('select jinbi from ay_member where ucode=6') === 15, 'App must fail closed on a MyISAM ledger');
        purchase_check(app_purchase(array('book_id' => 1))->getCode() === 503, 'App must not request a recharge when transactional storage is unavailable');
        purchase_check(dycontent('jb', 1, 70) === false && (int) $dsql->value('select jinbi from ay_member where ucode=6') === 15, 'A failed MyISAM WAP receipt must refund the debit');
    } finally {
        $dsql->query('drop trigger purchase_failure');
    }
    purchase_check(dycontent('jb', 1, 70) === '1{697}Book{697}4{697}7{697}2030-01-01 09:00:00', 'WAP legacy receipt must work on the MyISAM ledger');
    purchase_check((int) $dsql->value('select jinbi from ay_member where ucode=6') === 8, 'WAP receipt must match the balance');
    $dsql->query("insert into ay_member_buy (uid,id,xid,jz,lx,create_time,max_xid) values (6,1,0,7,1,'2030-01-01',null)");
    purchase_check(app_purchase(array('book_id' => 1))->data['already'] && app_purchase(array('book_id' => 1, 'chapter_id' => 72))->data['already'], 'Historical unbounded coverage must remain permanent');
    echo "Content purchase regression checks passed\n";
} finally {
    foreach (array_reverse($created) as $table) {
        $dsql->query("drop table $table");
    }
}
