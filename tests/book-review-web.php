<?php
declare(strict_types=1);

// Empty book_review_web_test schema in a disposable, local Unix-socket instance only.
if (PHP_SAPI !== 'cli' && (PHP_SAPI !== 'cli-server' || !getenv('SHBOOK_WEB_REVIEW_FIXTURE_SOCKET'))) {
    http_response_code(404);
    exit;
}
$socket = realpath(PHP_SAPI === 'cli' ? ($argv[1] ?? '') : getenv('SHBOOK_WEB_REVIEW_FIXTURE_SOCKET')) ?: '';
if (!preg_match('~^/tmp/shbook-review-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('只允许指定隔离 MySQL 的临时 Unix socket');
}
date_default_timezone_set('Asia/Shanghai');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '', 'book_review_web_test', 0, $socket);
$db->set_charset('utf8mb4');
$db->query("set time_zone='+00:00'");
$dsql = new class($db) {
    public function __construct(private mysqli $db) {}
    public function query(string $sql, string $role, mixed $database, bool $throw): mysqli_result { return $this->db->query($sql); }
    public function amd(string $sql, mixed $database, bool $throw): int
    {
        $this->db->query($sql);
        return $this->db->affected_rows;
    }
};

function check_web_review(bool $pass, string $label): void
{
    if (!$pass) throw new RuntimeException($label);
}

function ico(string $path, int $absolute): string { return 'https://example.test' . $path; }
function gpvar(string $name): mixed { return $_POST[$name] ?? $_GET[$name] ?? null; }
function session(string $key, mixed $value = null): mixed
{
    if ($value !== null) $_SESSION[$key] = $value;
    return $_SESSION[$key] ?? null;
}

$root = dirname(__DIR__);
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($path, ['/ajax.php', '/wap/ajax.php'], true) || ($_GET['my'] ?? '') !== 'hf') {
        http_response_code(404);
        exit;
    }
    define('ROOT_PATH', $root);
    define('IS_INDEX', true);
    require $root . '/core/extend/code/Code.php';
    session_start();
    // Synthetic identities and CAPTCHA answer exist only in this fixture router.
    $viewer = filter_var($_SERVER['HTTP_X_FIXTURE_VIEWER'] ?? '', FILTER_VALIDATE_INT);
    if ($viewer) {
        $_SESSION['pboot_uid'] = $viewer;
        $_SESSION['pboot_ucode'] = 1000 + $viewer;
    } else {
        unset($_SESSION['pboot_uid'], $_SESSION['pboot_ucode']);
    }
    if (isset($_SERVER['HTTP_X_FIXTURE_CAPTCHA'])) {
        $_SESSION['book_review_web_captcha'] = ['proof' => [$viewer, 1000 + $viewer, session_id()],
            'expires' => time() + 60, 'answer' => 'abcd2'];
    }
    $DISPLAY_COM = $_SERVER['HTTP_X_FIXTURE_DISPLAY'] ?? '1';
    if ($path === '/wap/ajax.php') {
        // These legacy UI files normally run inside the full WAP bootstrap;
        // they are not dependencies of the review dispatcher under test.
        chdir(dirname($socket) . '/fixture-wap');
        set_include_path(getcwd());
    }
    require $root . $path;
    exit;
}

check_web_review($db->query('show tables')->num_rows === 0, '隔离测试 schema 必须为空');
$db->query('create table ay_member (id int unsigned primary key, ucode int unsigned unique, status tinyint,
    username varchar(100), useremail varchar(100), usermobile varchar(32), nickname varchar(100), headpic varchar(250), autologin varchar(32))');
