<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/include/gf/monthly.php';

function check_gf_monthly($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

check_gf_monthly(gf_monthly_valid_period('2026-01') === '2026-01', '有效月份应通过校验');
check_gf_monthly(gf_monthly_valid_period('2026-13') === false, '不存在的月份应被拒绝');
check_gf_monthly(gf_monthly_period_window('2026-12') === array('start'=>'2026-12-01 00:00:00','end'=>'2027-01-01 00:00:00'), '月份窗口应覆盖完整自然月并处理跨年');
// For the SQL integration fixture set SHBOOK_GF_MONTHLY_TEST_SOCKET after
// applying the three ledger/stat schema scripts to an EMPTY gf_monthly_test database.
if ($socket = getenv('SHBOOK_GF_MONTHLY_TEST_SOCKET')) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('localhost', 'root', '', 'gf_monthly_test', 0, $socket);
    $fixture = new class($db) {
         private $db;
         public function __construct($db) { $this->db = $db; }
         public function isExist($sql) { return true; }
         public function query($sql, $role = 'master') { return $this->db->query($sql); }
        public function one($sql, $mode = 1) { return $this->query($sql)->fetch_assoc(); }
        public function amd($sql, $database = null, $throw = false) { $this->query($sql); return $this->db->affected_rows; }
    };
    function escape_string($value) { return addslashes($value); }

    $db->query('CREATE TABLE ay_content (id INT PRIMARY KEY, uid INT, sq_1 INT DEFAULT 0)');
    $db->query('CREATE TEMPORARY TABLE ay_member_buy (idx INT PRIMARY KEY, id INT, uid INT, lx INT, jz INT, create_time DATETIME)');
    $db->begin_transaction();
    try {
        $db->query('INSERT INTO ay_content (id,uid,sq_1) VALUES (1,10,1),(2,20,0),(3,30,0)');
        $db->query("INSERT INTO ay_member_buy VALUES (1,1,100,1,1000,'2026-12-01'),(2,1,3386,1,99000,'2026-12-01')");
        $db->query("INSERT INTO ay_reader_tip_event (ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at) VALUES
            (1,'tip1','',1,10,500,100,500,400,'2026-12-03'),(1,'tip2','',2,20,250,100,250,200,'2026-12-31 23:59:59'),
            (1,'tip3','',1,10,900,100,900,720,'2027-01-01')");
        $db->query("INSERT INTO ay_score_ticket_event (ucode,request_id,payload_hash,action,ticket_type,book_id,ticket_delta,created_at) VALUES
            (1,'vote1','','vote','monthly',1,-1,'2026-12-01'),(1,'vote2','','vote','monthly',1,-1,'2026-12-31 23:59:59'),
            (1,'vote3','','vote','monthly',3,-1,'2026-12-20'),(1,'vote4','','vote','monthly',1,-1,'2027-01-01'),
            (1,'vote5','','vote','urge',1,-1,'2026-12-02'),(1,'exchange','','exchange','monthly',0,1,'2026-12-02')");
        check_gf_monthly(gf_monthly_generate($fixture, '2026-12', 100) === 3, '仅有打赏或月票的作品也应生成统计');
        $readFen = function ($book, $author) use ($fixture) {
            $row = $fixture->one("SELECT dy_calculated_fen,dy_fen FROM ay_gf_monthly_stat WHERE period='2026-12' AND book_id=$book AND author_uid=$author");
            return array_map('intval', array_values($row));
        };
        check_gf_monthly($readFen(1, 10) === [2000, 2000], '¥10 订阅、¥5 打赏、两张投票应合计 ¥20.00');
        check_gf_monthly($readFen(2, 20) === [200, 200], '只有打赏时应按流水的 80% 统计');
        check_gf_monthly($readFen(3, 30) === [400, 400], '只有投出的月票时应每张计 ¥4');
        $db->query('UPDATE ay_gf_monthly_stat SET dy_manual=1,dy_fen=1234 WHERE book_id=1');
        $db->query('UPDATE ay_content SET uid=11 WHERE id=1');
        check_gf_monthly(gf_monthly_generate($fixture, '2026-12', 200, 1) === 2, '作品转让后应保留收入快照的历史作者');
        check_gf_monthly($readFen(1, 10) === [1200, 1234], '重算不重复统计月票，也不改订阅汇率快照或手工金额');
        check_gf_monthly($readFen(1, 11) === [800, 800], '无作者快照的历史月票只归当前作者一次');
        echo "PASS: MySQL 流水汇总、月界、归属及手工覆盖\n";
    } finally {
        $db->rollback();
    }
}
check_gf_monthly(gf_monthly_parse_money_fen('1,234.56') === 123456, '编辑金额应支持千分位和两位小数');
check_gf_monthly(gf_monthly_parse_money_fen('12,34') === false, '错误的千分位格式应被拒绝');
check_gf_monthly(gf_monthly_parse_money_fen('12.345') === false, '超过两位小数的金额应被拒绝');
check_gf_monthly(gf_monthly_parse_money_fen('-1') === false, '负数金额应被拒绝');
check_gf_monthly(gf_monthly_channel_enabled(array('sq_1'=>0,'sq_3'=>1), array('sq_1','sq_3')), '任一渠道授权开启时应允许录入渠道账单');
check_gf_monthly(!gf_monthly_channel_enabled(array('sq_1'=>0), array('sq_1')), '没有渠道授权时不应开放渠道账单');

define('M', 'admin');
require ROOT_PATH . '/core/view/Parser.php';
$templateRoot = ROOT_PATH . '/apps/admin/view/default';
token_get_all(\core\view\Parser::compile($templateRoot, $templateRoot . '/system/gfmonth.html'), TOKEN_PARSE);
echo "PASS: 月份边界、订阅和打赏各取80%、月票每张4元、金额校验、授权判断及后台模板编译\n";
