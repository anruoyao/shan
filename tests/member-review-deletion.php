<?php
declare(strict_types=1);

// Disposable MySQL only. Create an empty member_review_delete_test database in
// a sandbox with an empty root password and /tmp/shbook-member-review-mysql.*/run/mysqld.sock.
// Run: php tests/member-review-deletion.php /tmp/<fixture>/run/mysqld.sock
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$socket = realpath($argv[1] ?? '') ?: '';
if (!preg_match('~\A/tmp/shbook-member-review-mysql\.[A-Za-z0-9]+/run/mysqld\.sock\z~D', $socket)
    || filetype($socket) !== 'socket') {
    throw new RuntimeException('需要一次性 MySQL 容器的临时 Unix socket');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '', 'member_review_delete_test', 0, $socket);
$db->set_charset('utf8mb4');
if ($db->query('SHOW TABLES')->num_rows !== 0) {
    throw new RuntimeException('测试数据库必须为空');
}

define('ROOT_PATH', dirname(__DIR__));
define('SITE_DIR', '');
require ROOT_PATH . '/core/function/helper.php';

function is_mobile(): bool { return false; }
function head4pc($scode, $id, $page): string { return ''; }
function pbcode($type, $target = '', $page = ''): string { return "/$type/$target/$page"; }
function ico($path = ''): string { return '/fixture.png'; }
function gpvar(string $key): string { return (string) ($_POST[$key] ?? $_GET[$key] ?? ''); }

$dsql = new class($db) {
    public function __construct(private readonly mysqli $db) {}
    public function query(string $sql, string $mode = 'master'): mysqli_result|bool { return $this->db->query($sql); }
    public function one(string $sql, int $mode): ?array { return $this->query($sql)->fetch_assoc(); }
    public function amd(string $sql): int
    {
        $this->query($sql);
        return $this->db->affected_rows;
    }
};
require ROOT_PATH . '/include/member/include/member.fun.php';

$db->query("CREATE TABLE ay_member (id INT UNSIGNED PRIMARY KEY, ucode VARCHAR(20) NOT NULL UNIQUE,
    status TINYINT, autologin VARCHAR(32), username VARCHAR(64) DEFAULT 'fixture_user', nickname VARCHAR(64) DEFAULT '书友',
    headpic VARCHAR(64) DEFAULT '', sign TINYINT DEFAULT 0, gid INT DEFAULT 0) ENGINE=InnoDB");
