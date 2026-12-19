<?php
// Integration test: point SHBOOK_GF_TEST_PORT at a disposable MySQL instance with an empty gf_test database.
namespace core\basic {
    class Controller {}
}
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    $port = (int) getenv('SHBOOK_GF_TEST_PORT');
    if (!$port) { fwrite(STDERR, "Set SHBOOK_GF_TEST_PORT for a disposable MySQL instance.\n"); exit(1); }
    define('ROOT_PATH', dirname(__DIR__));
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('127.0.0.1', 'root', getenv('SHBOOK_GF_TEST_PASSWORD') ?: '', 'gf_test', $port);
    $dsql = new class($db) {
        private $db;
        public function __construct($db) { $this->db = $db; }
        public function isExist($sql) { return true; }
        public function all($sql, $mode) { return $this->db->query($sql)->fetch_all(MYSQLI_ASSOC); }
        public function amd($sql) { $this->db->query($sql); return $this->db->affected_rows; }
    };
    function get($key, $type) { return (int) ($_GET[$key] ?? 0); }
    function gpvar($key) { global $db; return $db->real_escape_string($_POST[$key] ?? $_GET[$key] ?? ''); }
    class FormResult extends \RuntimeException {}
    function success($msg, $url) { throw new FormResult($msg); }
    function alert_back($msg) { throw new FormResult($msg); }
    function error($msg, $url) { throw new FormResult($msg); }
    function check($ok, $msg) { if (!$ok) throw new \RuntimeException($msg); echo "PASS: $msg\n"; }
    function submit($book, $act, $month, $amount, $idx, $expected) {
        $_GET = ['id'=>$book, 'act'=>$act, 'idx'=>$idx];
        $_POST = ['yf'=>$month, 'je'=>$amount, 'dy'=>'5', 'qd'=>'7', 'pt'=>'3', 'mc'=>'test', 'update_time'=>'2026-12-12 08:00:00'];
        try {
            (new \app\admin\controller\system\SortController())->gf();
        } catch (FormResult $e) {
            check($e->getMessage() === $expected, "$act book $book: $expected");
            return;
        }
        throw new \RuntimeException('Missing form result');
    }
    function is_mobile(){ return false; }
    function pbcode(){ return '#'; }
    function ico($p = ''){ return $p; }
    function escape_string($s){ return $s; }
    require ROOT_PATH . '/apps/admin/controller/system/SortController.php';
    require ROOT_PATH . '/include/member/include/member.fun.php';
    $month = date('Y') . '-01';
    $db->query('CREATE TEMPORARY TABLE ay_content (id INT PRIMARY KEY, uid INT, title VARCHAR(100)) ENGINE=MyISAM');
    $db->query('CREATE TEMPORARY TABLE ay_gf (idx INT PRIMARY KEY AUTO_INCREMENT, id INT, yf VARCHAR(40), mc VARCHAR(40), je VARCHAR(40), dy VARCHAR(40), qd VARCHAR(40), pt VARCHAR(40), update_time DATETIME) ENGINE=MyISAM');
    $db->query('CREATE TEMPORARY TABLE ay_gf_monthly_stat (period CHAR(7), author_uid INT, book_id INT, dy_fen INT)');
    $db->query("INSERT INTO ay_content VALUES (10,17,'First book'),(11,0,'Unassigned'),(12,25,'Second book')");
    $db->query("INSERT INTO ay_gf (id,yf,je,dy,qd,pt) VALUES (10,'$month','4,999.50','1','2','3'),(99,'$month','100','1','2','3'),(11,'$month','200','1','2','3')");
    $db->multi_query(file_get_contents(ROOT_PATH . '/upgrade/sql/20261212_ay_gf_author.sql'));
    do {
        if ($result = $db->store_result()) {
            check((int) $result->fetch_row()[0] === 2, 'Deleted and unassigned legacy books stay unassigned');
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
    check(author_fee_points_data(17) === ['total'=>4999, 'year'=>4999], 'Migration keeps the old total and rounding for a linked book');
    $db->query('UPDATE ay_content SET uid=25 WHERE id=10');
    submit(10, 'add', $month, '6.50', '', '成功添加！');
    submit(10, 'edit', $month, '5,000.50', 1, '编辑成功！');
    submit(11, 'add', $month, '100', '', '添加失败，请确认作品存在且已绑定作者！');
    submit(99, 'add', $month, '100', '', '添加失败，请确认作品存在且已绑定作者！');
    $db->query('DELETE FROM ay_content WHERE id=10');
    check(author_fee_points_data(17) === ['total'=>5000, 'year'=>5000], 'Old author retains points after edit, transfer and deletion');
    check(author_fee_points_data(25) === ['total'=>6, 'year'=>6], 'New author only receives the newly recorded points');
    $old = author_gf_data(17, 10);
    $new = author_gf_data(25, 10);
    check(count($old['rows']) === 1 && $old['rows'][0]['book'] === '已删除作品 #10' && $old['total'] === 5000.5,
        'Old author retains the historical statement with its book ID');
    check(count($new['rows']) === 1 && $new['total'] === 6.5 && author_gf_data(25, 12)['rows'] === [],
        'Royalty detail filters by author and book independently');
}
