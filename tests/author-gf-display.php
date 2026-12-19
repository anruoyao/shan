<?php
// 方案A 回归测试：直接加载真实 member.fun.php，验证作者端展示逻辑

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));

// 最小桩：member.fun.php 依赖的全局函数
function is_mobile(){ return false; }
function pbcode(){ return '#'; }
function ico($p){ return $p; }
function escape_string($s){ return $s; }
function success(){} function error(){} function alert_back(){}

require ROOT_PATH . '/include/member/include/member.fun.php';

$fail = 0;
function check($ok, $msg) {
    global $fail;
    if ($ok) { echo "PASS: $msg\n"; }
    else { echo "FAIL: $msg\n"; $fail++; }
}

// 1) 图标必须真实存在，否则页面会渲染空白
check(aw_icon('chart') !== '', 'aw_icon(chart) 返回真实 SVG');

// 2) 无自动收入时不渲染区块
$base = array(
    'rows'=>array(), 'total'=>0, 'settled'=>0, 'this_month'=>0, 'last_month'=>0,
    'auto_this_month'=>0, 'auto_last_month'=>0,
);
$html = author_gf_summary_html($base);
check(strpos($html, 'aw-gf-auto') === false, '无本站稿费时不显示自动统计区块');

// 3) 有自动收入时渲染，且金额格式正确
$withAuto = $base;
$withAuto['auto_this_month'] = 23.00;
$withAuto['auto_last_month'] = 15.50;
$html = author_gf_summary_html($withAuto);
check(strpos($html, 'aw-gf-auto') !== false, '有本站稿费时显示自动统计区块');
check(strpos($html, '¥23.00') !== false, '本月稿费金额显示为 ¥23.00');
check(strpos($html, '¥15.50') !== false, '上月稿费金额显示为 ¥15.50');
check(strpos($html, '上月稿费</span><strong>¥15.50</strong><em>待结算</em>') !== false, '上月标为待结算（权威金额）');
check(strpos($html, '本月稿费</span><strong>¥23.00</strong><em>进行中</em>') !== false, '本月明确标为进行中，不当作最终收入');
check(strpos($html, '仅供参考') !== false, '注明本月数据仅供参考');
check(strpos($html, '渠道收入不在其中') !== false, '注明渠道收入单独核算');
check(substr_count($html, 'aw-gf-auto__item') === 2, '两个月份各一条记录');

// 4) 只统计到分位，不显示浮点误差
$x = $base; $x['auto_this_month'] = 0.1 + 0.2; // 0.30000000000000004
$html = author_gf_summary_html($x);
check(strpos($html, '¥0.30') !== false, '浮点金额按分位四舍五入显示为 ¥0.30');

// 5) 单本页（bookId）过滤：SQL 必须带 book_id
$src = file_get_contents(ROOT_PATH . '/include/member/include/member.fun.php');
check(
    strpos($src, '$autoWhere.=" and book_id=$bookId"') !== false,
    '单本页统计按 book_id 过滤，不泄露其他作品金额'
);

// 6) 自动统计不得写入正式稿费表
check(
    strpos($src, 'insert into ay_gf ') === false && strpos($src, 'INSERT INTO ay_gf ') === false,
    '作者端不向 ay_gf 写入，系统统计与正式结算单隔离'
);

// 7) 作者 ID 必须整型化后再进 SQL
check(
    strpos($src, '$uid=intval($uid);') !== false,
    '作者 ID 已 intval 化'
);

$year = date('Y');
$dsql = new class($year) {
    private $year;
    public function __construct($year) { $this->year = $year; }
    public function isExist($sql) { return true; }
    public function all($sql, $mode) {
        check($mode === 1 && $sql === 'select je,yf from ay_gf where author_uid=17',
            '稿费分只读取归属于作者的正式稿费，不依赖作品仍存在');
        return [
            ['je' => '4,999.50', 'yf' => $this->year . '年1月'],
            ['je' => '0.50', 'yf' => $this->year . '-02'],
            ['je' => '0.99', 'yf' => ((int) $this->year - 1) . '-12'],
        ];
    }
};
check(author_fee_points_data(17) === ['total' => 5000, 'year' => 5000], '稿费按分累计，最后取整，并区分当年');
check(author_fee_points_data(0) === ['total' => 0, 'year' => 0], '无作者时稿费分为零');
check(author_fee_level(4999, 3) === 1 && author_fee_level(5000, 3) === 2 && author_fee_level(50000, 3) === 5
    && author_fee_level(50000, 2) === 0, '作者等级使用稿费分阈值，未签约时为 Lv0');

echo $fail === 0 ? "\n全部通过\n" : "\n失败 $fail 项\n";
exit($fail === 0 ? 0 : 1);
