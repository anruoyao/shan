<?php
// 后台渠道账单填写：逻辑与模板回归

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
define('M', 'admin');
function escape_string($s) { return str_replace(array('\\', "'"), array('\\\\', "\\'"), (string) $s); }
require ROOT_PATH . '/include/gf/monthly.php';
require ROOT_PATH . '/core/view/Parser.php';

$fail = 0;
function check($ok, $msg) {
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . ": $msg\n";
    if (!$ok) $fail++;
}

/** 记录 SQL 的假数据库，按 SQL 内容返回预设结果 */
class FakeDsql
{
    public $updated = array();
    public $stat = array('idx' => 7, 'dy_fen' => 2100, 'dy_manual' => 0, 'qd_fen' => null, 'qd_manual' => 0);
    public $book = array('id' => 8720, 'uid' => 11, 'sq_1' => 1);

    public function one($sql, $type = 0)
    {
        if (stripos($sql, 'SHOW FIELDS FROM ay_content') === 0) {
            return array('Field' => 'sq_1');
        }
        if (stripos($sql, 'FROM ay_content') !== false) {
            return $this->book;
        }
        if (stripos($sql, 'FROM ay_gf_monthly_stat') !== false) {
            return $this->stat;
        }
        return array();
    }

    public function all($sql, $type = 0) { return array(); }

    public function amd($sql)
    {
        $this->updated[] = $sql;
        return 1;
    }
}

// 1) 正常填写渠道金额
$db = new FakeDsql();
$ok = gf_monthly_save_qd($db, 8720, '2026-11', 12345, 'tester');
$sql = end($db->updated);
check($ok === true, '填写渠道账单返回成功');
check(strpos($sql, 'qd_fen=12345') !== false, '写入 qd_fen=12345');
check(strpos($sql, 'qd_manual=1') !== false, '标记 qd_manual=1');
check(strpos($sql, 'dy_fen=') === false, '不改动 dy_fen（不误伤订阅值）');
check(strpos($sql, 'dy_manual') === false, '不改动 dy_manual（不把订阅标成人工）');

// 2) 清空渠道金额 → 回到待填写
$db = new FakeDsql();
gf_monthly_save_qd($db, 8720, '2026-11', null, 'tester');
$sql = end($db->updated);
check(strpos($sql, 'qd_fen=NULL') !== false, '清空时 qd_fen 置 NULL');
check(strpos($sql, 'qd_manual=0') !== false, '清空时 qd_manual 归 0');

// 3) 负数拒绝
$db = new FakeDsql();
$thrown = false;
try { gf_monthly_save_qd($db, 8720, '2026-11', -1, 'tester'); } catch (InvalidArgumentException $e) { $thrown = true; }
check($thrown, '负数渠道金额被拒绝');

// 4) 未授权渠道的作品拒绝填写
$db = new FakeDsql();
$db->book = array('id' => 8720, 'uid' => 11, 'sq_1' => 0);
$thrown = false;
try { gf_monthly_save_qd($db, 8720, '2026-11', 100, 'tester'); } catch (RuntimeException $e) { $thrown = true; }
check($thrown, '未开启渠道授权的作品不能填渠道账单');

// 5) 没有统计记录时拒绝
$db = new FakeDsql();
$db->stat = array();
$thrown = false;
try { gf_monthly_save_qd($db, 8720, '2026-11', 100, 'tester'); } catch (RuntimeException $e) { $thrown = true; }
check($thrown, '无统计记录时提示先重新统计');

// 6) 非法月份拒绝
$db = new FakeDsql();
$thrown = false;
try { gf_monthly_save_qd($db, 8720, '2026-13', 100, 'tester'); } catch (InvalidArgumentException $e) { $thrown = true; }
check($thrown, '非法月份被拒绝');

// 7) 模板可编译
$root = ROOT_PATH . '/apps/admin/view/default';
foreach (array('gfmonthlist.html', 'gfmonth.html', 'gflook.html') as $tpl) {
    $php = \core\view\Parser::compile($root, $root . '/system/' . $tpl);
    $okCompile = true;
    try { token_get_all($php, TOKEN_PARSE); } catch (Throwable $e) { $okCompile = false; }
    check($okCompile, $tpl . ' 模板可编译');
}

// 7b) 条件必须用 [$var.key] 形式：裸 $var 在模板作用域内未定义，判断会恒假
foreach (array('gfmonthlist.html', 'gfmonth.html', 'gflook.html', 'sort.html') as $tpl) {
    $src = file_get_contents($root . '/system/' . $tpl);
    $bad = preg_match('/\{if\(\s*!?\$[a-z_][\w]*\s*[)=!<>]/', $src);
    check(!$bad, $tpl . ' 未使用裸标量条件（须为 [$view.key] 形式）');
}

// 8) 金额解析边界
check(gf_monthly_parse_money_fen('1,234.56') === 123456, '千分位金额解析正确');
check(gf_monthly_parse_money_fen('0') === 0, '零金额解析为 0');
check(gf_monthly_parse_money_fen('') === false, '空字符串不算合法金额');

echo $fail === 0 ? "\n全部通过\n" : "\n失败 $fail 项\n";
exit($fail === 0 ? 0 : 1);