<?php
declare(strict_types=1);

// Use an empty author_comment_notice_test schema in a disposable socket-only MySQL instance.
namespace core\basic {
    class Config
    {
        public static function get(string $key): mixed
        {
            return match ($key) {
                'database.type' => 'mysqli',
                'database' => throw new \LogicException('禁止加载站点连接'),
                default => null,
            };
        }
    }

    class Controller
    {
        public function config(string $key): string { return \app_api_site_config($key, '0'); }
        public function log(string $message): void { $this->model->amd('insert into fixture_log values (null)'); }
    }
}

namespace Shan\AdminV2 {
    // Exercise CommentDesk's real conditional UPDATE, without an administrator or a configured writer DSN.
    class Rbac
    {
        public function requirePermission(): void {}
        public function resourceScope(): ?array { return null; }
    }

    class ConsoleOperation
    {
        public function __construct(private \PDO $db) {}
        public function run(...$args): array { return end($args)($this->db, $args[1]); }
        public static function compare(array $row, string $version): void
        {
            if ($version !== 'fixture') throw new HttpException(409, '旧版本');
        }
        public static function query(\PDO $db, string $sql, array $params): \PDOStatement
        {
            $q = $db->prepare($sql);
            $q->execute($params);
            return $q;
        }
    }
}

