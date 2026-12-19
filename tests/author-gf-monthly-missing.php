<?php
// 月度统计表缺失时，正式 ay_gf 稿费仍可读取，且不能查询不存在的月表。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
function is_mobile(){ return false; }
function pbcode(){ return '#'; }
function ico($p = ''){ return $p; }
function escape_string($s){ return $s; }
function success(){} function error(){} function alert_back(){}
function session($key, $value = null){ return $value === null ? 17 : $value; }

class MissingMonthlyFeeDsql
{
    public $queries = array();
    public $allQueries = array();

    public function isExist($sql)
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'author_uid') !== false && stripos($sql, 'ay_gf') !== false) {
            return true;
        }
        if (stripos($sql, 'ay_gf_monthly_stat') !== false) {
            return false;
        }
        return false;
    }

    public function all($sql, $mode = 0)
    {
        $this->allQueries[] = $sql;
        if (stripos($sql, 'ay_gf_monthly_stat') !== false) {
            throw new RuntimeException('缺少月度表时不应执行查询: ' . $sql);
        }
        if (stripos($sql, 'from ay_gf') !== false) {
            return array(array(
                'id' => 91,
                'yf' => '2026-11',
                'je' => '10.50',
                'dy' => '10.50',
                'qd' => '0.00',
                'pt' => '0.00',
                'update_time' => '2026-12-01 00:00:00',
                'title' => '测试作品'
            ));
        }
        return array();
    }

    public function one($sql, $mode = 0)
    {
        if (stripos($sql, 'ay_reader_tip_event') !== false) {
            return array();
        }
        return array();
    }
}

require ROOT_PATH . '/include/member/include/member.fun.php';

$dsql = new MissingMonthlyFeeDsql();
$data = author_gf_data(17, 91);
if (empty($data['available']) || count($data['rows']) !== 1 || $data['rows'][0]['je'] !== '10.50') {
    throw new RuntimeException('正式稿费读取不应因月度表缺失而停用');
}
foreach ($dsql->allQueries as $sql) {
    if (stripos($sql, 'ay_gf_monthly_stat') !== false) {
        throw new RuntimeException('月度表缺失时仍执行了月表查询');
    }
}
echo "PASS: missing monthly schema preserves formal royalty reads\n";
