<?php
// 旧库回归：ay_gf 缺少 author_uid 时，稿费相关读取必须安全停用，不能执行旧列查询。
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

class LegacyFeeDsql
{
    public $queries = array();
    public function isExist($sql)
    {
        $this->queries[] = $sql;
        return false;
    }
    public function all($sql, $mode = 0)
    {
        throw new RuntimeException('旧稿费结构不应执行查询: ' . $sql);
    }
    public function one($sql, $mode = 0)
    {
        throw new RuntimeException('旧稿费结构不应执行查询: ' . $sql);
    }
}

require ROOT_PATH . '/include/member/include/member.fun.php';

$dsql = new LegacyFeeDsql();
$points = author_fee_points_data(17);
if ($points !== array('total' => 0, 'year' => 0)) {
    throw new RuntimeException('缺少 author_uid 时稿费分不是零占位');
}
$data = author_gf_data(17);
if (!empty($data['available']) || $data['rows'] !== array()) {
    throw new RuntimeException('缺少 author_uid 时稿费明细未停用');
}
$summary = author_gf_summary_html($data);
if (strpos($summary, '稿费归属升级未完成') === false || strpos($summary, '¥0.00') !== false) {
    throw new RuntimeException('旧稿费结构提示错误或误显示 ¥0.00');
}
$cards = author_gf_cards_html($data, true);
if (strpos($cards, '稿费明细暂不可用') === false) {
    throw new RuntimeException('旧稿费结构没有明细不可用提示');
}
echo "PASS: legacy royalty schema safely disables fee reads\n";
