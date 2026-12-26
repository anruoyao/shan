<?php
declare(strict_types=1);

// Run against an empty, disposable author_chapter_test database on a local Unix socket.
if (PHP_SAPI !== 'cli') exit;
$socket = realpath($argv[1] ?? '') ?: '';
if (!preg_match('~^/tmp/shbook-author-check\.[a-zA-Z0-9]+/mysql/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('必须指定本地隔离测试容器的临时 Unix socket');
}
define('IS_INDEX', true);
define('ROOT_PATH', dirname(__DIR__));
function is_mobile() { return false; }
function ico($value, $mode) { return $value; }
require ROOT_PATH . '/include/member/include/member.fun.php';
require ROOT_PATH . '/include/member/include/author-analytics.fun.php';
require ROOT_PATH . '/include/app-channel.fun.php';
require ROOT_PATH . '/wap/include/reader-ui.fun.php';
require ROOT_PATH . '/api/v1/app/bootstrap.php';
require ROOT_PATH . '/api/v1/app/author.php';

function check_read(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function scanned_rows(mysqli $db): int
{
    $rows = $db->query("show session status like 'Handler_read_%'")->fetch_all(MYSQLI_ASSOC);
    return (int) array_sum(array_column($rows, 'Value'));
}

function read_work(array $query, int $uid = 11): array
{
    $_GET = $query + array('book_id' => '42');
    return app_api_author_book_detail($uid, array('sign' => 2));
}

function reject_read(int $code, array $query, int $uid = 11): void
{
    try {
        read_work($query, $uid);
    } catch (AppApiAuthorException $e) {
        check_read($e->getCode() === $code, 'Unexpected error: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '', 'author_chapter_test', 0, $socket);
$db->set_charset('utf8mb4');
$dsql = new class($db) {
    public array $bodyRows = array();
    public int $queries = 0;
    public function __construct(private mysqli $db) {}
    public function query(string $sql, string $connection = 'master'): mysqli_result
    {
        check_read($connection === 'master' && preg_match('/^(select|show) /i', $sql) === 1, 'Read-only master queries only');
        ++$this->queries;
        $result = $this->db->query($sql);
        if (str_contains($sql, 'a.content')) $this->bodyRows[] = $result->num_rows;
        return $result;
    }
};

// Reproduce the legacy index order; don't give the test a faster id-leading index.
$db->query('create temporary table ay_content (id int primary key, uid int, gtype int, status int, subscode varchar(100),
    mcode int default 18, title varchar(100) default "作品", scode int default 8, key(status,uid,id), ucode int,
    description text, ico varchar(100), update_time datetime, author varchar(100), subtitle int, tags varchar(100))');
$db->query('create temporary table ay_article (xid int unsigned primary key, id int unsigned, status tinyint unsigned not null,
    xtitle varchar(100) default "章", content mediumtext, writing_words int default 9999, updated_at datetime, key(status,id,xid))');
$db->query('create temporary table ay_member_add_update (idx int auto_increment primary key, xid int, update_time datetime)');
$db->query('create temporary table ay_content_sort (id int, scode int, pcode int, name varchar(100), status int, mcode int, sorting int)');
$db->query("insert into ay_content (id,uid,gtype,status,subscode) values
    (42,11,4,1,50000),(43,11,4,2,90),(44,11,4,0,700),(45,11,2,1,91),(46,11,4,3,95),(47,12,4,1,92),(48,11,4,1,93)");
$db->query("insert into ay_article(xid,id,status,content,updated_at) values
    (10,42,4,'不计','2026-12-19'),(12,42,2,'<p>甲&amp;乙<br> 123</p>','2026-12-20'),(20,42,0,'甲　乙','2026-12-21'),
    (31,42,3,'约稿','2026-12-22'),(32,43,1,'https://example.invalid/unavailable',null),
    (34,47,1,'其他作者',null),(35,48,1,'{697}1,2',null),(36,48,1,null,null),(37,43,7,'历史状态',null)");
$db->query("insert into ay_member_add_update (xid,update_time) values (31,'2027-01-01'),(31,'2027-01-02')");
$CHAPTER_HTMLTXT = dirname($socket) . '/empty-legacy-root';

foreach (array(array('chapter_limit' => '0'), array('chapter_limit' => '101'), array('chapter_limit' => array(1)),
    array('chapter_before' => '20'), array('chapter_limit' => 1, 'chapter_before' => '-1'),
    array('include_chapters' => 'no'), array('include_chapters' => 0, 'chapter_limit' => 1)) as $bad) {
    reject_read(400, $bad);
}
reject_read(404, array('include_chapters' => 0), 12);
reject_read(404, array('chapter_limit' => 50), 12);
$meta = read_work(array('include_chapters' => '0'));
check_read(!$meta['chapters'] && $meta['chapter_count'] === 4 && !$dsql->bodyRows, 'Metadata must skip all chapter prose');
$overview = app_api_author_overview_data(11, array('sign' => 3));
check_read(array_column($overview['books'], 'id') === array(48,46,45,44,43,42) && $overview['stats']['chapter_count'] === 8, 'Overview order and grouped counts');
check_read($overview['books'][0]['signed'] && $overview['books'][4]['chapter_count'] === 2 && !$dsql->bodyRows, 'Keep historical statuses and legacy contracts');
check_read(app_api_author_overview_data(13, array('sign' => 2))['books'] === array(), 'Empty author overview');
$first = read_work(array('chapter_limit' => '2'));
check_read(array_column($first['chapters'], 'id') === array(31,20) && $first['chapter_next_before'] === 20, 'Descending, exclusive cursor');
check_read($first['chapters'][0]['scheduled_at'] === '2027-01-02 00:00:00' && $first['chapters'][0]['update_time'] === '2026-12-22 00:00:00', 'Preserve schedule and update date');
check_read(!array_key_exists('content', $first['chapters'][0]), 'List must not contain prose');
$db->query("insert into ay_article(xid,id,status,content) values (40,42,1,'新章')");
$last = read_work(array('chapter_limit' => '2', 'chapter_before' => '20'));
check_read(array_column($last['chapters'], 'id') === array(12,10) && $last['chapter_next_before'] === null, 'No duplicate after concurrent insert or phantom final page');
check_read(array_column($last['chapters'], 'words') === array(6,0), 'HTML and incomplete scheduling counts');
check_read(read_work(array('book_id' => 44, 'chapter_limit' => 1))['chapters'] === array(), 'Empty book');
check_read(read_work(array('book_id' => 43))['chapters'][1]['words'] === null, 'No remote lookup');

// Multiple pages of substantial prose, with non-contiguous IDs and stale submission counts.
$db->query("insert into ay_article(xid,id,status,content) with recursive n(i) as
    (select 1 union all select i+1 from n where i<500) select 50+2*i,42,1,repeat('甲　乙',1500) from n");
$db->query("insert into ay_article(xid,id,status,content) with recursive n(i) as
    (select 1 union all select i+1 from n where i<500) select 2000+(n.i-1)*100+m.i,999,1,'无关' from n join n m on m.i<=100");
$db->query('analyze table ay_article')->free();
$dsql->bodyRows = array();
$before = scanned_rows($db);
$page = read_work(array('chapter_limit' => '50'));
$reads = scanned_rows($db) - $before;
check_read($reads < 10000, "Unrelated chapter scan: $reads handler reads");
check_read(count($page['chapters']) === 50 && $page['chapter_count'] === 505 && $page['chapter_next_before'] === 952, 'First page and full header count');
check_read($dsql->bodyRows === array(50), 'Only requested bodies, no lookahead prose');
$legacy = read_work(array());
check_read(count($legacy['chapters']) === 505 && !array_key_exists('chapter_next_before', $legacy), 'Legacy full response');
check_read(array_slice($legacy['chapters'], 0, 50) === $page['chapters'] && max($dsql->bodyRows) <= 50, 'Same cards with bounded legacy prose results');
check_read(count(array_unique(array_column($legacy['chapters'], 'id'))) === 505, 'No duplicates between batches');

$dsql->bodyRows = array();
check_read(author_book_word_totals('bad') === array(), 'Invalid uid');
$before = scanned_rows($db);
$totals = author_book_word_totals(11);
$wordReads = scanned_rows($db) - $before;
check_read($wordReads < 10000, "Author totals scanned unrelated chapters: $wordReads handler reads");
check_read(count($totals) === 4 && $totals[42] === array('words' => 1500012, 'stored' => 50000, 'countable' => true), 'Exact live text across batches and states 0–3');
check_read($totals[43] === array('words' => 90, 'stored' => 90, 'countable' => false), 'Uncountable book fallback');
check_read($totals[44]['words'] === 0 && $totals[44]['countable'], 'Empty novel counts zero');
check_read($totals[48]['words'] === 93 && !$totals[48]['countable'], 'Missing local reference fallback');
check_read(max($dsql->bodyRows) <= 32, 'Bound the author-wide text result');
$queries = $dsql->queries;
check_read(author_book_word_totals('11') === $totals && $dsql->queries === $queries, 'Request-local reuse');
check_read(author_book_word_totals(12)[47]['words'] === 4 && author_book_word_totals(13) === array(), 'Counts are scoped to the author');
echo "PASS: 505 chapters + 50000 unrelated: page=50, maximum count batch=32, handler reads page=$reads totals=$wordReads\n";
