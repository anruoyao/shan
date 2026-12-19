<?php
// 四项生产问题的静态回归：只检查受保护的数据流和失败路径，不连接生产数据库。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
function need_text($path, $needles, $label)
{
    $body = file_get_contents($path);
    if ($body === false) {
        throw new RuntimeException('无法读取 ' . $path);
    }
    foreach ($needles as $needle) {
        if (strpos($body, $needle) === false) {
            throw new RuntimeException($label . ' 缺少: ' . $needle);
        }
    }
    return $body;
}

$ajax = need_text($root . '/ajax.php', array(
    '$nickname=\'\';', '$ii=0;', '$name=$x[\'name\'] ?? \'\';', '$comment_=$x[\'comment\'] ?? \'\';',
    '$sutodychapter=$x[\'sutodychapter\'] ?? 0;', '$id=$x[\'id\'] ?? 0;'
), '书评回复');
if (preg_match('/\$[A-Za-z_]\w*\[[A-Za-z_]\w*\]/', $ajax)) {
    throw new RuntimeException('书评回复仍存在 PHP8 裸数组键');
}

$member = need_text($root . '/apps/home/controller/MemberController.php', array(
    "\$_FILES['wximg'])&&is_array", "\$_POST['wximg_remove'] ?? ''", 'sh_upload_image_info($wximg)', 'uf_($wximg,$uid,$wximgRemove)',
    'function uf_($file=null,$ucode=null,$remove=false)', 'move_uploaded_file($tmp,$path)', 'author_sql_text($relative)'
), '收款码上传');
if (strpos($member, "post('ycico2')") !== false) {
    throw new RuntimeException('收款码仍依赖未提交的 ycico2 字段');
}

$info = need_text($root . '/include/member/pc/info.html', array(
    'name="wximg_remove"', "\$id('wximg_remove').value='1';"
), '收款码表单');
$common = need_text($root . '/include/member/js/common.js', array(
    "\$id('wximg_remove')", "remove.value = '0'"
), '收款码前端状态');

$coverController = need_text($root . '/include/member/include/member.fun.php', array(
    "\$coverSubmitted=is_array(\$coverFile)", 'uf($coverFile,$scode,$bookId)===false',
    '封面上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！', 'delete from ay_content where id=$newBookId',
    "\$ico && !defined('AUTHOR_LAYOUT')"
), '作品封面');
$pbcode = need_text($root . '/include/pbcode.fun.php', array(
    'function uf($file=null,$scode=null,$id=null)', '$tmp=$file[\'tmp_name\'] ?? \'\';', 'getimagesize($tmp)', 'random_bytes(16)',
    'move_uploaded_file($tmp,$f)', 'update ay_content set ico=\'$xxx\'', 'if(!$dsql->amd('
), '封面通用上传');

$publish = need_text($root . '/include/chapter-publish.fun.php', array(
    'function sh_chapter_parse_appointment_time($value)',
    'function sh_chapter_appointment_editable($status, $scheduledAt, $now = null)'
), '预约时间工具');
$scheduleController = need_text($root . '/apps/home/controller/MemberController.php', array(
    '$schedule_editable=$chapter && sh_chapter_appointment_editable'
), '预约时间编辑');
$scheduleFun = need_text($root . '/include/member/include/member.fun.php', array(
    "array_key_exists('ycupdate',\$_POST)", 'q.update_time', 'a.status in(2,3)',
    'inner join ay_member_add_update q on q.xid=a.xid', 'count($scheduleRows)===1'
), '预约时间写入');
$scheduleTemplate = need_text($root . '/include/member/pc/yc_edit.html', array(
    'name="ycupdate"', '$schedule_editable', '当前有效的未来预约时间'
), '预约时间表单');
if (strpos($scheduleController . $scheduleFun, 'select min(') !== false || strpos($coverController, 'select min(') !== false) {
    throw new RuntimeException('作者侧预约展示仍使用 min(update_time)');
}

echo "PASS: 四项生产问题的数据流、PHP8.3 防护和失败回滚静态检查\n";
