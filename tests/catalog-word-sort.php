<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/include/reader.fun.php';
require ROOT_PATH . '/wap/include/catalog.fun.php';

function decode_string($value)
{
    return htmlspecialchars_decode(stripslashes($value), ENT_QUOTES);
}

function check_word_sort($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "隔离测试需要 PHP CLI 启用 pdo_mysql。\n");
    exit(1);
}

$db = (require ROOT_PATH . '/config/database.php')['database'];
if (!in_array(strtolower((string) $db['host']), array('localhost', '127.0.0.1', '::1'), true)) {
    fwrite(STDERR, "隔离测试仅允许连接本机数据库；当前 host 已拒绝。\n");
    exit(1);
}
try {
    $pdo = new PDO('mysql:host=' . $db['host'] . ';port=' . $db['port'] . ';dbname=' . $db['dbname'] . ';charset=utf8mb4', $db['user'], $db['passwd'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
} catch (PDOException $error) {
    fwrite(STDERR, "隔离测试无法连接本机数据库；未执行任何持久化写入。\n");
    exit(1);
}

$dsql = new class($pdo) {
    private $pdo;
    public function __construct($pdo) { $this->pdo = $pdo; }
    public function all($sql, $unused = null) { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function one($sql, $unused = null) { return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC); }
};

$pdo->exec('create temporary table ay_content_sort (scode int primary key,pcode int,name varchar(50),ico varchar(100),mcode int,status int,sorting int,id int,acode varchar(5))');
$pdo->exec("insert into ay_content_sort values (22,0,'历史·军事','',18,1,1,1,'cn')");
$pdo->exec('create temporary table ay_content (id int primary key,scode int,title varchar(100),author varchar(100),subtitle varchar(2),subscode varchar(100) not null,description text,ico varchar(100),tags varchar(100),visits int,likes int,num_dy int,num_dy_first int,score decimal(10,2),update_time datetime,create_time datetime,isrecommend int,status int)');
$insert = $pdo->prepare('insert into ay_content values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$books = array(
    array(1, 22, '7665', '0', 20, '2026-01-03'),
    array(2, 22, '728000', '1', 10, '2026-01-02'),
    array(3, 22, '81000', '0', 30, '2026-01-01'),
    array(4, 22, '728000', '0', 15, '2025-12-31'),
    array(5, 22, '5000', '0', 40, '2025-12-30'),
    array(6, 99, '9999999', '0', 99, '2026-01-06'),
    array(7, 22, '1000000', '0', 5, '2026-01-05'),
    array(8, 22, '-1', '0', 1, '2026-01-04'),
    array(9, 22, '99999999999999999999999999999999999999999999999999', '0', 100, '2026-01-07', 0),
);
foreach ($books as $book) {
    $status = isset($book[6]) ? $book[6] : 1;
    $insert->execute(array($book[0], $book[1], '书籍' . $book[0], '作者', $book[3], $book[2], '简介', '', '', $book[4], 0, 0, 0, 0, $book[5] . ' 00:00:00', $book[5] . ' 00:00:00', 0, $status));
}
for ($id = 20; $id < 40; $id++) {
    $date = '2025-12-01 00:00:00';
    $insert->execute(array($id, 22, '分页书籍' . $id, '作者', '0', (string) (1000 + $id), '简介', '', '', 1, 0, 0, 0, 0, $date, $date, 0, 1));
}

$wap = sh_wap_catalog_list(22, 'words', 'all', 1);
check_word_sort(array_map('intval', array_column($wap['rows'], 'id')) === array(7, 4, 2, 3, 1, 5, 39, 38, 37, 36, 35, 34, 33, 32, 31, 30, 29, 28, 27, 26), 'WAP 应按有符号数值降序且同值稳定排序，负字数不能排在前面');
check_word_sort((int) sh_wap_catalog_list(22, 'words', 'finished', 1)['rows'][0]['id'] === 2, '完本筛选应在排序和分页前生效');
check_word_sort((int) sh_wap_catalog_list(22, 'words', 'serial', 1)['rows'][0]['id'] === 7, '连载筛选应保留');
check_word_sort(array_map('intval', array_column(sh_wap_catalog_list(22, 'words', 'all', 2)['rows'], 'id')) === array(25, 24, 23, 22, 21, 20, 8), 'WAP 第二页应接续数值顺序且无跨页错位');
check_word_sort((int) sh_wap_catalog_list(22, 'hot', 'all', 1)['rows'][0]['id'] === 5, '人气排序不能被字数修复影响');
check_word_sort(!in_array(9, array_map('intval', array_column($wap['rows'], 'id')), true), '超大字数但下架的作品不得出现在 WAP 列表');

$pc = sh_category_page(22, 'words', 1, 3);
check_word_sort(array_map('intval', array_column($pc['rows'], 'id')) === array(7, 4, 2), 'PC 第一页应按原始数值排序，且同字数稳定');
$pcPage2 = sh_category_page(22, 'words', 2, 3);
check_word_sort(array_map('intval', array_column($pcPage2['rows'], 'id')) === array(3, 1, 5), 'PC 下一页必须延续完整 SQL 排序，而非页内重排');
check_word_sort((int) sh_category_page(22, 'update', 1, 3)['rows'][0]['id'] === 7, 'PC 最近更新排序不能被字数修复影响');
check_word_sort(!in_array(9, array_map('intval', array_column(sh_category_page(22, 'words', 1, 24)['rows'], 'id')), true), '超大字数但下架的作品不得出现在 PC 列表');

$appContent = file_get_contents(ROOT_PATH . '/api/v1/app/content.php');
check_word_sort(strpos($appContent, "'words' => 'cast(subscode as signed) desc,id desc'") !== false, 'App books 字数排序必须使用有符号数值 cast');

echo "PASS: 数字字数排序、错位值、同字数稳定次序、跨页、分类/状态过滤及其它排序；测试只使用 MySQL 临时表\n";
