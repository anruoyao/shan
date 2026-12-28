<?php
// 在本地开发容器执行：docker exec shbook-web php tests/admin-author-search.php
// 测试数据只存在于当前连接的临时表内。
namespace core\basic {
    class Config
    {
        public static function get($key) { return $key === 'database' ? array('fixture' => true) : null; }
    }
    class Model {}
    class Controller
    {
        public $vars = array();
        protected function assign($key, $value) { $this->vars[$key] = $value; }
        protected function display($template) { $this->vars['template'] = $template; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function is_multi_array($value) { return count($value) !== count($value, COUNT_RECURSIVE); }
    function get($key, $type = null) { return $key === 'page' ? ($_GET['page'] ?? 1) : null; }
    function gpvar($key) { return ''; }
    function session($key) { return $GLOBALS['fakeSession'][$key] ?? null; }
    function error($message) { throw new RuntimeException($message); }
    function check($condition, $label) { if (!$condition) throw new RuntimeException($label); }

    $root = dirname(__DIR__);
    require $root . '/apps/admin/model/member/MemberModel.php';
    require $root . '/apps/admin/controller/member/MemberController.php';
    require $root . '/apps/common/function.php';
    require $root . '/apps/common/AdminController.php';
    require $root . '/core/view/Parser.php';

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $config = (require $root . '/config/database.php')['database'];
    try {
        $db = new mysqli($config['host'], $config['user'], $config['passwd'], $config['dbname'], $config['port']);
    } catch (mysqli_sql_exception $e) {
        throw new RuntimeException('本地测试数据库连接不可用');
    }
    $db->set_charset('utf8mb4');
    $db->query('create temporary table ay_member (id int unsigned primary key, ucode int unsigned, status int, username varchar(100), nickname varchar(100), register_time varchar(20), last_login_time varchar(20), score int, jinbi int, sign int) character set utf8mb4 collate utf8mb4_general_ci');
    $insert = $db->prepare("insert into ay_member values (?, ?, 1, ?, ?, '2026-12-03', '', 0, 0, ?)");
    $insert->bind_param('iissi', $id, $ucode, $username, $nickname, $sign);
    for ($id = 1; $id <= 53; $id++) {
        $ucode = 30000 + $id;
        $username = 'writer_' . $id;
        $nickname = '山海作者' . $id;
        $sign = $id === 53 ? 0 : 2;
        $insert->execute();
    }
    foreach (array(
        array(54, 33054, 'sample-account', '云海笔名', 1),
        array(55, 33055, 'symbols%_!literal', 'O&#039;舟 &amp; 星', 3),
    ) as [$id, $ucode, $username, $nickname, $sign]) {
        $insert->execute();
    }
    $insert->close();

    // 复用同一临时表连接，控制器的作品数量使用固定测试值。
    $dsql = new class($db) {
        private $db;
        public function __construct(mysqli $db) { $this->db = $db; }
        public function conn($cfg) { return new class($this->db) {
            private $db;
            public function __construct(mysqli $db) { $this->db = $db; }
            public function prepare($sql) { return $this->db->prepare($sql); }
            public function close() {}
        }; }
        public function one($sql, $type) { return array('count(*)' => 2); }
    };

    function renderList($query)
    {
        $_GET = $query;
        $controller = new \app\admin\controller\member\MemberController();
        $controller->author();
        return $controller->vars;
    }

    $page1 = renderList(array('keyword' => ' 山海作者 '));
    check(substr_count($page1['list'], '<tr>') === 50 && strpos($page1['list'], 'writer_53') === false, '匹配笔名，排除非作者，第一页 50 项');
    check(strpos($page1['pagebar'], '/page/2&amp;keyword=' . rawurlencode('山海作者')) !== false, '下一页保留搜索词');
    $page2 = renderList(array('keyword' => '山海作者', 'page' => 2));
    check(substr_count($page2['list'], '<tr>') === 2 && strpos($page2['pagebar'], '当前2/2页') !== false, '第二页保留过滤和计数');
    $clear = renderList(array());
    check(strpos($clear['pagebar'], '共54条') !== false && $clear['author_keyword'] === '', '清除搜索恢复完整作者列表');
    check(strpos(renderList(array('keyword' => 'sample-acc'))['list'], '云海笔名') !== false, '账号部分匹配');
    check(strpos(renderList(array('keyword' => '33054'))['list'], '云海笔名') !== false, '作者 ID 匹配');
    check(strpos(renderList(array('keyword' => '3305'))['list'], '没有符合搜索条件') !== false, '作者 ID 不做部分匹配');
    check(strpos(renderList(array('keyword' => '%_!'))['pagebar'], '共1条') !== false, 'LIKE 特殊字符按字面查询');
    check(strpos(renderList(array('keyword' => "O'舟 & 星"))['pagebar'], '共1条') !== false, '兼容实体编码笔名');
    $empty = renderList(array('keyword' => '"陌生作者', 'page' => 99));
    check(strpos($empty['list'], '没有符合搜索条件') !== false && strpos($empty['pagebar'], '当前1/1页') !== false, '空结果与页码边界');
    check($empty['author_keyword'] === '&quot;陌生作者', '搜索框正确转义');
    check(strpos($page1['list'], '/Member/author/status/') !== false && strpos($page1['list'], '/Sort/index/mode/4/uid/') !== false, '保留作者管理操作');

    define('M', 'admin');
    define('C', 'Member');
    define('F', 'author');
    define('URL', '/Member/author');
    $admin = new ReflectionClass(\app\common\AdminController::class);
    $gate = $admin->getMethod('checkLevel');
    $gate->setAccessible(true);
    $instance = $admin->newInstanceWithoutConstructor();
    $fakeSession = array('id' => 2, 'levels' => array('/Sort/index'));
    check($gate->invoke($instance) === true, '现有责编入口授权');
    $fakeSession['levels'] = array('/Index/home');
    try {
        $gate->invoke($instance);
        throw new LogicException('普通角色不应访问作者管理搜索');
    } catch (RuntimeException $e) {
        check(strpos($e->getMessage(), '权限不足') !== false, '未授权角色仍被拒绝');
    }
    $template = $root . '/apps/admin/view/default';
    $compiled = \core\view\Parser::compile($template, $template . '/member/author.html');
    token_get_all($compiled, TOKEN_PARSE);
    check(strpos($compiled, 'name="keyword"') !== false && strpos($compiled, 'href="?p=/Member/author">清除搜索') !== false, '搜索与清除模板可编译');
    $db->close();
    print "PASS: 作者笔名、账号、精确编号、字面量、空结果、清除、分页、原有操作与后台权限\n";
}
