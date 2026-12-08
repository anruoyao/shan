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
check_reader_feature(strpos($article, 'id="shParagraphComments" aria-labelledby="shParagraphCommentsTitle" hidden') !== false, '段评侧栏应默认关闭');
check_reader_feature(strpos($reader, 'ajax.php?my=xidcmt&xid=') !== false, '选择段落时必须读取段评');
check_reader_feature(strpos($article, 'if ($uid)') !== false && strpos($article, 'id="shParagraphCommentLogin"') !== false, '游客应看到登录入口');
check_reader_feature(strpos($ajax, "XID == 'xidcmt' && !\$id('shReadContent')") !== false, 'PC 侧栏应独立于旧弹层的尺寸和滚动逻辑');

require_once ROOT_PATH . '/include/paragraph-comment.fun.php';
$db = new class {
    public $queries = [];

    public function all($sql, $type)
    {
        $this->queries[] = $sql;
        return [['idx' => 2, 'total' => 3]];
    }
};
$marked = sh_pc_paragraph_comment_markers('<div id="bodybox"><p>甲</p><p>乙</p></div>', 17, $db);
check_reader_feature(count($db->queries) === 1 && strpos($db->queries[0], 'group by idx') !== false, '应一次查询章节各段评论数');
check_reader_feature(strpos($marked, 'data-comment-chapter="17" data-comment-paragraph="1" data-comment-count="0">甲') !== false, '零评论段落也应可点击');
check_reader_feature(strpos($marked, 'data-comment-chapter="17" data-comment-paragraph="2" data-comment-count="3">乙') !== false, '应按实际段号关联已有评论数');

fwrite(STDOUT, "PASS: PC 段评侧栏、段落编号与评论计数\n");
