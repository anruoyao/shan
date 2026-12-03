<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/include/reader.fun.php';

function pbcode($type, $id = 0) { return '/' . $type . '/' . $id . '/'; }

function check_chapter_marker($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dsql = new class {
    public $book = array('jinbi' => 10, 'jifen' => 0);
    public function all($sql, $unused = null)
    {
        return array(
            array('xid' => 11, 'xtitle' => '免费章'),
            array('xid' => 12, 'xtitle' => '订阅章'),
        );
    }
    public function one($sql, $unused = null) { return $this->book; }
};

function paid_marker_count($html)
{
    return substr_count($html, 'class="sh-chapter__paid"');
}

$GLOBALS['chapter_jb'] = 5;
$GLOBALS['free_chapter'] = 1;
$html = sh_chapter_list(1);
check_chapter_marker(paid_marker_count($html) === 1, '免费章不应标记，免费章之后的有效章节应标记');
check_chapter_marker(strpos($html, '免费章') < strpos($html, '订阅章'), '章节顺序应保持原样');
check_chapter_marker(strpos($html, 'aria-label="订阅章节"') !== false, '订阅提示应包含可访问名称');

$GLOBALS['chapter_jb'] = 0;
check_chapter_marker(paid_marker_count(sh_chapter_list(1)) === 0, '关闭单章金币价格时不应显示标记');
$GLOBALS['chapter_jb'] = 5;
$dsql->book = array('jinbi' => 0, 'jifen' => 10);
check_chapter_marker(paid_marker_count(sh_chapter_list(1)) === 0, '全书积分价不应误显示为单章金币订阅');

$css = file_get_contents(ROOT_PATH . '/template/tpl/css/reader-pc.css');
$buttonRule = strpos($css, '.sh-book-page .sh-comments .CommentBox .c .btn');
check_chapter_marker($buttonRule !== false, 'PC 评论按钮布局覆盖必须存在');
check_chapter_marker(strpos($css, 'height: auto;', $buttonRule) !== false, '评论按钮容器高度应自适应');
check_chapter_marker(strpos($css, 'overflow: visible;', $buttonRule) !== false, '评论按钮容器不得裁切内容');

fwrite(STDOUT, "PASS: 免费/付费章节边界、无单章价格、章节顺序与 PC 评论按钮布局\n");
