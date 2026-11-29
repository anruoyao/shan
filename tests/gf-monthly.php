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
check_gf_monthly(gf_monthly_calculated_dy_fen('1000.00') === 80000, '订阅统计应按总额的 80% 计算到分');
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
echo "PASS: 月份边界、80%订阅统计、金额校验、授权判断及后台模板编译\n";
