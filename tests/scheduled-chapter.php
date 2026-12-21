<?php
namespace core\basic {
    class Config
    {
        public static function get($key)
        {
            if ($key === 'database') {
                // Mysqli 会把字面量 localhost 转成 TCP 地址，空 host 使用默认 Unix socket。
                return array('host' => '', 'port' => 0, 'user' => 'root', 'passwd' => '', 'dbname' => 'chapter_schedule_test');
            }
            return $key === 'database.charset' ? 'utf8mb4' : null;
        }
    }

    class Controller
    {
        public $assigned = array();
        public function assign($key, $value) { $this->assigned[$key] = $value; }
        public function display($view) {}
        public function articleProbe($file)
        {
            global $dsql, $path;
            require $file;
        }
    }
}

namespace app\admin\controller\system {
    // 避免触发后台列表中的旧文件维护分支。
    function xxx_url($file) { return date('Y-m-d'); }
}

namespace {
    // 创建空的 chapter_schedule_test 库后，通过无网络 MySQL 容器的临时 socket 执行：
    // php tests/scheduled-chapter.php /tmp/shbook-schedule-mysql.XXXXXX/mysqld.sock
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    define('ROOT_PATH', dirname(__DIR__));
    define('AUTHOR_LAYOUT', true);
    $socket = realpath($argv[1] ?? '') ?: '';
    if (!preg_match('~^/tmp/shbook-schedule-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
        throw new RuntimeException('必须指定隔离测试容器的临时 Unix socket');
    }
    ini_set('mysqli.default_socket', $socket);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    // 被测页面仍使用历史变量和数组键，忽略其未初始化告警。
    set_error_handler(static function ($level, $message) {
        return (bool) preg_match('/^(Undefined |Trying to access array offset on value of type null|.*Passing null to parameter)/', $message);
    });
    foreach (explode(' ', 'id scode title content name xtitle xid sorting status zt category1 category2 book chapter1 chapter2 article author update_time ico mcode uid gid gtype jinbi jifen ucode description visits pics idx score read_xxx sign jz create_time lx') as $key) {
        define($key, $key);
    }

    class ChapterTestResponse extends RuntimeException {}
    class ChapterTestDatabase
    {
        public $beforeWrite;
        public $writes = array();
        private $db;

        public function __construct($socket)
        {
            $this->db = new mysqli('localhost', 'root', '', 'chapter_schedule_test', 0, $socket);
            $this->db->set_charset('utf8mb4');
        }
        public function query($sql) { return $this->db->query($sql); }
        public function one($sql, $type = null) { return $this->query($sql)->fetch_assoc() ?: array(); }
        public function all($sql, $type = null) { return $this->query($sql)->fetch_all(MYSQLI_ASSOC); }
        public function insertId() { return $this->db->insert_id; }
        public function amd($sql)
        {
            $this->writes[] = $sql;
            if ($this->beforeWrite) {
                ($this->beforeWrite)($sql);
            }
            $this->query($sql);
            return max(0, $this->db->affected_rows);
        }
    }

    function check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
    function get($key, $type = null) { return $_GET[$key] ?? null; }
    function post($key) { return $_POST[$key] ?? null; }
    function escape_string($value)
    {
        return $value ? addslashes(htmlspecialchars(trim($value), ENT_QUOTES, 'UTF-8')) : $value;
    }
    function preg_replace_r($search, $replace, $subject)
    {
        while (preg_match($search, $subject)) {
            $subject = preg_replace($search, $replace, $subject);
        }
        return $subject;
    }
    function substr_both($text, $start, $length) { return mb_substr($text, $start, $length, 'UTF-8'); }
    function error($message) { throw new ChapterTestResponse('error ' . $message); }
    function success($message) { throw new ChapterTestResponse('success ' . $message); }
    function location($url) { throw new ChapterTestResponse('redirect'); }
    function session($key, $value = null)
    {
        static $session = array('ucode' => 10001, 'pboot_ucode' => 5);
        if (func_num_args() > 1) {
            $session[$key] = $value;
        }
        return $session[$key] ?? null;
    }
    function is_mobile() { return false; }
    function is_https() { return false; }
    function homeurl($path) { return '/' . $path; }
    function pagebox(...$args) { return ''; }
    function get_datetime() { return $GLOBALS['fixtureNow']; }

    $dsql = new ChapterTestDatabase($socket);
    if (($argv[2] ?? '') === 'article') {
        function decode_string($value) { return $value; }
        function sbyouNet_Body($xid, $body, $js) { return $body; }
        function content_page()
        {
            echo $GLOBALS['content'];
            exit;
        }
        $path = array('', 'article', (int)$argv[4] . '_1', '');
        $file = $argv[3] === 'wap' ? '/wap/include/article/index.php' : '/include/article_pbcode_xyz/index.php';
        http_response_code(200);
        register_shutdown_function(static function () { echo "\nHTTP ", http_response_code(); });
        (new \core\basic\Controller())->articleProbe(ROOT_PATH . $file);
        exit;
    }

    // 以下入口均不加载站点配置或路由，也不接触真实内容。
    $_SERVER['HTTP_HOST'] = 'fixture.invalid';
    $_SERVER['SERVER_PORT'] = 80;
    $PC_URL = 'http://fixture.invalid/';
    $WAP_URL = 'http://fixture.invalid/wap/';
    $AUTO_STATIC = '0';
    $isonline = 0;
    require ROOT_PATH . '/include/pbcode.fun.php';
    require ROOT_PATH . '/include/member/include/member.fun.php';
    require ROOT_PATH . '/include/reader.fun.php';
    require ROOT_PATH . '/apps/admin/controller/system/SortController.php';
    require ROOT_PATH . '/core/database/Builder.php';
    require ROOT_PATH . '/core/database/Mysqli.php';
    require ROOT_PATH . '/include/chapter-publish-job.php';

    class ChapterTestPublishJobDatabase extends ShChapterPublishJobDatabase
    {
        public $beforeWrite;
        public $afterWrite;

        public function amd($sql, $dbname = null, $throwOnWriteError = false)
        {
            if ($this->beforeWrite) {
                ($this->beforeWrite)($sql);
            }
            $affected = parent::amd($sql, $dbname, $throwOnWriteError);
            if ($this->afterWrite) {
                ($this->afterWrite)($sql, $affected);
            }
            return $affected;
        }
    }

    function action(callable $run, $expected)
    {
        try {
            $run();
        } catch (ChapterTestResponse $response) {
            check(strpos($response->getMessage(), $expected) === 0, '意外操作结果 ' . $response->getMessage());
            return;
        }
        throw new RuntimeException('操作没有返回预期结果 ' . $expected);
    }
    function expect_sql_failure(callable $run, $message)
    {
        try {
            $run();
        } catch (mysqli_sql_exception $e) {
            check(strpos($e->getMessage(), $message) !== false, '意外 SQL 错误 ' . $e->getMessage());
            return;
        }
        throw new RuntimeException('未触发预期的 SQL 错误 ' . $message);
    }
    function moderate($xid, $value = 1, $expected = 'redirect')
    {
        $get = $_GET;
        $post = $_POST;
        try {
            $_GET = array('xid' => $xid, 'field' => 'status', 'value' => (string)$value);
            $_POST = array();
            action(array(new \app\admin\controller\system\SortController(), 'mod'), $expected);
        } finally {
            $_GET = $get;
            $_POST = $post;
        }
    }
    function batch($xids, $value = 1)
    {
        $get = $_GET;
        $post = $_POST;
        try {
            $_GET = array('xid' => 669977);
            $_POST = array('submit' => 'status_' . $value, 'list' => $xids);
            action(array(new \app\admin\controller\system\SortController(), 'mod'), 'success');
        } finally {
            $_GET = $get;
            $_POST = $post;
        }
    }
    function edit_chapter($book, $xid, $expected = 'success')
    {
        $post = $_POST;
        try {
            $_POST = array('yctitle' => 'Changed draft ' . $xid, 'yccontent' => 'FIXTURE_BODY replacement', 'ycscode' => '1');
            action(static function () use ($book, $xid) { yc_edit_fun(5, $book, array('xid' => $xid, 'status' => chapter_status($xid))); }, $expected);
        } finally {
            $_POST = $post;
        }
    }
    function reschedule_chapter($book, $xid, $publishAt, $expected = 'success')
    {
        $post = $_POST;
        try {
            $_POST = array(
                'yctitle' => 'Rescheduled chapter ' . $xid,
                'yccontent' => 'FIXTURE_BODY rescheduled',
                'ycscode' => '1',
                'ycupdate' => $publishAt,
            );
            action(static function () use ($book, $xid) { yc_edit_fun(5, $book, array('xid' => $xid, 'status' => chapter_status($xid))); }, $expected);
        } finally {
            $_POST = $post;
        }
    }
    function with_chapter_connection($connection, callable $run)
    {
        global $dsql;
        $original = $dsql;
        try {
            $dsql = $connection;
            $run();
        } finally {
            $dsql = $original;
        }
    }
    function run_queue($reportMode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT)
    {
        global $dsql;
        $savedReport = (new mysqli_driver())->report_mode;
        ob_start();
        try {
            mysqli_report($reportMode);
            require ROOT_PATH . '/update.php';
            return ob_get_contents();
        } finally {
            mysqli_report($savedReport);
            ob_end_clean();
        }
    }
    function pay_chapter_page($id, $xid)
    {
        global $pay_, $dingyue;
        $_POST = array();
        $pay_ = 'content_' . $id . '_' . $xid;
        $dingyue = '';
        pay_fun();
        return $dingyue;
    }
    function pay_chapter_with_coins($id, $xid)
    {
        global $pay_, $ding_, $js;
        $_POST = array();
        $pay_ = 'ok';
        $ding_ = 'jb_' . $id . '_' . $xid;
        $js = '';
        pay_fun();
        return $js;
    }
    function chapter_status($xid, $db = null)
    {
        return (int)($db ?? $GLOBALS['dsql'])->one("select status from ay_article where xid=$xid")['status'];
    }
    function original_times($xid)
    {
        return array_column($GLOBALS['dsql']->all("select update_time from ay_member_add_update where xid=$xid order by update_time"), 'update_time');
    }
    function chapter_fixture($xid, $status, $time, $id = 1)
    {
        global $dsql;
        $dsql->query("insert into ay_article (xid,id,xtitle,content,status) values ($xid,$id,'Appointment $xid','FIXTURE_BODY $xid',$status)");
        if ($time !== null) {
            $dsql->query("insert into ay_member_add_update (xid,update_time) values ($xid,'$time')");
        }
    }
    function assert_member_titles($id, $xid, $title, $visible)
    {
        global $my;
        $my = 'fav';
        $entry = "$id-$xid,";
        $link = pbcode('article', $xid);
        $small = min_list($entry);
        $large = big_list($entry);
        $bookmark = '<span>书签：</span><a class="n" href="' . $link . '" title="' . $title . '"';
        check((strpos($small, 'href="' . $link . '" title="' . $title . '"') !== false) === $visible, "会员历史标题可见性错误 $xid");
        check((strpos($large, $bookmark) !== false) === $visible, "书架书签可见性错误 $xid");
        if (!$visible) {
            check(strpos($small . $large, $title) === false && strpos($small . $large, $link . '"') === false, "未公开章节在会员列表泄露 $xid");
            action(static function () use ($id, $xid) { pay_chapter_page($id, $xid); }, 'error 章节暂不可订阅');
        } else {
            check(strpos(pay_chapter_page($id, $xid), '<span>订阅一个章节：</span>' . $title) !== false, "单章订阅标题未显示 $xid");
        }
    }
    function pc_wap_body($xid, $public)
    {
        foreach (array('pc', 'wap') as $site) {
            $process = proc_open(array(PHP_BINARY, __FILE__, $GLOBALS['socket'], 'article', $site, (string)$xid),
                array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            $body = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            check(proc_close($process) === 0 && $error === '', "$site 正文入口执行失败 " . $error);
            check(strpos($body, 'HTTP ' . ($public ? '200' : '404')) !== false, "$site 正文响应状态错误");
            check((strpos($body, 'FIXTURE_BODY') !== false) === $public, "$site 正文可见性错误");
        }
    }

    $schema = array(
        'ay_article' => 'xid int auto_increment primary key,id int,xtitle varchar(150),content text,sorting int default 255,status tinyint unsigned not null default 1,pmk int,wmk int,ts int,errid int,cjid int,author_say text,key `669977_net_six` (status,id,xid)',
        'ay_member_add_update' => 'idx int auto_increment primary key,xid int not null default 0,update_time datetime not null',
        'ay_content' => "id int primary key,uid int,ucode int default 0,title varchar(80),status tinyint default 1,scode int default 1,zt varchar(20) default '',ico varchar(80) default '',gid int default 1,gtype int default 4,jinbi int default 0,jifen int default 0,num_zs_month varchar(30) default '',subscode int default 0,update_time datetime,mcode int default 18,author varchar(80) default '',description varchar(255) default '',visits int default 0,pics varchar(80) default '',num_dy int default 0,num_dy_first int default 0",
        'ay_content_sort' => 'id int primary key,scode int,status tinyint,name varchar(80)',
        'ay_member' => 'ucode int primary key,sign tinyint,nickname varchar(150),status tinyint default 1,score int default 30,jinbi int default 50,read_xxx int default 0',
         'ay_member_buy' => 'idx int auto_increment primary key,uid int,id int,xid int,jz int,lx int,create_time datetime,max_xid int',
         'ay_book_contract' => "id int auto_increment primary key,book_id int not null,status varchar(24) not null,key idx_book_contract_book (book_id,id)",
         'ay_ztlist' => 'id int primary key,zt varchar(20)',
    );
    check($dsql->all('show tables') === array(), '测试数据库必须为空');
    $created = array();
    try {
        foreach ($schema as $table => $columns) {
            $dsql->query("create table $table ($columns) engine=MyISAM default charset=utf8mb4");
            $created[] = $table;
        }
        $fixtureNow = '2030-01-01 09:00:00';
        $due = '2030-01-01 10:00:00';
        $later = '2030-01-01 11:00:00';
        $dsql->query("insert into ay_content (id,uid,title,zt,update_time,jinbi,jifen) values
            (1,5,'Test book','','$fixtureNow',10,4),(2,5,'Per-book signed','','$fixtureNow',10,4),(11,5,'Topic sentinel',',9,','$fixtureNow',0,0),
            (12,5,'Old topic behavior',',8,','$fixtureNow',10,4),(31,0,'Paid fixture','','$fixtureNow',10,4)");
        $dsql->query("insert into ay_book_contract (book_id,status) values (2,'signed')");
        $dsql->query("insert into ay_member (ucode,sign,nickname) values (5,3,'Author fixture'),(6,0,'Reader fixture')");
        $dsql->query("insert into ay_content_sort values (1,1,1,'Fixture category')");
        $dsql->query("insert into ay_article (xid,id,xtitle,content,status) values
            (11,1,'Scheduled first','FIXTURE_BODY first',2),(12,11,'Ordinary chapter','FIXTURE_BODY ordinary',2),
            (13,1,'Late review','FIXTURE_BODY late',2),(14,1,'Withdrawn','FIXTURE_BODY withdrawn',2),
            (15,1,'Second date','FIXTURE_BODY second',2),(16,1,'Edited after review','FIXTURE_BODY edit',2),
            (17,12,'Historical public','FIXTURE_BODY history',1),(18,1,'Retry publish','FIXTURE_BODY retry',2),
            (19,1,'Concurrent review','FIXTURE_BODY concurrent',2),(20,11,'Ordinary batch','FIXTURE_BODY batch',2),
            (21,1,'Withdraw during publication','FIXTURE_BODY withdraw concurrent',2),(22,12,'Ordinary pending preview','FIXTURE_BODY preview',2),
            (23,1,'Orphan approved','FIXTURE_BODY orphan',3),(24,1,'Already published','FIXTURE_BODY published',2),
            (26,1,'Single appointment edit','FIXTURE_BODY single edit',3)");
        $dsql->query("insert into ay_member_add_update (xid,update_time) values
            (11,'$due'),(13,'$due'),(14,'$due'),(15,'$due'),(15,'$later'),(16,'$due'),(17,'$later'),(18,'$due'),(19,'$due'),(21,'$due'),(26,'$due'),(99,'$due')");

        $before = $dsql->one('select * from ay_content where id=1');
        $pay_appid = $read_mode = $read_xxx = 1;
        $jinbi_xxx = 2;
        $chapter_jb = 7;
        $free_chapter = 0;
        $pay_ready = 'fixture__697code.com';
        session('pboot_ucode', 6);
        assert_member_titles(1, 11, 'Scheduled first', false);
        assert_member_titles(12, 22, 'Ordinary pending preview', true);
        session('pboot_ucode', 5);
        pc_wap_body(11, false);
        batch(array('11.5'));
        check(chapter_status(11) === 2, '批量审核不得把无效 ID 截断成有效 ID');
        pc_wap_body(22, true);
        pc_wap_body(17, true);
        moderate(11);
        check(chapter_status(11) === 3 && original_times(11) === array($due), '单章提前审核应保留原定时间');
        check(!$dsql->one('select id from ay_ztlist where id=11') && $dsql->one('select * from ay_content where id=1') === $before, '提前审核写入了专题或作品表');
        reschedule_chapter($before, 26, '2030-01-01 14:00:00');
        check(chapter_status(26) === 3 && original_times(26) === array('2030-01-01 14:00:00'), '有效预约时间未更新或章节状态被改变');
        reschedule_chapter($before, 26, '2030-01-01 08:00:00', 'error 预约时间必须是有效的未来时间');
        check(original_times(26) === array('2030-01-01 14:00:00'), '非法预约时间改变了原记录');
        reschedule_chapter($before, 15, '2030-01-01 12:00:00', 'error 当前章节没有唯一可修改的未来预约');
        check(original_times(15) === array($due, $later), '重复预约不应只修改其中一条记录');
        pc_wap_body(11, false);
        check(strpos(url2disk(11), 'FIXTURE_BODY') === false && ajaxcontent(1, 11) === false, '补载或滚动正文提前可读');
        check(strpos(sbyou_NET_newList(25), 'Scheduled first') === false && !lastread(1, '1-11,'), '最新更新或阅读历史提前显示预约章');
        session('pboot_ucode', 6);
        assert_member_titles(1, 11, 'Scheduled first', false);
        assert_member_titles(1, 23, 'Orphan approved', false);
        $readerBefore = $dsql->one('select score,jinbi from ay_member where ucode=6');
        $authorBefore = $dsql->one('select read_xxx,jinbi from ay_member where ucode=5');
        $writeCount = count($dsql->writes);
        check(dycontent('jb', 1, 11) === false && dycontent('jf', 1, 11) === false && read_xxx(11) === false, '预约未兑现时触发扣款或阅读奖励');
        action(static function () { pay_chapter_with_coins(1, 11); }, 'error 数据异常');
        $read_mode = 0;
        check(read_xxx(11) === false && !session('read_xxx_11'), '奖励关闭时也不得消耗隐藏章标记');
        check(read_xxx(22) === 'ok' && session('read_xxx_22') && read_xxx(22) === false, '奖励关闭时普通预览仍按原规则去重');
        $read_mode = 1;
        check(!session('read_xxx_11') && count($dsql->writes) === $writeCount && !$dsql->all('select * from ay_member_buy'), '提前消耗了奖励会话标记或写入订阅');
        check($readerBefore === $dsql->one('select score,jinbi from ay_member where ucode=6') && $authorBefore === $dsql->one('select read_xxx,jinbi from ay_member where ucode=5'), '提前产生余额或奖励变化');
        session('pboot_ucode', 5);
        check(sh_chapter_count(1) === 0 && strpos(sh_chapter_list(1), 'Scheduled first') === false, '首章提前进入公开目录');

        moderate(12);
        check(chapter_status(12) === 1 && $dsql->one('select zt from ay_ztlist where id=12')['zt'] === ',8,', '普通章单审行为改变');
        batch(array(14, 15, 16, 18, 19, 20, 21));
        check(chapter_status(15) === 3 && chapter_status(20) === 1 && original_times(15) === array($due, $later), '批量混合审核或多预约行为错误');
        moderate(14, 0);
        check(chapter_status(14) === 0 && original_times(14) === array($due), '撤回不应删除预约');
        $page = '1';
        moderate(24);
        $authorChapterList = chalist();
        check(strpos($authorChapterList, '待发布') !== false && strpos($authorChapterList, '预约发布：' . $due) !== false, '作者章节列表缺少待发布状态或预约时间');
        check(strpos($authorChapterList, '已发布') !== false, '作者章节列表未区分已发布章节');
        check(chapter_status(11) === 3 && original_times(11) === array($due), '查看作者章节列表不应改变审核状态或预约时间');
        $dsql->query('delete from ay_article where xid=24');
        $_GET = array('id' => 1);
        $editor = new \app\admin\controller\system\SortController();
        $editor->index();
        $editorRows = $editor->assigned['pbarr']['sortlist'];
        check(strpos($editorRows, '/Sort/mod/xid/11/field/status/value/0" title="点击撤回审核通过">待发布') !== false && strpos($editorRows, '预约：' . $due) !== false, '编辑章节列表缺少待发布状态、预约时间或撤回入口');
        check(strpos($editorRows, '/Sort/mod/xid/14/field/status/value/1') !== false, '撤回后缺少复审入口');
        $_GET = array('mode' => '6');
        $editor->index();
        $pending = $editor->assigned['pbarr'];
        check($pending['xid'] && strpos($pending['sortlist'], 'Late review') !== false && strpos($pending['sortlist'], 'Scheduled first') === false, '待审列表缺少批量操作入口或错误显示已审核的预约章');
        edit_chapter($before, 16);
        check(chapter_status(16) === 3 && original_times(16) === array($due), '签约作者改稿后应免审并保留预约时间');

        $fixtureNow = '2030-01-01 09:59:59';
        check(run_queue() === '暂无内容' && chapter_status(11) === 3 && chapter_status(17) === 1, '到点前或历史公开章行为错误');
        $fixtureNow = $due;
        $other = new ChapterTestDatabase($socket);
        $job = new ChapterTestPublishJobDatabase();
        $job->beforeWrite = static function ($sql) use ($other) {
            if (strpos($sql, 'where xid=19 and status=3') !== false) {
                with_chapter_connection($other, static function () { moderate(19); });
            } elseif (strpos($sql, 'where xid=21 and status=3') !== false) {
                with_chapter_connection($other, static function () { moderate(21, 0); });
            }
        };
        check(sh_chapter_run_publish_job($job, $fixtureNow) === array(11, 16, 18), '任务不能重复发布迟审章，也不能发布写入前撤回的章节');
        check(chapter_status(11) === 1 && original_times(11) === array(), '到点未发布首章或重复处理已公开记录');
        check(chapter_status(16) === 1 && original_times(16) === array(), '签约作者改稿预约未在到点自动发布');
        check(chapter_status(15) === 3 && original_times(15) === array($due, $later), '同章重复预约应保留到最晚的时间');
        foreach (array(13 => 2, 14 => 0, 21 => 0) as $xid => $status) {
            check(chapter_status($xid) === $status && original_times($xid) === array($due), "到点未审或撤回的章 $xid 被发布或清除");
        }
        check(chapter_status(17) === 1 && original_times(17) === array() && original_times(99) === array(), '历史公开或孤儿记录清理错误');
        check(chapter_status(19) === 1 && original_times(19) === array(), '审核与发布任务交错时迟审行为错误');
        check(chapter_status(23) === 3 && !sh_chapter_approve($dsql, 23), '失去原定时间的已审预约不能公开');
        pc_wap_body(11, true);
        session('pboot_ucode', 6);
        assert_member_titles(1, 11, 'Scheduled first', true);
        assert_member_titles(1, 14, 'Withdrawn', false);
        check(read_xxx(11) === 'ok' && session('read_xxx_11') && read_xxx(11) === false, '未公开时消耗了标记，或公开后的奖励未去重');
        check((int) $dsql->one('select read_xxx from ay_member where ucode=5')['read_xxx'] === 1, '公开后应只累计一次阅读');
        session('pboot_ucode', 5);
        check(strpos(url2disk(11), 'FIXTURE_BODY') !== false && strpos(ajaxcontent(1, 11), 'FIXTURE_BODY') !== false, '发布后正文补载恢复失败');
        check(strpos(sbyou_NET_newList(25), 'Scheduled first') !== false && sh_chapter_count(1) === 4 && strpos(sh_chapter_list(1), 'Scheduled first') !== false, '发布后首章或公开列表未更新');
        pc_wap_body(13, false);
        moderate(13);
        pc_wap_body(13, true);
        batch(array(14, 21));
        check(chapter_status(13) === 1 && chapter_status(14) === 1 && chapter_status(16) === 1 && chapter_status(21) === 1, '迟审或撤回后复审没有立即公开');
        check(run_queue() === '暂无内容' && original_times(13) === array(), '迟审后的任务重跑或清理失败');
        $fixtureNow = $later;
        check(run_queue() === '成功发布：15' && original_times(15) === array(), '第二批预约未在原定时间公开');

        // 真实余额 SQL 必须重新确认可见性。模拟在扣款前第二条连接关闭已公开的章节。
        chapter_fixture(31, 3, $due, 31);
        check(run_queue() === '成功发布：31', '订阅样例未发布');
        session('pboot_ucode', 6);
        foreach (array('jf' => 'score', 'jb' => 'jinbi') as $currency => $column) {
            $interleaved = false;
            $dsql->beforeWrite = static function ($sql) use ($other, $column, &$interleaved) {
                if (strpos($sql, 'update ay_member set ' . $column . '=') === 0) {
                    $interleaved = true;
                    with_chapter_connection($other, static function () { moderate(31, 0); });
                }
            };
            check(dycontent($currency, 31, 31) === false && $interleaved && chapter_status(31) === 0, "$currency 扣款 SQL 未阻止关闭竞态");
            $dsql->beforeWrite = null;
            check($readerBefore === $dsql->one('select score,jinbi from ay_member where ucode=6') && !$dsql->all('select * from ay_member_buy'), '关闭交错后仍扣款或写入订阅');
            moderate(31);
        }
        $receipt = pay_chapter_with_coins(31, 31);
        check(strpos($receipt, '订阅内容：Appointment 31') !== false && strpos($receipt, '扣除金币：7') !== false, '公开章金币订阅回执改变');
        $purchase = $dsql->one('select xid,jz from ay_member_buy');
        check((int) $purchase['xid'] === 31 && (int) $purchase['jz'] === 7 && (int) $dsql->one('select jinbi from ay_member where ucode=6')['jinbi'] === 43, '公开章未按原规则扣除金币、写入订阅');
        session('pboot_ucode', 5);

        // 在作者入队前用第二条连接调用真实审核入口。
        $_POST = array('yctitle' => 'New appointment', 'yccontent' => 'FIXTURE_BODY new', 'ycscode' => '1', 'ycid' => '1', 'ycupdate' => '2030-01-01 12:00');
        $dsql->beforeWrite = static function ($sql) use ($other) {
            if (strpos($sql, 'insert into ay_member_add_update') !== 0) {
                return;
            }
            $xid = (int)$other->one('select max(xid) as xid from ay_article')['xid'];
            $primary = $GLOBALS['dsql'];
            $GLOBALS['dsql'] = $other;
            try {
                check(chapter_status($xid) === 4, '入队窗口未保护预约');
                moderate($xid, 1, 'error');
                batch(array($xid), 0);
                check(chapter_status($xid) === 4 && ajaxcontent(1, $xid) === false, '预约写入前被审核、撤回或公开');
            } finally {
                $GLOBALS['dsql'] = $primary;
            }
        };
        action(static function () use ($before) { yc_add_fun(5, $before); }, 'success');
        $dsql->beforeWrite = null;
        $new = (int)$dsql->one("select xid from ay_article where xtitle='New appointment'")['xid'];
        check(chapter_status($new) === 3 && original_times($new) === array('2030-01-01 12:00:00'), '签约作者新预约未免审或分钟精度时间错误');
        check(ajaxcontent(1, $new) === false, '签约作者预约章节到时前不可见');
        $fixtureNow = '2030-01-01 12:00:00';
        check(sh_chapter_run_publish_job(new ChapterTestPublishJobDatabase(), $fixtureNow) === array($new) && chapter_status($new) === 1, '签约作者预约章节未在到时自动发布');
        $dsql->amd('update ay_member set sign=2 where ucode=5');
        $book2 = $dsql->one('select * from ay_content where id=2');
        $_POST = array('yctitle' => 'Single-book signed immediate', 'yccontent' => 'FIXTURE_BODY single-book immediate', 'ycscode' => '1', 'ycid' => '2');
        action(static function () use ($book2) { yc_add_fun(5, $book2); }, 'success');
        $singleBookImmediate = (int)$dsql->one("select xid from ay_article where xtitle='Single-book signed immediate'")['xid'];
        check(chapter_status($singleBookImmediate) === 1, '单书签约且作者 sign=2 时新章应免审');
        $_POST = array('yctitle' => 'Single-book signed appointment', 'yccontent' => 'FIXTURE_BODY single-book appointment', 'ycscode' => '1', 'ycid' => '2', 'ycupdate' => '2030-01-01 14:00');
        action(static function () use ($book2) { yc_add_fun(5, $book2); }, 'success');
        $singleBookAppointment = (int)$dsql->one("select xid from ay_article where xtitle='Single-book signed appointment'")['xid'];
        check(chapter_status($singleBookAppointment) === 3, '单书签约且作者 sign=2 时预约章应进入待发布');
        $dsql->query("insert into ay_article (id,xtitle,content,status,pmk,wmk,ts,errid,cjid) values (2,'Single-book signed edit','FIXTURE_BODY single-book edit',2,0,0,0,0,0)");
        $singleBookEdit = $dsql->one("select * from ay_article where xtitle='Single-book signed edit'");
        edit_chapter($book2, (int)$singleBookEdit['xid']);
        check(chapter_status((int)$singleBookEdit['xid']) === 1, '单书签约且作者 sign=2 时改稿应免审');
        $dsql->query("insert into ay_book_contract (book_id,status) values (2,'cancelled')");
        $_POST = array('yctitle' => 'Single-book cancelled', 'yccontent' => 'FIXTURE_BODY single-book cancelled', 'ycscode' => '1', 'ycid' => '2');
        action(static function () use ($book2) { yc_add_fun(5, $book2); }, 'success');
        $singleBookCancelled = (int)$dsql->one("select xid from ay_article where xtitle='Single-book cancelled'")['xid'];
        check(chapter_status($singleBookCancelled) === 2, '取消最新单书合同后新章必须回到待审');
        $_POST = array('yctitle' => 'Ordinary appointment', 'yccontent' => 'FIXTURE_BODY ordinary appointment', 'ycscode' => '1', 'ycid' => '1', 'ycupdate' => '2030-01-01 13:00');
        action(static function () use ($before) { yc_add_fun(5, $before); }, 'success');
        $ordinaryAppointment = (int)$dsql->one("select xid from ay_article where xtitle='Ordinary appointment'")['xid'];
        check(chapter_status($ordinaryAppointment) === 2 && original_times($ordinaryAppointment) === array('2030-01-01 13:00:00'), '普通作者预约章节不应绕过人工审核');
        $dsql->amd('update ay_member set sign=3 where ucode=5');
        $_POST = array('yctitle' => 'Queue insert failure', 'yccontent' => 'FIXTURE_BODY failed', 'ycscode' => '1', 'ycid' => '1', 'ycupdate' => '2030-01-01 12:00');
        $dsql->query("create trigger fixture_queue_failure before insert on ay_member_add_update for each row
            signal sqlstate '45000' set message_text='fixture queue unavailable'");
        expect_sql_failure(static function () use ($before) { yc_add_fun(5, $before); }, 'fixture queue unavailable');
        $dsql->query('drop trigger fixture_queue_failure');
        $failed = (int)$dsql->one("select xid from ay_article where xtitle='Queue insert failure'")['xid'];
        moderate($failed, 1, 'error');
        check(chapter_status($failed) === 4 && original_times($failed) === array(), '预约写入失败后必须保持不可发布');
        $page = '1';
        check(strpos(chalist(), '预约未完成') !== false, '作者章节列表未标记未完成预约');
        pc_wap_body($failed, false);
        $_POST = array('yctitle' => 'Invalid date', 'yccontent' => 'FIXTURE_BODY invalid', 'ycscode' => '1', 'ycid' => '1', 'ycupdate' => '2030-02-30 12:00');
        action(static function () use ($before) { yc_add_fun(5, $before); }, 'error 预约时间格式有误');
        check(!$dsql->one("select xid from ay_article where xtitle='Invalid date'"), '无效预约写入了章节');
        // 用触发器在实际任务连接上连续失败，分别走包装层 error() 和驱动抛异常两条路径。
        chapter_fixture(41, 3, $due);
        chapter_fixture(42, 3, $due);
        $dsql->query("create trigger fixture_publish_failure before update on ay_article for each row
            begin if old.xid=41 and new.status=1 then signal sqlstate '45000' set message_text='fixture publish unavailable'; end if; end");
        check(run_queue(MYSQLI_REPORT_OFF) === '成功发布：42' && chapter_status(42) === 1 && original_times(42) === array(), '报告关闭模式下单条错误阻断了同批健康章');
        check(chapter_status(41) === 3 && original_times(41) === array($due), '单条错误清除了可重试预约');
        chapter_fixture(43, 3, $due);
        check(run_queue() === '成功发布：43' && chapter_status(43) === 1, '严格模式下上一轮失败阻断了下一轮健康章');
        check(chapter_status(41) === 3 && original_times(41) === array($due), '持续失败丢失了可重试预约');
        $dsql->query('drop trigger fixture_publish_failure');
        check(run_queue() === '成功发布：41' && chapter_status(41) === 1 && original_times(41) === array(), '修复单条错误后无法重试');

        chapter_fixture(51, 3, $due);
        chapter_fixture(52, 3, $due);
        chapter_fixture(53, 2, $due);
        $dsql->amd('update ay_member set sign=2 where ucode=5');
        $fixtureNow = '2030-01-01 12:00:00';
        $job = new ChapterTestPublishJobDatabase();
        $job->afterWrite = static function ($sql, $affected) use ($other, $before, $due) {
            if (!$affected || !preg_match('/where xid=(51|52) and status=3/', $sql, $match)) {
                return;
            }
            $xid = (int) $match[1];
            with_chapter_connection($other, static function () use ($before, $due, $xid) {
                check(chapter_status($xid) === 1 && original_times($xid) === array($due), "测试需在公开后、清理前调用 $xid");
                if ($xid === 51) {
                    moderate($xid, 0);
                } else {
                    edit_chapter($before, $xid);
                }
            });
        };
        check(sh_chapter_run_publish_job($job, $fixtureNow) === array(51, 52), '任务未覆盖公开后关闭、改稿的窗口');
        moderate(53);
        check(chapter_status(53) === 1 && original_times(53) === array($due), '迟审关闭用例需要验证尚未清理的预约');
        with_chapter_connection($other, static function () { batch(array(53), 0); });
        foreach (array(51 => 0, 52 => 2, 53 => 0) as $xid => $status) {
            check(chapter_status($xid) === $status && original_times($xid) === array(), "公开后关闭或改稿留下了活动预约 $xid");
        }
        check(run_queue() === '暂无内容' && chapter_status(51) === 0 && chapter_status(52) === 2 && chapter_status(53) === 0, '重复任务使已经公开过的章自动重发');

        chapter_fixture(61, 3, $due);
        chapter_fixture(62, 3, $due);
        chapter_fixture(63, 3, $due);
        $dsql->query("create trigger fixture_cleanup_failure before delete on ay_member_add_update for each row
            begin if old.xid in (61,62) then signal sqlstate '45000' set message_text='fixture cleanup unavailable'; end if; end");
        check(run_queue(MYSQLI_REPORT_OFF) === '成功发布：61,62,63' && original_times(63) === array(), '任务清理错误阻断了同批健康章或吃掉发布结果');
        expect_sql_failure(static function () { moderate(61, 0); }, 'fixture cleanup unavailable');
        expect_sql_failure(static function () use ($before) { edit_chapter($before, 62); }, 'fixture cleanup unavailable');
        chapter_fixture(64, 3, $due);
        check(run_queue() === '成功发布：64' && original_times(64) === array(), '清理失败导致重复公开或阻断下一轮健康章');
        check(chapter_status(61) === 1 && original_times(61) === array($due), '清理错误后不应关闭公开章并保留活动预约');
        check(chapter_status(62) === 1 && original_times(62) === array($due) && $dsql->one('select xtitle from ay_article where xid=62')['xtitle'] === 'Appointment 62', '清理错误后不应写入改稿');
        $dsql->query('drop trigger fixture_cleanup_failure');
        batch(array(61), 0);
        check(run_queue() === '暂无内容' && chapter_status(61) === 0 && chapter_status(62) === 1 && original_times(61) === array() && original_times(62) === array(), '清理恢复后应支持关闭及幂等补清，不得重新公开');
        $dsql->amd('update ay_member set sign=3 where ucode=5');

        // 模拟早期宽松 SQL 模式已经落库的脏日期，与当前真实任务的写入模式无关。
        $dsql->query("set session sql_mode='ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION'");
        chapter_fixture(71, 3, '0000-00-00 00:00:00');
        chapter_fixture(72, 3, '2030-01-00 10:00:00');
        chapter_fixture(73, 3, '2030-02-30 10:00:00');
        chapter_fixture(74, 3, $due);
        $dsql->query("insert into ay_member_add_update (xid,update_time) values (74,'2030-00-01 10:00:00')");
        chapter_fixture(75, 3, '2028-02-29 10:00:00');
        chapter_fixture(76, 1, '0000-00-00 00:00:00');
        $brokenIds = array(23, 71, 72, 73, 74);
        foreach ($brokenIds as $xid) {
            $old = $dsql->one("select * from ay_article where xid=$xid");
            $times = original_times($xid);
            moderate($xid, 1, 'error');
            moderate($xid, 0, 'error');
            moderate($xid, 2, 'error');
            edit_chapter($before, $xid, 'error 章节不能修改');
            check($old === $dsql->one("select * from ay_article where xid=$xid") && $times === original_times($xid), "坏预约被单条审核、撤回或作者改稿改变 $xid");
        }
        batch($brokenIds, 0);
        batch($brokenIds);
        check(run_queue() === '成功发布：75' && chapter_status(75) === 1 && original_times(75) === array(), '坏预约阻断了合法闰日预约，或本身被错误发布');
        foreach ($brokenIds as $xid) {
            check(chapter_status($xid) === 3 && !ajaxcontent(1, $xid) && !sh_chapter_visible_title($dsql, $xid), "坏预约被批量审核、撤回或任务放行 $xid");
        }
        check(chapter_status(76) === 1 && original_times(76) === array() && sh_chapter_visible_title($dsql, 76) === 'Appointment 76', '历史公开章不得因损坏预约反转');
        // 旧版消费记录仍展示作品、金额和时间，仅按当前可见性提供章节标题和链接。
        session('pboot_ucode', 6);
        $QUERY_STRING_ARR = array('buy', '', 1);
        $dsql->query("insert into ay_member_buy (uid,id,xid,jz,lx,create_time,max_xid) values
            (6,1,23,17,0,'$due',0),(6,1,76,18,0,'$later',0)");
        $historyBefore = $dsql->all('select * from ay_member_buy order by idx');
        $history = buylist();
        check(strpos($history, 'Test book') !== false && strpos($history, '-17') !== false && strpos($history, $due) !== false, '历史消费记录丢失');
        check(strpos($history, 'Orphan approved') === false && strpos($history, pbcode('article', 23) . '"') === false, '消费历史泄露未公开章');
        check(strpos($history, 'Appointment 76') !== false && $historyBefore === $dsql->all('select * from ay_member_buy order by idx'), '消费历史影响已公开章或修改购买记录');
        echo "PASS: 单条和批量审核、PC/WAP 和会员可见性、扣款和奖励、MyISAM 竞态及失败重试、坏预约失效关闭\n";
    } finally {
        foreach (array_reverse($created) as $table) {
            $dsql->query("drop table $table");
        }
    }
}
