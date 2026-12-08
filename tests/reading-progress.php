<?php

// 仅在已安装迁移的隔离 MySQL 实例中运行，使用连接级临时表模拟旧业务表。
require_once dirname(__DIR__) . '/include/reading-progress.fun.php';

function check_progress($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': ' . json_encode($actual));
    }
}

final class ProgressTestDatabase
{
    private $db;
    public $temporaryProgress = false;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function query($sql, $connection = 'master')
    {
        check_progress('master', $connection, '读取同步后的数据必须访问主库');
        if ($this->temporaryProgress && strpos($sql, 'information_schema.TABLES') === false) {
            $sql = str_replace('ay_reading_progress', 'progress_fixture', $sql);
        }
        return $this->db->query($sql);
    }

    public function amd($sql)
    {
        $this->query($sql);
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new ProgressTestDatabase(new mysqli(getenv('PROGRESS_TEST_HOST') ?: '127.0.0.1',
    'progress_test', getenv('PROGRESS_TEST_PASSWORD') ?: '', 'progress_test'));
check_progress(true, sh_reading_progress_ready($db), '迁移必须先执行');
$db->amd('create temporary table progress_fixture like ay_reading_progress');
$db->temporaryProgress = true;
$db->amd('create temporary table ay_content (id int primary key,status int)');
$db->amd('insert into ay_content values (1,1),(2,1),(3,1),(4,1),(5,1),(6,0)');
$db->amd('create temporary table ay_article (xid int primary key,id int,status int)');
$db->amd('create temporary table ay_member_data (uid int primary key,www_669977_net_look varchar(255))');
$db->amd('insert into ay_article values (11,1,1),(12,1,1),(21,2,1),(31,3,1),(41,4,0)');
$db->amd("insert into ay_member_data values (1,'1-11,2-21,4-41,5-,6-0'),(2,'1-12')");

check_progress(false, sh_reading_progress_int(array(1), 1), '拒绝数组参数');
check_progress(false, sh_reading_progress_int(true, 1), '拒绝布尔参数');
check_progress(1, sh_reading_progress_int('1', 1), '接收查询字符串中的整型参数');
check_progress('/wap/?pbcode/article/{chapter}/', sh_reading_progress_chapter_url_template(11, '/wap/?pbcode/article/11/'), '保留 WAP 动态章节路径');
check_progress('/books/11/{chapter}.html', sh_reading_progress_chapter_url_template(11, '/books/11/11.html'), '仅替换静态路径中的章节编号');
check_progress(false, sh_reading_progress_chapter_exists($db, 1, 21), '拒绝其他作品的章节');
check_progress(false, sh_reading_progress_chapter_exists($db, 4, 41), '拒绝下架章节');
check_progress(array('book_id' => 1, 'chapter_id' => 11, 'offset' => 0, 'updated_at' => 0),
    sh_reading_progress_get($db, 1, 1)['progress'], '兼容旧账号阅读记录');
check_progress(null, sh_reading_progress_get($db, 1, 4)['progress'], '不从旧数据恢复下架章节');
check_progress(null, sh_reading_progress_get($db, 1, 5)['progress'], '浏览详情不计为阅读');

$time = sh_reading_progress_now() - 1000;
sh_reading_progress_save($db, 1, 1, 12, 345, $time);
sh_reading_progress_save($db, 1, 1, 11, 999, $time - 1);
sh_reading_progress_save($db, 1, 1, 11, 999, $time);
check_progress(array('book_id' => 1, 'chapter_id' => 12, 'offset' => 345, 'updated_at' => $time),
    sh_reading_progress_get($db, 1, 1)['progress'], '旧写入及同版本重试不得覆盖精确进度');
sh_reading_progress_save($db, 1, 1, 11, 1, $time + 1);
check_progress(11, sh_reading_progress_get($db, 1, 1)['progress']['chapter_id'], '允许重新读前面的章节');
check_progress(12, sh_reading_progress_get($db, 2, 1)['progress']['chapter_id'], '同书进度按账号隔离');
check_progress(21, sh_reading_progress_get($db, 1, 2)['progress']['chapter_id'], '保存作品不影响其他作品');

sh_reading_progress_forget($db, 1, 1);
$deleted = sh_reading_progress_get($db, 1, 1);
check_progress(null, $deleted['progress'], '删除后的进度为空');
sh_reading_progress_save($db, 1, 1, 12, 500, $time);
check_progress($deleted, sh_reading_progress_get($db, 1, 1), '旧离线操作不得恢复被删除的进度');
check_progress(false, isset(sh_reading_progress_history($db, 1)[1]), '历史列表同样隐藏已删除记录');
sh_reading_progress_forget($db, 1, 0);
check_progress(array(), sh_reading_progress_history($db, 1), '清空历史也隐藏尚未迁移的旧记录');
sh_reading_progress_save($db, 1, 3, 31, 88, $time);
check_progress(null, sh_reading_progress_get($db, 1, 3)['progress'], '清空历史屏蔽还未上传过的旧记录');
$cleared = sh_reading_progress_get($db, 1, 3)['deleted_at'];
sh_reading_progress_save($db, 1, 3, 31, 89, $cleared + 1);
check_progress(89, sh_reading_progress_get($db, 1, 3)['progress']['offset'], '清空后重新阅读可保存新位置');
check_progress(array(3 => 31), sh_reading_progress_history($db, 1), '历史列表显示新进度');

// 模拟现有 API 的输入和响应包装，直接检查共用请求处理器。
function app_api_method() { return $GLOBALS['fixtureMethod']; }
function app_api_input($key, $default = '') { return $GLOBALS['fixtureInput'][$key] ?? $default; }
function app_api_fail($code, $message) { throw new RuntimeException($message, $code); }
function app_api_ok($data) { $GLOBALS['fixtureResponse'] = $data; }

function check_progress_request($db, $method, $input, $uid, $expectedCode)
{
    $GLOBALS['fixtureMethod'] = $method;
    $GLOBALS['fixtureInput'] = $input;
    $GLOBALS['fixtureResponse'] = null;
    try {
        sh_reading_progress_request($db, $uid);
    } catch (RuntimeException $error) {
        check_progress($expectedCode, $error->getCode(), 'API 错误码');
        return;
    }
    check_progress(0, $expectedCode, 'API 应拒绝无效请求');
    return $GLOBALS['fixtureResponse'];
}

check_progress_request($db, 'GET', array('book_id' => 1), 0, 401);
check_progress_request($db, 'GET', array('book_id' => 1, 'expected_owner' => '1'), 2, 401);
check_progress_request($db, 'GET', array('book_id' => 6), 1, 404);
check_progress_request($db, 'PUT', array('book_id' => 1), 1, 405);
$write = array('book_id' => 1, 'chapter_id' => 12, 'offset' => 40, 'updated_at' => $cleared + 2, 'owner' => 1);
check_progress_request($db, 'POST', array('chapter_id' => 21) + $write, 1, 404);
check_progress_request($db, 'POST', array('offset' => -1) + $write, 1, 400);
check_progress_request($db, 'POST', array('chapter_id' => 0) + $write, 1, 400);
check_progress_request($db, 'POST', array('updated_at' => sh_reading_progress_now() + 600000) + $write, 1, 400);
$response = check_progress_request($db, 'POST', $write, 1, 0);
check_progress(40, $response['progress']['offset'], '写入返回主库中的精确位置');
check_progress($response, check_progress_request($db, 'GET', array('book_id' => '1'), 1, 0), 'PC 和 App 读写共用记录');

echo "Reading progress SQL and API checks passed.\n";