namespace {
    use Shan\AdminV2\{CommentDesk, ConsoleOperation, HttpException, Rbac};

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    $socket = realpath($argv[1] ?? '') ?: '';
    if (!preg_match('~^/tmp/shbook-review-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
        throw new RuntimeException('只允许一次性隔离 MySQL 的本地 Unix socket');
    }
    function check_notice(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }
    function session(string $key, mixed $value = null): mixed
    {
        if ($value !== null) $_SESSION[$key] = $value;
        return $_SESSION[$key] ?? null;
    }
    function app_api_site_config(string $key, string $default): string
    {
        return ['comment_status'=>'1', 'comment_check_code'=>'0', 'comment_verify'=>$GLOBALS['verify'], 'comment_anonymous'=>'1'][$key] ?? $default;
    }
    function post(string $key): string { return $_POST[$key] ?? ''; }
    function request(string $key): int { return $_POST[$key] ?? 0; }
    function get_user_ip(): string { return '127.0.0.1'; }
    function get_user_os(): string { return 'fixture'; }
    function get_user_bs(): string { return 'fixture'; }
    function get_datetime(): string { return date('Y-m-d H:i:s'); }
    function is_ajax(): bool { return false; }
    function success(): void {}
    function error(string $message): never { throw new RuntimeException($message); }
    function preg_replace_r(string $pattern, string $value, string $subject): string { return preg_replace($pattern, $value, $subject); }

    define('IS_INDEX', true);
    define('ROOT_PATH', dirname(__DIR__));
    require ROOT_PATH . '/core/database/Builder.php';
    require ROOT_PATH . '/core/database/Mysqli.php';
    require ROOT_PATH . '/core/basic/Model.php';
    require ROOT_PATH . '/apps/home/model/ParserModel.php';
    require ROOT_PATH . '/apps/home/controller/CommentController.php';
    require ROOT_PATH . '/api/v1/app/book_reviews.php';
    require ROOT_PATH . '/include/paragraph-comment-write.fun.php';
    require ROOT_PATH . '/admin-v2-api/src/HttpException.php';
    require ROOT_PATH . '/admin-v2-api/src/BookAccess.php';
    require ROOT_PATH . '/admin-v2-api/src/CommentDesk.php';

    $schema = 'author_comment_notice_test';
    $pdo = new PDO("mysql:unix_socket=$socket;dbname=$schema;charset=utf8mb4", 'root', '', [
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Never inherit a live audit DSN. Only MySQL 8 fixtures can install the V2 event tables.
    putenv('ADMIN_V2_AUDIT_DSN');
    check_notice(!$pdo->query('show tables')->fetch(), '专用隔离库必须为空');
    $withAudit = version_compare($pdo->getAttribute(PDO::ATTR_SERVER_VERSION), '8.0', '>=');
    if ($withAudit) {
        $sql = file_get_contents(ROOT_PATH . '/admin-v2-api/database/001_admin_v2.sql');
        foreach (explode(';', $sql) as $statement) {
            if (preg_match('/^(CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO) ay_v2_audit_(chain|events)\b/', trim($statement))) {
                $pdo->exec($statement);
            }
        }
        putenv("ADMIN_V2_AUDIT_DSN=mysql:unix_socket=$socket;dbname=$schema;charset=utf8mb4");
        putenv('ADMIN_V2_AUDIT_DB_USER=root');
        putenv('ADMIN_V2_AUDIT_DB_PASSWORD=');
    }
    $pdo->exec("set sql_mode='NO_ENGINE_SUBSTITUTION'");
    // The Web model and global $dsql deliberately use independent connections, just like the site.
    mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
    foreach ([$dsql, \core\database\Mysqli::getInstance()] as $driver) {
        $db = new mysqli('localhost', 'root', '', $schema, 0, $socket);
        $db->set_charset('utf8mb4');
        $db->query("set sql_mode='NO_ENGINE_SUBSTITUTION'");
        (new ReflectionProperty($driver, 'master'))->setValue($driver, $db);
    }
    $pdo->exec('create table fixture_log (id int primary key auto_increment)');
    $pdo->exec('create table ay_member (id int primary key, ucode int unique, status tinyint, nickname varchar(50),
        username varchar(50), useremail varchar(50), usermobile varchar(20))');
    // Cross the id/ucode values: comparing raw review.uid to book.uid would suppress the reader instead of the author.
    $pdo->exec("insert into ay_member values (7,5002,1,'旁观者','reader','',''), (5002,7,1,'作者甲','author','',''),
        (8,5003,0,'已停用','inactive','','')");
    $pdo->exec("create table ay_content (id int primary key,uid int,mcode int,title varchar(100),status tinyint,acode varchar(10) default 'cn')");
    $pdo->exec("insert into ay_content (id,uid,mcode,title,status) values (72,7,18,'公开作品',1),(73,7,18,'已隐藏',0),(74,7,2,'非书籍',1)");
    $pdo->exec('create table ay_article (xid int primary key,id int,status tinyint)');
    $pdo->exec('insert into ay_article values (91,72,1),(92,72,0),(93,73,1)');
    $pdo->exec("create table ay_member_comment (id int primary key auto_increment,pid int,contentid int,name varchar(30),comment varchar(1000),
        uid int,puid int,likes int,oppose int,status char(1),user_ip varchar(20),user_os varchar(20),user_bs varchar(20),
        create_time datetime,update_user varchar(30),update_time datetime) engine=MyISAM auto_increment=321");
    $pdo->exec('create table ay_member_xidcmt (id int primary key auto_increment,xid int,idx int unsigned,comment varchar(1000),
        uid int,update_time datetime) engine=MyISAM auto_increment=321');
    foreach (['ay_member_comment_re','ay_member_xidcmt_re'] as $table) {
        $pdo->exec("create table $table (reid int primary key auto_increment,id int,re_id int,comment varchar(1000),uid int,
            likes int,oppose int,status char(1),update_time datetime) engine=MyISAM");
    }
    $db->multi_query(file_get_contents(ROOT_PATH . '/upgrade/sql/author_notice.sql'));
    do {
        if ($result = $db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());

    $web = new class extends \app\home\controller\CommentController {
        public function __construct()
        {
            $this->model = (new ReflectionClass(\app\home\model\ParserModel::class))->newInstanceWithoutConstructor();
        }
    };
    $_SERVER['HTTP_REFERER'] = '/book';
    $verify = '0';
    $publish = static function (array $data = [], int $member = 7, int $code = 5002) use ($web, $pdo): int {
        $_SESSION = ['pboot_uid'=>$member,'pboot_ucode'=>$code];
        $_POST = $data + ['contentid'=>72,'comment'=>'私密原文','uid'=>5002,'author_uid'=>99];
        $web->add();
        return (int) $pdo->query('select max(id) from ay_member_comment')->fetchColumn();
    };
    $expect = static function (array $keys) use ($pdo): void {
        $rows = $pdo->query('select * from ay_author_notice order by id')->fetchAll();
        check_notice(array_column($rows, 'event_key') === $keys, '公开事件与预期不符：' . json_encode($keys));
        foreach ($rows as $row) {
            check_notice((int) $row['author_uid'] === 7 && (int) $row['book_id'] === 72 && $row['sender_name'] === '旁观者'
                && $row['kind'] === explode(':', $row['event_key'])[0] && !str_contains(implode('', $row), '私密原文'), '作者、书籍、读者或正文隐私有误');
        }
    };
    $id = $publish();
    $events = ["review:$id"];
    $expect($events);
    $publish([], 5002, 7);
    $publish([], 0, 0);
    $publish([], 8, 5003);
    $publish([], 7, 7);
    foreach ([['contentid'=>1], ['contentid'=>73], ['contentid'=>74], ['pid'=>$id], ['puid'=>7],
        ['comment'=>'　 '], ['comment'=>str_repeat('字', 361)]] as $bad) $publish($bad);
    $verify = '1';
    $pending = $publish();
    $expect($events);

    $desk = new CommentDesk($pdo, new Rbac(), new ConsoleOperation($pdo));
    $moderate = static function (int $target, int $status, string $type = 'review') use ($desk): void {
        $desk->submit(['_legacy'=>['areas'=>['cn'],'code'=>'9','founder'=>true]], $type, $target,
            ['status'=>$status, 'book'=>72, 'version'=>'fixture']);
    };
    $moderate($pending, 1);
    $events[] = "review:$pending";
    $expect($events);
    $moderate($pending, 0);
    $moderate($pending, 1);
    $expect($events);

    $user = ['id'=>7, 'ucode'=>5002];
    $body = ['book_id'=>72, 'text'=>'私密原文', 'uid'=>5002];
    $reset = static fn() => $pdo->exec("update ay_member_comment set create_time='2020-01-01'");
    $reset();
    $appPending = app_api_book_review_save($user, $body, false, 'fixture');
    check_notice(!$appPending['is_public'], 'App 待审结果不应公开');
    sh_author_notice_review($pdo, $appPending['id'], 72);
    $expect($events);
    $moderate($appPending['id'], 1);
    $events[] = 'review:' . $appPending['id'];
    $expect($events);
    $reset();
    $verify = '0';
    $app = app_api_book_review_save($user, $body, false, 'fixture');
    $events[] = 'review:' . $app['id'];
    $expect($events);
    $reset();
    $reply = app_api_book_review_save($user, ['review_id'=>$id, 'text'=>'私密原文'], true, 'fixture');
    $moderate($reply['id'], 0, 'reply');
    $moderate($reply['id'], 1, 'reply');
    $expect($events);

    $paragraph = sh_paragraph_publish($dsql, 91, 1, 5002, '私密原文', 360, null);
    $events[] = 'paragraph:' . $paragraph['id'];
    $expect($events);
    sh_paragraph_reply_save($dsql, $paragraph['id'], 0, 5002, '私密原文', 91, 1);
    sh_paragraph_publish($dsql, 91, 1, 7, '私密原文', 200, null);
    foreach ([91,92,93] as $xid) {
        try {
            sh_paragraph_publish($dsql, $xid, 1, 5002, '私密原文', 200, null);
            throw new RuntimeException('重复或未公开章节的段评应写入失败');
        } catch (ShParagraphCommentException $error) {
            check_notice($error->getCode() === 429, '意外段评错误');
        }
    }
    $pdo->exec("insert into ay_member_xidcmt values (400,91,2147483649,'',5002,now()), (401,91,0,'本章说',5002,now())");
    sh_author_notice_paragraph($dsql, 400, 91, 1, 5002);
    sh_author_notice_paragraph($dsql, 401, 91, 0, 5002);
    $expect($events);
    if ($withAudit) {
        // The moderation stub above returns receipts to the V2 caller, never to the reader bridge.
        $log = $pdo->query('SELECT a.*,n.event_key FROM ay_v2_audit_events a LEFT JOIN ay_author_notice n ON n.id=a.object_id ORDER BY a.id')->fetchAll();
        check_notice(array_column($log,'event_key') === ["review:$id", 'review:'.$app['id'], 'paragraph:'.$paragraph['id']]
            && array_column($log,'source') === ['legacy_member_web','legacy_member_app','legacy_member_web'], '只审计真实入口首次直接公开的书评、段评通知');
        foreach ($log as $event) {
            check_notice($event['actor_id']==='5002' && $event['author_id']==='7' && $event['book_id']==='72'
                && $event['action']==='author.notice.'.explode(':',$event['event_key'])[0]
                && !str_contains(implode('', $event),'私密原文'), '通知审计身份、动作或隐私有误');
        }
    }
    $pdo->exec('rename table ay_author_notice to fixture_missing_notice');
    $last = $publish();
    check_notice((int) $pdo->query("select status from ay_member_comment where id=$last")->fetchColumn() === 1, '旧库缺表不得中断评论');
    echo "PASS: Web/App 真实书评、段评主写入，V2 审核，ID/ucode、去重、隐私与缺表兼容\n";
}
