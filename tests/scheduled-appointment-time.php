<?php
// 预约时间解析的纯函数回归，不连接数据库。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/include/chapter-publish.fun.php';

function appointment_check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

appointment_check(sh_chapter_parse_appointment_time('2030-01-01 10:00') === '2030-01-01 10:00:00', '分钟精度未规范化');
appointment_check(sh_chapter_parse_appointment_time('2030-01-01 10:00:01') === '2030-01-01 10:00:01', '秒精度解析失败');
appointment_check(sh_chapter_parse_appointment_time('2030-02-30 10:00') === false, '非法日期被接受');
appointment_check(sh_chapter_parse_appointment_time('2030-01-01T10:00') === false, '非法格式被接受');
appointment_check(sh_chapter_parse_appointment_time('0000-01-01 10:00') === false, '零年被接受');
appointment_check(sh_chapter_appointment_editable(3, '2030-01-01 10:00:00', '2029-12-31 23:59:59'), '待发布未来预约不可编辑');
appointment_check(sh_chapter_appointment_editable(2, '2030-01-01 10:00:00', '2029-12-31 23:59:59'), '待审未来预约不可编辑');
appointment_check(!sh_chapter_appointment_editable(1, '2030-01-01 10:00:00', '2029-12-31 23:59:59'), '公开章节不应可编辑');
appointment_check(!sh_chapter_appointment_editable(3, '2029-12-31 23:59:59', '2029-12-31 23:59:59'), '当前或过去预约不应可编辑');
echo "PASS: 预约时间严格解析、状态和未来边界检查\n";
