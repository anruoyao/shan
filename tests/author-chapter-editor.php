<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 用内存样本渲染实际模板，不访问数据库或真实章节。
function is_mobile() { return true; }
function session($key, $value = null) { return $key === 'pboot_ucode' ? 1 : null; }
function pbcode($section, $action) { return '/index.php?p=/' . $section . '/' . $action; }
function catoption($type, $scode) { return '<option selected value="1">测试栏目</option>'; }
function check_chapter_editor($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
require $root . '/include/member/include/member.fun.php';

$cases = array(
    array("第一段\r\n\r\n\t第二段\r第三段", "第一段\n\n\t第二段\n第三段"),
    array("甲\n\n\n\n乙\n", "甲\n\n\n\n乙\n"),
    array("第一段<br />\r\n<BR><br /><br><br>&nbsp; &amp;nbsp;&#160;&#xA0;第二段", "第一段\n\n     第二段"),
    array("<p>甲<strong>乙</strong></p>\n<p>丙</p>", "甲乙\n丙\n"),
    array('甲&lt;BR /&gt;乙 &lt;章&gt; 2<3 &amp; B', "甲\n乙 <章> 2<3 & B"),
    array('甲&nbsp乙', '甲 乙'),
    array('', '')
);
foreach ($cases as list($stored, $expected)) {
    $formatted = author_chapter_editor_html($stored);
    check_chapter_editor(author_chapter_editor_text($formatted) === $expected, '旧章节应以真实换行和空格回填：' . $stored);
    check_chapter_editor(author_chapter_editor_html($formatted) === $formatted, '再次回填不应叠加换行标记');
}

$dsql = new class {
    public function one($sql, $unused) { return array('table' => 'ay_article'); }
};
$id = 1;
$xid = 2;
$scode = 1;
$title = '测试作品';
$xtitle = '测试章节';
$author_say = '测试作者的话';
$content = '<b>甲</b><br />&nbsp;乙 &lt;/textarea&gt;';
$template = $root . '/include/member/pc/yc_edit.html';
ob_start();
include $template;
$page = ob_get_clean();
check_chapter_editor(preg_match('~<textarea\b[^>]*\bid="yccontent"[^>]*>(.*?)</textarea>~s', $page, $field) === 1, '应渲染章节正文文本框');
check_chapter_editor(html_entity_decode(substr($field[1], 1), ENT_QUOTES | ENT_HTML5, 'UTF-8') === "甲\n 乙 </textarea>", '文本框只显示正文，且闭合标签应保持转义');
check_chapter_editor(strpos($field[0], 'data-editor-html="&lt;b&gt;甲&lt;/b&gt;&lt;br&gt;&amp;nbsp;乙 &amp;lt;/textarea&amp;gt;"') !== false, '富文本初值应保留格式并安全转义');
check_chapter_editor(trim(file_get_contents($root . '/include/member/wap/yc_edit.html')) === '{include file=../../../include/member/pc/yc_edit.html}', 'WAP 应共用已修复的模板');

echo "PASS: 作家专区正文回填、历史排版、重复回填与模板转义\n";