$db->query("INSERT INTO ay_member (id,ucode,status,autologin) VALUES (10,'99010',1,''),(20,'99020',1,'0'),
    (30,'99030',0,''),(40,'99040',1,'fixture_guest')");
$db->query('CREATE TABLE ay_member_comment (id INT UNSIGNED PRIMARY KEY, uid INT UNSIGNED) ENGINE=MyISAM');
$db->query('CREATE TABLE ay_member_comment_re (reid INT UNSIGNED PRIMARY KEY, id INT UNSIGNED, uid INT UNSIGNED) ENGINE=MyISAM');
$db->query('INSERT INTO ay_member_comment VALUES (7,10),(8,10),(9,10),(17,20),(27,30),(37,40)');
$db->query('INSERT INTO ay_member_comment_re VALUES (7,17,10),(8,17,10),(9,17,10),(17,7,20),(27,27,30),(37,37,40)');
$db->query('CREATE TABLE ay_member_stow (id INT UNSIGNED, uid INT UNSIGNED) ENGINE=MyISAM');
$db->query('INSERT INTO ay_member_stow VALUES (55,99010),(55,99020)');
$db->query('CREATE TABLE ay_member_data (uid INT UNSIGNED PRIMARY KEY, www_669977_net_look VARCHAR(64),
    www_sbyou_net_good VARCHAR(64), www_669977_net_bad VARCHAR(64)) ENGINE=MyISAM');
$db->query("INSERT INTO ay_member_data VALUES (99010,'55-4,56-5','55,56','55,56'),(99020,'55-6','55','55')");

function member_delete_check(bool $ok, string $description): void
{
    static $count = 0;
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo 'ok ' . ++$count . ' - ' . $description . PHP_EOL;
}

/** Include the actual dispatcher with isolated server-side session and request state. */
function member_delete_request(string $method, array $query, array $form = []): array
{
    global $dsql;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = $query;
    $_POST = $form;
    http_response_code(200);
    ob_start();
    try {
        require ROOT_PATH . '/include/member/ajax.php';
        return [http_response_code(), trim(ob_get_contents())];
    } finally {
        ob_end_clean();
    }
}

function member_delete_ids(mysqli $db): array
{
    return [
        array_map('intval', array_column($db->query('SELECT id FROM ay_member_comment ORDER BY id')->fetch_all(), 0)),
        array_map('intval', array_column($db->query('SELECT reid FROM ay_member_comment_re ORDER BY reid')->fetch_all(), 0)),
    ];
}

function member_delete_header(string $device, string $page): string
{
    $GLOBALS['my'] = $page;
    $scode = $id = 0;
    $pcbase = '/';
    ob_start();
    try {
        include ROOT_PATH . "/include/member/$device/header.html";
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

// Keep stdout buffered while the dispatcher issues headers.
ob_start();
$_SESSION = ['pboot_uid' => '10', 'pboot_ucode' => '99010'];
$initial = member_delete_ids($db);
$csrf = static fn (): array => ['author_csrf_token' => author_csrf_token()];
$ownerCsrf = $csrf();
$post = static fn (string $action, ?int $id = null): array => member_delete_request('POST', ['my' => $action],
    $csrf() + ($id === null ? [] : ['id' => (string) $id]));

foreach (SH_MEMBER_REVIEW_DELETE_ACTIONS as $action => [, $key]) {
    $source = ['my' => $action, 'id' => '7'];
    $item = $key === null ? [] : ['id' => '7'];
    member_delete_check(member_delete_request('GET', $source + $ownerCsrf) === [405, '']
        && member_delete_request('POST', $source, $item) === [403, '']
        && member_delete_request('POST', $source + $ownerCsrf, $item) === [403, ''], "$action requires POST with the session token in the body");
}
member_delete_check(member_delete_ids($db) === $initial, 'rejected requests do not delete any review rows');
member_delete_check(member_delete_request('POST', ['my' => 'DEL_unknown_cmt'], $ownerCsrf + ['id' => '7']) === [404, '']
    && member_delete_request('POST', ['my' => ['DEL_re']], $ownerCsrf) === [400, ''], 'only exact scalar action names are routed');
member_delete_check(member_delete_request('POST', ['my' => 'DEL_re', 'id' => '7'], $ownerCsrf) === [400, '']
    && member_delete_request('POST', ['my' => 'DEL_cmt'], $ownerCsrf + ['id' => ['7']]) === [400, ''], 'single deletes require a valid body ID');
member_delete_check($post('DEL_cmt', 17) === [404, ''] && $post('DEL_re', 17) === [404, ''], 'foreign records cannot be deleted');

foreach ([[null, null, 401], [10, 99020, 404], [30, 99030, 404], [40, 99040, 404], [50, 99050, 404]] as [$id, $code, $status]) {
    $_SESSION = ['pboot_uid' => $id, 'pboot_ucode' => $code];
    member_delete_check($post('DEL_all_cmt') === [$status, ''] && $post('DEL_all_re') === [$status, ''],
        'bulk operations reject missing, mismatched, disabled, guest or stale identity: ' . ($id ?? 'anonymous'));
}
$_SESSION = ['pboot_uid' => 20, 'pboot_ucode' => 99020];
$csrf();
member_delete_check(member_delete_request('POST', ['my' => 'DEL_re'], $ownerCsrf + ['id' => '17']) === [403, '']
    && member_delete_ids($db) === $initial, 'token from another session is rejected, with all rows preserved');

$_SESSION = ['pboot_uid' => 10, 'pboot_ucode' => 99010];
member_delete_check($post('DEL_cmt', 7) === [200, '1']
    && member_delete_ids($db) === [[8, 9, 17, 27, 37], [7, 8, 9, 17, 27, 37]], 'single review delete does not delete same-ID or attached replies');
member_delete_check($post('DEL_re', 8) === [200, '1']
    && member_delete_ids($db) === [[8, 9, 17, 27, 37], [7, 9, 17, 27, 37]], 'single reply delete uses reid and does not delete a same-ID review');
member_delete_check($post('DEL_all_cmt') === [200, '2']
    && member_delete_ids($db) === [[17, 27, 37], [7, 9, 17, 27, 37]], 'bulk review delete removes only own reviews');
member_delete_check($post('DEL_all_re') === [200, '2']
    && member_delete_ids($db) === [[17, 27, 37], [17, 27, 37]], 'bulk reply delete removes only own replies');
$_SESSION = ['pboot_uid' => 20, 'pboot_ucode' => 99020];
member_delete_check($post('DEL_re', 17) === [200, '1'], 'legacy registered account with autologin=0 remains usable');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
define('MEMBER_LAYOUT', 1);
$pay_ready = '';
$DISPLAY_COM = true;
foreach (['pc', 'wap'] as $device) {
    foreach (['cmt', 're'] as $memberPage) {
        $html = member_delete_header($device, $memberPage);
        member_delete_check(str_contains($html, 'include/member/js/ajax.js?v=20261223-member-review')
            && str_contains($html, 'authorCsrfToken = ' . json_encode(author_csrf_token())), "$device/$memberPage exposes the token and fresh script key");
    }
}

$_SESSION = ['pboot_uid' => 10, 'pboot_ucode' => 99010];
member_delete_check(member_delete_request('GET', ['my' => 'DEL_fav', 'id' => '55']) === [200, '1']
    && (int) $db->query('SELECT uid FROM ay_member_stow')->fetch_row()[0] === 99020, 'other signed-in delete actions remain available');
member_delete_check(member_delete_request('GET', ['my' => 'DEL_good', 'id' => '55']) === [200, '1']
    && member_delete_request('GET', ['my' => 'DEL_all_bad']) === [200, '1']
    && $post('DEL_look', 55) === [200, '1']
    && $db->query('SELECT www_sbyou_net_good,www_669977_net_bad,www_669977_net_look FROM ay_member_data WHERE uid=99010')->fetch_row()
        === ['56', '', '56-5'], 'reaction and account history deletions keep legacy behavior');
$_SESSION = [];
member_delete_check(member_delete_request('GET', ['my' => 'DEL_look', 'id' => '55', 'lc' => '55-4,56-5']) === [200, '56-5{697}ok']
    && member_delete_request('GET', ['my' => 'DEL_all_look']) === [200, '{697}ok'], 'guest history keeps its cookie-only contract');
ob_end_flush();
