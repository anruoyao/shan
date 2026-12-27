<?php
declare(strict_types=1);

// Run against an empty, disposable book_reviews_test database over a local socket.
// The parent starts a local HTTP fixture so php://input and headers are real.
if (PHP_SAPI !== 'cli' && (PHP_SAPI !== 'cli-server' || !getenv('SHBOOK_REVIEW_TEST_SOCKET'))) {
    http_response_code(404);
    exit;
}
$socket = realpath(PHP_SAPI === 'cli' ? ($argv[1] ?? '') : getenv('SHBOOK_REVIEW_TEST_SOCKET')) ?: '';
if (!preg_match('~^/tmp/shbook-review-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('必须指定隔离测试容器的临时 Unix socket');
}
putenv('ADMIN_V2_AUDIT_DSN'); // This disposable business fixture must not inherit a site audit connection.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Shanghai');
$db = new mysqli('localhost', 'root', '', 'book_reviews_test', 0, $socket);
$db->set_charset('utf8mb4');
$db->query("set time_zone='+00:00'");
$dsql = new class($db) {
    public function __construct(private mysqli $db) {}
    public function query($sql) { return $this->db->query($sql); }
    public function one($sql) {
        if (str_contains($sql, 'from ay_app_token')) {
            throw new LogicException('Native review authorization must not query the replica');
        }
        return $this->query($sql)->fetch_assoc();
    }
    public function amd($sql) { $this->query($sql); return $this->db->affected_rows; }
    public function insertId() { return $this->db->insert_id; }
};

function ico(string $path, int $absolute): string { return 'https://fixture.test' . $path; }

function check_review(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function apply_review_sql(mysqli $db, string $file): void
{
    $db->multi_query(file_get_contents(__DIR__ . '/../upgrade/sql/' . $file));
    do {
        if ($result = $db->store_result()) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
}

define('IS_INDEX', true);
define('ROOT_PATH', dirname(__DIR__));
require __DIR__ . '/../api/v1/app/bootstrap.php';
require __DIR__ . '/../api/v1/app/book_reviews.php';

if (PHP_SAPI === 'cli-server') {
    if (!in_array($_GET['r'] ?? '', ['book/reviews', 'book/reviews/detail', 'book/reviews/captcha'], true)) {
        http_response_code(404);
        exit;
    }
    // Even with legacy session state present, a native write needs a valid App token.
    $_SESSION = ['pboot_uid' => 2, 'pboot_ucode' => 102];
    $DISPLAY_COM = $_SERVER['HTTP_X_FIXTURE_DISPLAY'] ?? '1';
    app_api_dispatch();
    exit;
}

function start_review_server(string $socket): string
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    check_review(is_resource($listener), '本地测试端口不可用');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $env = getenv();
    $env['SHBOOK_REVIEW_TEST_SOCKET'] = $socket;
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $process = proc_open(
        [PHP_BINARY, '-S', $address, '-t', __DIR__, __FILE__],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        __DIR__,
        $env
    );
    check_review(is_resource($process), '本地 HTTP 夹具启动失败');
    register_shutdown_function(static function () use ($process): void {
        proc_terminate($process);
        proc_close($process);
    });
    for ($i = 0; $i < 50; $i++) {
        if ($peer = @stream_socket_client("tcp://$address", timeout: 0.05)) {
            fclose($peer);
            return "http://$address";
        }
        usleep(20000);
    }
    throw new RuntimeException('本地 HTTP 夹具无法连接');
}

function review_request(
    array $query,
    ?string $token = null,
    array|string $body = [],
    bool $detail = false,
    string $method = 'GET',
    string $display = '1',
    bool $captcha = false,
    string $contentType = 'application/json',
    bool $xToken = false,
): array {
    static $base;
    global $socket;
    $base ??= start_review_server($socket);
    $route = $captcha ? 'book/reviews/captcha' : ($detail ? 'book/reviews/detail' : 'book/reviews');
    $headers = ["X-Fixture-Display: $display", "Content-Type: $contentType"];
    if ($token !== null) {
        $headers[] = $xToken ? "X-Token: $token" : "Authorization: Bearer $token";
    }
    $raw = file_get_contents($base . '/?' . http_build_query(['r' => $route] + $query), false, stream_context_create(['http' => [
        'method' => $method,
        'header' => $headers,
        'content' => $method === 'POST' ? (is_array($body) ? json_encode((object) $body, JSON_THROW_ON_ERROR) : $body) : '',
        'timeout' => 5,
        'ignore_errors' => true
    ]]));
    check_review(is_string($raw), '书评 HTTP 请求失败');
    check_review((bool) preg_grep('/^Cache-Control: .*private.*no-store/i', $http_response_header ?? []), '书评响应不得被共享缓存');
    return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

$db->query("create table ay_content (id int unsigned primary key, status char(1), mcode int, uid int default 101, title varchar(50) default '夹具作品')");
$db->query("insert into ay_content (id,status,mcode) values (72,'1',18),(73,'1',18),(74,'0',18),(75,'1',2)");
apply_review_sql($db, 'author_notice.sql');
$db->query('create table ay_member (id int unsigned primary key, ucode int unsigned unique, status tinyint,
    username varchar(100), useremail varchar(100), usermobile varchar(32), nickname varchar(100), headpic varchar(250),
    gid int default 0, jinbi int default 0, score int default 0, sign int default 0, validdate varchar(20), mka int, mka_date varchar(50)) default charset=utf8');
$db->query("insert into ay_member (id,ucode,status,username,useremail,usermobile,nickname,headpic) values
    (1,101,1,'owner','owner@fixture.test','','甲书友','/a.png'),
    (2,102,1,'loginname','','','loginname','javascript:invalid'),
    (3,103,0,'deactivated','','','不应显示','/disabled.png'),
    (4,104,1,'participant','','','乙书友','')");
$db->query('create table ay_app_token (id int unsigned primary key auto_increment, uid int unsigned, ucode int unsigned,
    token_hash char(64) not null unique, device varchar(100), expire_time datetime, last_time datetime)');
foreach ([1 => 'owner', 2 => 'reader', 3 => 'inactive', 4 => 'participant'] as $uid => $token) {
    $hash = app_api_token_hash($token);
    $ucode = 100 + $uid;
    $db->query("insert into ay_app_token (uid,ucode,token_hash,expire_time,last_time) values ($uid,$ucode,'$hash','2099-01-01','2099-01-01')");
}
$aliasHash = app_api_token_hash('owner-second-device');
$db->query("insert into ay_app_token (uid,ucode,token_hash,expire_time,last_time) values (1,101,'$aliasHash','2099-01-01','2099-01-01')");
$db->query('create table ay_config (name varchar(55) primary key, value varchar(50))');
$db->query("insert into ay_config values ('comment_status','1'),('comment_check_code','0'),('comment_verify','1')");
$db->query("create table ay_member_comment (id int unsigned primary key auto_increment, pid int unsigned not null default 0,
    contentid int unsigned, name char(20) default '', comment varchar(1000), uid int unsigned, puid int unsigned default 0,
    likes int default 0, oppose int default 0, status char(1), user_ip varchar(11), user_os varchar(30), user_bs varchar(30),
    create_time datetime not null, update_user varchar(30) default '', update_time datetime,
    index legacy_status(status,contentid,update_user,id)) engine=MyISAM default charset=utf8");
$db->query("create table ay_member_comment_re (reid int unsigned primary key auto_increment, id int unsigned, re_id int default 0,
    comment varchar(1000), uid int unsigned, likes int default 0, oppose int default 0, status char(1), update_time datetime,
    index pid(id), index uid(uid)) engine=MyISAM default charset=utf8");
$originalSqlMode = $db->query('select @@session.sql_mode')->fetch_row()[0];
$db->query("set session sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
$db->query("insert into ay_member_comment (id,contentid,comment,uid,status,create_time,update_time)
    values (1,999,'历史书评',0,'1','2001-01-01','0000-00-00 00:00:00')");
$db->query("insert into ay_member_comment_re (reid,id,comment,uid,status,update_time)
    values (1,1,'历史回复',0,'1','2001-02-00 00:00:00')");
$strictSqlMode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION';
$db->query("set session sql_mode='$strictSqlMode'");
$verifyLegacyDates = static function () use ($db, $strictSqlMode): void {
    check_review($db->query('select @@session.sql_mode')->fetch_row()[0] === $strictSqlMode, '迁移后还原原有 SQL 模式');
    check_review($db->query('select cast(update_time as char) from ay_member_comment where id=1')->fetch_row() === ['0000-00-00 00:00:00'], '保留旧书评零日期');
    check_review($db->query('select cast(update_time as char) from ay_member_comment_re where reid=1')->fetch_row() === ['2001-02-00 00:00:00'], '保留旧回复的部分零日期');
};
$migration = '20261223_book_reviews.sql';
apply_review_sql($db, $migration);
$verifyLegacyDates();
apply_review_sql($db, $migration);
$verifyLegacyDates();
check_review($db->query("show index from ay_member_comment_re where Key_name='idx_review_reply_visible'")->num_rows === 3, '回复索引应可重复部署');
apply_review_sql($db, '20261223_book_reviews_rollback.sql');
$verifyLegacyDates();
check_review($db->query("show index from ay_member_comment where Key_name='idx_review_uid_created'")->num_rows === 0, '回滚只删除新增索引');
check_review($db->query("show tables like 'ay_app_book_review_captcha'")->num_rows === 0, '回滚删除新增验证码表');
apply_review_sql($db, $migration);
$verifyLegacyDates();
$db->query("set session sql_mode='" . $db->real_escape_string($originalSqlMode) . "'");

$db->query("insert into ay_member_comment (id,contentid,name,comment,uid,status,create_time,update_user) values
    (61,72,'','网页既有书评',1,'1','2026-01-01',''),(62,72,'','他人未公开',2,'0','2026-01-01',''),
    (63,72,'','已注销',3,'1','2026-01-01',''),(64,72,'过客','旧访客书评',0,'1','2026-01-01',''),
    (65,73,'','另一本书',1,'1','2026-01-01',''),(66,74,'','隐藏作品书评',1,'1','2026-01-01',''),
    (67,72,'','不同语言独立书评',1,'1','2026-01-01','en')");
for ($i = 0; $i < 17; $i++) {
    $db->query("insert into ay_member_comment (contentid,comment,uid,status,create_time) values (72,'页面边界',1,'1','2026-01-01')");
}
$db->query("insert into ay_member_comment_re (reid,id,re_id,comment,uid,status,update_time) values
    (21,61,0,'网页既有回复',1,'1','2026-01-01'),(22,61,0,'私密回复',2,'0','2026-01-01'),
    (23,65,0,'别的讨论',2,'1','2026-01-01'),(24,61,23,'历史跨串引用',2,'1','2026-01-01'),
    (25,61,22,'历史未公开引用',2,'1','2026-01-01'),(26,62,0,'未公开书评里的遗留回复',1,'1','2026-01-01')");
for ($i = 0; $i < 18; $i++) {
    $db->query("insert into ay_member_comment_re (id,comment,uid,status,update_time) values (61,'回复页面边界',1,'1','2026-01-01')");
}

$list = review_request(['book_id' => 72])['data'];
check_review($list['public_count'] === 20 && $list['total'] === 20 && count($list['list']) === 20 && $list['next_page'] === null, '游客页仅包含同作品主语言的公开书评');
$byId = array_column($list['list'], null, 'id');
check_review($byId[61]['author_code'] === 101 && $byId[61]['avatar'] === 'https://fixture.test/a.png', '作者使用可访问的公开用户编号和头像');
check_review($byId[63]['author_code'] === 0 && $byId[63]['author'] === '书友' && $byId[64]['author'] === '过客', '注销与历史游客不泄露账户资料');
check_review($byId[61]['reply_count'] === 21 && $byId[61]['latest_reply'] === '回复页面边界', '书评摘要只统计公开回复');
$ownerList = review_request(['book_id' => 72], 'reader')['data'];
check_review($ownerList['total'] === 21 && $ownerList['public_count'] === 20 && $ownerList['next_page'] === 2, '自己未公开书评单独计入分页');
$ownerTail = review_request(['book_id' => 72, 'page' => 2], 'reader')['data'];
check_review(array_column($ownerTail['list'], 'id') === [61] && $ownerTail['next_page'] === null, '下一页准确且不重复');
$unpublished = review_request(['review_id' => 62], 'reader', detail: true)['data'];
check_review(!$unpublished['review']['is_public'] && !$unpublished['list'] && $unpublished['write_block_reason'] !== '', '未公开书评仅本人可见，且不展示任何回复');
foreach ([null, 'owner', 'inactive'] as $viewer) {
    check_review(review_request(['review_id' => 62], $viewer, detail: true)['code'] === 404, '其他人不能查看未公开书评');
}
check_review(review_request(['review_id' => 62, 'token' => 'reader'], detail: true)['code'] === 404, '读取不接受 URL token');
check_review(review_request(['review_id' => 62], 'reader', detail: true, xToken: true)['code'] === 0, '请求头 X-Token 也可鉴权');
$revoked = app_api_token_hash('revoked-review-fixture');
$db->query("insert into ay_app_token (uid,ucode,token_hash,expire_time,last_time) values (2,102,'$revoked','2099-01-01','2099-01-01')");
check_review(review_request(['review_id' => 62], 'revoked-review-fixture', detail: true)['code'] === 0, '新令牌无需等待副本即可读本人待审书评');
$db->query("delete from ay_app_token where token_hash='$revoked'");
check_review(review_request(['review_id' => 62], 'revoked-review-fixture', detail: true)['code'] === 404, '撤销令牌后立即收回私密阅读权限');
foreach ([74, 75, 999] as $bookId) {
    check_review(review_request(['book_id' => $bookId], 'owner')['code'] === 404, '不可读隐藏/不存在/非书籍作品');
}
check_review(review_request(['review_id' => 66], 'owner', detail: true)['code'] === 404, '隐藏作品的书评详情同样不可读');
check_review(review_request(['book_id' => 72, 'page' => 10001])['code'] === 400, '分页越界被拒绝');
check_review(review_request(['book_id' => 72], method: 'PUT')['code'] === 405, '不支持的请求方式不写入');
$thread = review_request(['review_id' => 61], 'reader', detail: true)['data'];
check_review($thread['next_page'] === 2 && $thread['public_count'] === 21 && $thread['total'] === 22, '详情除了公开总数只为回复作者展示其未公开条目');
$threadById = array_column($thread['list'], null, 'id');
check_review($threadById[24]['quote'] === null && $threadById[25]['quote'] === null, '历史跨串引用和未公开引用不得展示，即使当前用户是作者');
check_review($threadById[25]['author'] === '书友' && $threadById[25]['avatar'] === '', '私有登录名与不支持的头像 URL 不暴露');
$threadTail = review_request(['review_id' => 61, 'page' => 2], detail: true)['data'];
check_review(array_column($threadTail['list'], 'id') === [21] && $threadTail['next_page'] === null, '游客不能分页读到别人的未公开回复');

$body = ['book_id' => 72, 'text' => '普通书评'];
check_review(review_request([], body: $body, method: 'POST')['code'] === 401, '旧站会话不足以鉴权原生写入');
check_review(review_request(['token' => 'owner'], body: $body, method: 'POST')['code'] === 401, '写入不接受 URL token');
check_review(review_request([], body: $body + ['token' => 'owner'], method: 'POST')['code'] === 401, '写入不接受 JSON token');
check_review(review_request([], 'owner', 'book_id=72&text=not-json', method: 'POST', contentType: 'application/x-www-form-urlencoded')['code'] === 415, '拒绝表单写入');
check_review(review_request([], 'owner', '[]', method: 'POST')['code'] === 400, 'JSON 写入必须是对象而非列表');
check_review(review_request([], 'owner', '{z', method: 'POST')['code'] === 400, '拒绝非法 JSON');
check_review(review_request([], 'inactive', $body, method: 'POST')['code'] === 401, '冻结账号不能发表');
check_review(review_request($body, 'owner', method: 'POST')['code'] === 400, 'POST 写入参数不能回退到 GET');
check_review(review_request($body, 'owner')['data']['public_count'] === 20, 'GET 中带正文仍只读');
check_review(review_request([], 'owner', $body, method: 'POST', display: '0')['code'] === 403, '站点关闭书评时原生不能写入');
check_review(review_request([], 'owner', ['book_id' => 72], method: 'POST', captcha: true)['code'] === 409, '关闭验证后不阻止发布，也不再生成图片');
$db->query("update ay_config set value='0' where name='comment_status'");
check_review(review_request([], 'owner', $body, method: 'POST')['code'] === 403, '后台关闭评论时原生写入必须关闭');
$db->query("update ay_config set value='1' where name='comment_status'");
check_review(review_request([], 'reader', ['book_id' => 74, 'text' => '隐藏作品'], method: 'POST')['code'] === 404, '不能写入隐藏作品');
check_review(review_request([], 'reader', ['review_id' => 61, 'reply_id' => 23, 'text' => '跨串'], true, 'POST')['code'] === 404, '回复不能引用其他讨论');
check_review(review_request([], 'reader', ['review_id' => 61, 'reply_id' => 22, 'text' => '自引'], true, 'POST')['code'] === 404, '回复不能引用尚未公开内容');
check_review(review_request([], 'reader', ['review_id' => 62, 'text' => '自回'], true, 'POST')['code'] === 404, '未公开书评不能追加回复');
check_review(review_request([], 'owner', ['book_id' => 72, 'text' => str_repeat('甲', 361)], method: 'POST')['code'] === 422, '字数限制按 Unicode 字符计算');
check_review(review_request([], 'owner', ['book_id' => 72, 'text' => "注\0释"], method: 'POST')['code'] === 422, '拒绝不可显示控制字符');

$literal = "故事😀且有 <意象> &lt; '引号' \\转义\n下一行\n{literal}";
$saved = review_request([], 'owner', ['book_id' => 72, 'text' => "  $literal  "], method: 'POST');
check_review($saved['code'] === 0 && $saved['data']['is_public'] === false, '保存成功但遵循站点审核');
$id = $saved['data']['id'];
$stored = $db->query("select uid,contentid,comment from ay_member_comment where id=$id")->fetch_assoc();
check_review((int) $stored['uid'] === 1 && (int) $stored['contentid'] === 72, '新书评映射到真实成员内部 ID 和既有网站作品');
check_review(!str_contains(htmlspecialchars_decode($stored['comment']), '<'), '兼容旧网页输出时正文仍然转义');
$own = review_request(['review_id' => $id], 'owner', detail: true)['data']['review'];
check_review($own['text'] === $literal && !$own['is_public'], '原生读取仅解码一次，保留换行、文字实体、表情和标点');
check_review(review_request(['review_id' => $id], detail: true)['code'] === 404, '新待审书评不公开');
check_review(review_request([], 'owner', ['review_id' => 61, 'text' => '马上回复'], true, 'POST')['code'] === 429, '不同设备的顶层与回复共享 10 秒节流');

$reply = review_request([], 'reader', ['review_id' => 61, 'reply_id' => 21, 'text' => '应用回复'], true, 'POST');
check_review($reply['code'] === 0 && $reply['data']['is_public'] === false, '新回复也进入审核');
$replyId = $reply['data']['id'];
check_review(review_request(['review_id' => 61], detail: true)['data']['public_count'] === 21, '待审回复不进入游客总数');
$self = review_request(['review_id' => 61], 'reader', detail: true)['data']['list'][0];
check_review($self['id'] === $replyId && $self['quote'] === ['author' => '甲书友', 'text' => '网页既有回复'], '同串已公开引用随待审核回复展示给本人：' . json_encode([$replyId, $self], JSON_UNESCAPED_UNICODE));
$db->query("update ay_member_comment_re set status='1' where reid=$replyId");
check_review(review_request(['review_id' => 61], detail: true)['data']['list'][0]['text'] === '应用回复', '网站审核操作立即作用于 App');
$db->query("update ay_config set value='0' where name='comment_verify'");
$siteNow = date('Y-m-d H:i:s');
$db->query("update ay_member_comment set uid=4,create_time='$siteNow' where id=65");
check_review(review_request([], 'participant', $body, method: 'POST')['code'] === 429, '既有网站提交时间使用站点时区并参与冷却');
$db->query("update ay_member_comment set create_time='2026-01-01' where id=65");
$public = review_request([], 'participant', $body, method: 'POST');
check_review($public['code'] === 0 && $public['data']['is_public'] === true, '关闭审核时立即公开');
$notice = $db->query('select event_key,author_uid,sender_name from ay_author_notice')->fetch_all(MYSQLI_ASSOC);
check_review(count($notice) === 1 && $notice[0]['event_key'] === 'review:' . $public['data']['id']
    && (int) $notice[0]['author_uid'] === 101 && $notice[0]['sender_name'] === '乙书友', '只有真实公开主评按令牌身份通知作品作者');

// Test the actual image and persistence, then seed a known answer on the disposable DB
// to exercise consumption without ever returning the code from the application.
$db->query("update ay_member_comment set create_time='2026-01-01' where uid in (1,4)");
$db->query("update ay_config set value='1' where name='comment_check_code'");
$required = review_request(['book_id' => 72])['data'];
check_review($required['captcha_required'] === true && $required['write_block_reason'] === '', '开启验证码时 App 仍能进入原生发表');
check_review(review_request([], 'owner', $body, method: 'POST')['code'] === APP_BOOK_REVIEW_CAPTCHA_REQUIRED, '开启验证码时不能直接写入');
check_review(review_request([], 'owner', captcha: true)['code'] === 405, '验证码不能用 GET 生成');
check_review(review_request(['token' => 'owner'], body: ['book_id' => 72], method: 'POST', captcha: true)['code'] === 401, '验证码接口也只接受请求头 token');
check_review(review_request([], 'owner', ['book_id' => 72], method: 'POST', captcha: true, display: '0')['code'] === 403, '站点关闭时不生成验证码');
check_review(review_request([], 'owner', ['review_id' => 62], method: 'POST', captcha: true)['code'] === 404, '不能为未公开书评生成验证码');
$captcha = review_request([], 'owner', ['book_id' => 72], method: 'POST', captcha: true)['data'];
$png = base64_decode($captcha['image_png'], true);
$size = getimagesizefromstring($png);
check_review($size[2] === IMAGETYPE_PNG && $size[0] === 160 && $size[1] === 45 && $captcha['code_length'] === 5
    && $captcha['expires_in'] === 300 && !isset($captcha['answer']), '原生绘制站点验证码 PNG，不输出答案');
check_review(review_request([], 'owner-second-device', ['book_id' => 72], method: 'POST', captcha: true)['code'] === 429, '图片生成限频跨同一账户不同设备');
$cid = $captcha['id'];
$hash = app_api_book_review_captcha_hash($cid, 'tm456', 'owner');
$db->query("update ay_app_book_review_captcha set code_hash=X'$hash' where uid=1 and captcha_id=X'$cid'");
$proof = ['captcha_id' => $cid, 'captcha_code' => 'TM456'];
$rejected = APP_BOOK_REVIEW_CAPTCHA_REQUIRED;
check_review(review_request([], 'participant', $body + $proof, method: 'POST')['code'] === $rejected, '验证码不能跨账户共用');
check_review(review_request([], 'owner-second-device', $body + $proof, method: 'POST')['code'] === $rejected, '验证码不能跨同账户的不同 token 共用');
check_review(review_request([], 'owner', ['book_id' => 73, 'text' => '范围'] + $proof, method: 'POST')['code'] === $rejected, '验证码不能跨作品共用');
check_review(review_request([], 'owner', ['review_id' => 61, 'text' => '范围'] + $proof, true, 'POST')['code'] === $rejected, '书评验证码不能用于回复');
$db->query('update ay_app_book_review_captcha set expires_at=issued_at-1 where uid=1');
check_review(review_request([], 'owner', $body + $proof, method: 'POST')['code'] === $rejected, '过期验证码不能写入');
$db->query('update ay_app_book_review_captcha set expires_at=issued_at+300 where uid=1');
check_review(review_request([], 'owner', $body + ['captcha_code' => 'WRONG', 'captcha_id' => $cid], method: 'POST')['code'] === $rejected, '错误答案不能写入');
check_review(review_request([], 'owner', $body + $proof, method: 'POST')['code'] === $rejected, '同一验证码猜错后也不可重用');
$db->query('update ay_app_book_review_captcha set issued_at=issued_at-6 where uid=1');
$next = review_request([], 'owner', ['book_id' => 72], method: 'POST', captcha: true)['data']['id'];
check_review($next !== $cid, '刷新会签发新验证码');
$hash = app_api_book_review_captcha_hash($next, '84baf', 'owner');
$db->query("update ay_app_book_review_captcha set code_hash=X'$hash' where uid=1");
$nextProof = ['captcha_id' => $next, 'captcha_code' => '84BAF'];
check_review(review_request([], 'owner', $body + $nextProof, method: 'POST')['code'] === 0, '正确验证码完成原生发表，忽略答案大小写');
$db->query("update ay_member_comment set create_time='2026-01-01' where uid=1");
check_review(review_request([], 'owner', $body + $nextProof, method: 'POST')['code'] === $rejected, '正确验证码也不能重用');
$threadCaptcha = review_request([], 'participant', ['review_id' => 61], method: 'POST', captcha: true)['data']['id'];
$hash = app_api_book_review_captcha_hash($threadCaptcha, 'a7tp9', 'participant');
$db->query("update ay_app_book_review_captcha set code_hash=X'$hash' where uid=4");
check_review(review_request([], 'participant', ['review_id' => 61, 'text' => '验证后的回复', 'reply_id' => 21,
    'captcha_id' => $threadCaptcha, 'captcha_code' => 'a7TP9'], true, 'POST')['code'] === 0, '回复和引用回复同样可以在 App 验证后发表');
check_review($db->query('select id from ay_author_notice')->num_rows === 1, '作者自评与读者回复不能增加作者通知');
echo "PASS: 原生书评索引、头部鉴权、JSON、审核、分页、引用、验证码及共享写入\n";