$db->query("insert into ay_member values
    (1,1001,1,'login_one','','','读者甲','/avatar-a.png',''),(2,1002,1,'login_two','','','login_two','/avatar-b.png',''),
    (3,1003,0,'inactive','','','停用','', ''),(4,1004,1,'guest','','','临时书友','','legacy')");
$db->query('create table ay_content (id int unsigned primary key, status char(1))');
$db->query("insert into ay_content values (72,'1'),(74,'0')");
$db->query('create table ay_config (name varchar(55) primary key, value varchar(50))');
$db->query("insert into ay_config values ('comment_status','1'),('comment_check_code','0'),('comment_verify','1')");
$db->query("create table ay_member_comment (id int unsigned primary key,contentid int unsigned,
    name varchar(20) default '',comment varchar(1000),uid int unsigned,status char(1),create_time datetime) engine=MyISAM default charset=utf8mb3");
$db->query("create table ay_member_comment_re (reid int unsigned primary key auto_increment,id int unsigned,
    re_id int,comment varchar(1000),uid int unsigned,likes int default 0,oppose int default 0,status char(1),update_time datetime)
    engine=MyISAM default charset=utf8mb3");
$db->query("insert into ay_member_comment (id,contentid,comment,uid,status,create_time) values
    (31,72,'公开主评',1,'1','2026-01-01'),(32,72,'待审父书评',2,'0','2026-01-01'),
    (33,74,'隐藏作品主评',1,'1','2026-01-01'),(34,72,'同书不同主题',2,'1','2026-01-01'),
    (35,1,'旧 WAP 书评板',1,'1','2026-01-01')");
$db->query("insert into ay_member_comment_re (reid,id,re_id,comment,uid,status,update_time) values
    (31,31,0,'与书评号相同的回复',1,'1','2026-01-01'),(32,34,0,'另外的讨论串',1,'1','2026-01-01'),
    (33,31,0,'未公开的回复',2,'0','2026-01-01'),(34,31,33,'引用未公开回复',1,'1','2026-01-01'),
    (35,32,0,'待审父书评内旧回复',1,'1','2026-01-01')");

$wapUi = dirname($socket) . '/fixture-wap/include';
check_web_review(mkdir($wapUi, 0700, true), '无法初始化 WAP 页面帮助函数替身');
foreach (['abc.seo.php', 'wap.fun.php'] as $file) file_put_contents($wapUi . '/' . $file, '<?php // UI only');
$listener = stream_socket_server('tcp://127.0.0.1:0');
check_web_review(is_resource($listener), '本地 Web 夹具端口不可用');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$env = getenv();
$env['SHBOOK_WEB_REVIEW_FIXTURE_SOCKET'] = $socket;
unset($env['PHP_CLI_SERVER_WORKERS']);
$process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . dirname($socket), '-S', $address, '-t', __DIR__, __FILE__],
    [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes, __DIR__, $env);
check_web_review(is_resource($process), '本地 Web 夹具启动失败');
try {
    stream_set_timeout($pipes[2], 5);
    check_web_review(str_contains((string) fgets($pipes[2]), 'Development Server'), 'Web 夹具未就绪');
    $browser = curl_init();
    curl_setopt($browser, CURLOPT_COOKIEFILE, '');
    $call = static function (int $viewer = 0, int $status = 200, array $query = [], ?array $post = null, bool $wap = false,
        array $headers = []) use ($browser, $address): string {
        $path = $wap ? '/wap/ajax.php' : '/ajax.php';
        curl_setopt_array($browser, [CURLOPT_URL => "http://$address$path?" . http_build_query(['my' => 'hf'] + $query),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'Book review fixture browser', CURLOPT_HTTPHEADER => ["X-Fixture-Viewer: $viewer", ...$headers]]);
        if ($post !== null) {
            curl_setopt($browser, CURLOPT_POSTFIELDS, http_build_query($post));
        } else {
            curl_setopt($browser, CURLOPT_HTTPGET, true);
        }
        $raw = curl_exec($browser);
        $head = substr((string) $raw, 0, curl_getinfo($browser, CURLINFO_HEADER_SIZE));
        $body = substr((string) $raw, strlen($head));
        check_web_review(curl_getinfo($browser, CURLINFO_RESPONSE_CODE) === $status
            && str_contains(strtolower($head), 'cache-control: private, no-store'), "$path 预期 {$status}：$head$body");
        return $body;
    };
    $token = static function (int $viewer, bool $wap = false) use ($call): string {
        return json_decode($call($viewer, query: ['book_review_token' => '1'], wap: $wap), true, flags: JSON_THROW_ON_ERROR)['csrf'];
    };

    foreach ([false, true] as $wap) {
        $public = $call(query: ['id' => 31], wap: $wap);
        check_web_review(str_contains($public, '公开主评') && str_contains($public, '与书评号相同的回复')
            && !str_contains($public, '未公开的回复') && !str_contains($public, 'login_two'), '游客仅看到公开同串内容');
        $call(status: 404, query: ['id' => 32], wap: $wap);
        $call(status: 404, query: ['id' => 33], wap: $wap);
        $call(1, 405, ['id' => 31, 'go' => 'del'], wap: $wap);
        $call(1, 405, ['id' => 31, 'go' => 'go'], wap: $wap);
        check_web_review(str_contains($call(query: ['id' => 35], wap: $wap), '旧 WAP 书评板'), '旧公开书评板仍可读');
    }
    $first = $token(1);
    $call(2, 403, post: ['id' => 31, 'action' => 'reply', 'csrf' => $first, 'text' => '切号后旧表单']);
    $second = $token(2, true);
    $call(status: 401, post: ['id' => 31, 'action' => 'reply', 'csrf' => $second, 'text' => '登录已退出']);
    $call(3, 401, ['book_review_token' => '1']);
    $call(4, 401, ['book_review_token' => '1']);
    $call(2, 403, ['csrf' => $second], ['id' => 31, 'action' => 'reply', 'text' => '需要表单内验证']);
    $draft = ['action' => 'reply', 'id' => 31, 'text' => "山海 <传说> & 路径 \\ 😀\n第二行", 'csrf' => $second];
    $call(2, 404, post: ['id' => 32] + $draft);
    $call(2, 404, post: ['id' => 33] + $draft);
    $call(2, 404, post: ['reply_id' => 32] + $draft);
    $call(2, 404, post: ['reply_id' => 33] + $draft);
    $call(2, 403, post: $draft, headers: ['X-Fixture-Display: 0']);
    $db->query("update ay_config set value='0' where name='comment_status'");
    $call(2, 403, post: $draft);
    $db->query("update ay_config set value='1' where name='comment_status'");

    $receipt = $call(2, post: ['reply_id' => 31] + $draft, wap: true);
    check_web_review(str_contains($receipt, '审核通过后'), 'WAP 发布遵循站点审核设置');
    $stored = $db->query('select reid,id,re_id,comment,uid,status from ay_member_comment_re order by reid desc limit 1')->fetch_assoc();
    check_web_review((int) $stored['uid'] === 2 && (int) $stored['id'] === 31 && (int) $stored['re_id'] === 31
        && (int) $stored['status'] === 0 && str_contains($stored['comment'], '&LT;传说&GT;'), '同 ID 非同对象；正文按共享格式保存');
    $replyId = (int) $stored['reid'];
    $self = $call(2, query: ['id' => 31]);
    check_web_review(str_contains($self, '未公开 · 仅自己可见') && str_contains($self, '山海 &lt;传说&gt; &amp; 路径')
        && str_contains($self, '与书评号相同的回复') && !str_contains($self, 'login_two'), '本人看到待审回复、正确文字和有效引用');
    check_web_review(!str_contains($call(query: ['id' => 31]), '山海 &lt;传说&gt;'), '游客不能读待审回复');
    $call(2, 429, post: $draft);
    $db->query("update ay_member_comment_re set update_time='2026-01-01' where reid=$replyId");

    $db->query("update ay_config set value='1' where name='comment_check_code'");
    check_web_review(str_starts_with($call(2, query: ['book_review_captcha' => '1']), "\x89PNG"), '网页验证码端点返回 PNG');
    $call(2, 422, post: $draft);
    $db->query("update ay_config set value='0' where name='comment_verify'");
    $call(2, post: ['checkcode' => 'ABCD2'] + $draft, headers: ['X-Fixture-Captcha: example']);
    $db->query("update ay_member_comment_re set update_time='2026-01-01' where uid=2");
    $call(2, 422, post: ['checkcode' => 'ABCD2'] + $draft);
    check_web_review(str_contains($call(query: ['id' => 31]), '山海 &lt;传说&gt;'), '通过验证码并关闭审核可见');

    $call(2, 404, post: ['action' => 'delete_review', 'id' => 31, 'csrf' => $second]);
    $call(2, 404, post: ['action' => 'delete_reply', 'id' => 31, 'reply_id' => 31, 'csrf' => $second]);
    $call(2, 404, post: ['action' => 'delete_reply', 'id' => 34, 'reply_id' => $replyId, 'csrf' => $second]);
    $call(2, post: ['action' => 'delete_reply', 'id' => 31, 'reply_id' => $replyId, 'csrf' => $second]);
    $rootToken = $token(1);
    $call(1, post: ['action' => 'delete_reply', 'id' => 31, 'reply_id' => 31, 'csrf' => $rootToken]);
    check_web_review((int) $db->query('select count(*) from ay_member_comment where id=31')->fetch_row()[0] === 1
        && (int) $db->query('select count(*) from ay_member_comment_re where reid=31')->fetch_row()[0] === 0, '同号时只删除指定回复');
    $result = $call(1, post: ['action' => 'delete_review', 'id' => 31, 'csrf' => $rootToken], wap: true);
    check_web_review(json_decode($result, true, flags: JSON_THROW_ON_ERROR)['reload']
        && (int) $db->query('select count(*) from ay_member_comment_re where id=31 and uid=2')->fetch_row()[0] > 0,
        '删除主评隐藏讨论但不物理删除别人的回复');
    $call(status: 404, query: ['id' => 31]);
    echo "PASS: PC/WAP 书评读写、会话、审核、验证码、父串/所有权与共同限频\n";
} finally {
    proc_terminate($process);
    fclose($pipes[2]);
    proc_close($process);
}
