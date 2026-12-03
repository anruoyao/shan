<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));

function check_reader_feature($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$article = file_get_contents(ROOT_PATH . '/template/tpl/html/article.html');
$reader = file_get_contents(ROOT_PATH . '/template/tpl/js/reader.js');
$ajax = file_get_contents(ROOT_PATH . '/template/tpl/js/ajax.js');

check_reader_feature(strpos($article, 'id="shReadContent"') !== false, '阅读正文必须可供段落选择');
check_reader_feature(strpos($article, 'id="shParagraphCommentForm"') !== false, '阅读页必须包含段评提交表单');
check_reader_feature(strpos($reader, 'querySelectorAll("p")') !== false, '段落序号必须按正文段落计算');
check_reader_feature(strpos($reader, 'ajax.php?my=xidcmt&xid=') !== false, '选择段落时必须读取段评');
check_reader_feature(strpos($reader, 'typeof uid === "undefined"') !== false, '提交段评前必须兼容检查登录状态');
check_reader_feature(strpos($ajax, "xidcmt") !== false && strpos($ajax, "shReadContent") !== false, '旧弹层 AJAX 布局不得裁切 PC 内嵌评论区');

fwrite(STDOUT, "PASS: PC 段评交互与旧 AJAX 评论区布局兼容\n");
