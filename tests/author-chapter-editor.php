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
require_once $root . '/apps/common/function.php';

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
    $visible = preg_replace('/[\s\x{00a0}　]+/u', '', $expected);
    check_chapter_editor(author_chapter_length($stored) === mb_strlen($visible, 'UTF-8'), '快速计数必须与旧编辑器的可见字符一致');
}
check_chapter_editor(author_chapter_length("甲\r\n　B\t\u{00a0}😀") === 3, '纯文本快速计数应跳过各种空白并保留扩展字符');
check_chapter_editor(author_chapter_length('hello 世界!') === 8, '中英文混排按可见字符计数，不按 UTF-8 字节估算');
check_chapter_editor(author_chapter_length('<p>甲&amp;乙<br> 123</p>') === 6, '章节统计剔除 HTML 标签、实体解码并忽略空白');
check_chapter_editor(author_chapter_length('A&#x1F600; B') === 3, '章节统计将实体与扩展 Unicode 字符各计一个');
check_chapter_editor(author_stored_chapter_length('https://example.com/chapter') === null, '列表统计不会为远程章节发起外部请求');
check_chapter_editor(author_stored_chapter_length('135') === 3, '正文长度函数按正文文本计数，不把章节 ID 当正文');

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
check_chapter_editor(strpos($page, 'id="chapterWordCount"') !== false, '章节编辑页面显示实时字数区域');
check_chapter_editor(strpos(file_get_contents($root . '/include/member/pc/yc_add.html'), 'id="chapterWordCount"') !== false, '新增章节页面显示实时字数区域');
$addTemplate = file_get_contents($root . '/include/member/pc/yc_add.html');
check_chapter_editor(strpos($addTemplate, '$article?$chapterDraftTitle:\'\'') !== false, '新增章节标题不得默认回填作品标题');
check_chapter_editor(strpos($addTemplate, '后续新增章节不会自动沿用或提醒之前的预约') !== false, '定时发布区域应提示作者留意已预约时间');
check_chapter_editor(strpos($addTemplate, 'author-drafts.js?v=20261226-draft-revision') !== false, '自动保存脚本应使用更新后的缓存版本');
check_chapter_editor(substr_count($addTemplate, 'data-draft-save-state') === 2, '编辑器顶部和底部都应显示保存状态');
check_chapter_editor(strpos($addTemplate, 'id="chapterDraftPicker"') !== false, '新章节应提供草稿选择弹窗');
check_chapter_editor(strpos($addTemplate, 'id="draftSaveState" role="status"') !== false, '新增章节编辑器应显示自动保存状态');
check_chapter_editor(trim(file_get_contents($root . '/include/member/wap/yc_add.html')) === '{include file=../../../include/member/pc/yc_add.html}', 'WAP 应共用支持自动保存的新增章节模板');
$draftScript = file_get_contents($root . '/include/member/js/author-drafts.js');
check_chapter_editor(strpos($draftScript, 'setTimeout(save, 3000)') !== false, '草稿自动保存应在输入停顿 3 秒后执行');
check_chapter_editor(strpos($draftScript, 'sh-site-notice:failed') !== false, '发布失败后应恢复草稿保存与离开保护');
$chapterTemplate = file_get_contents($root . '/include/member/pc/yc_chapter.html');
check_chapter_editor(strpos($chapterTemplate, 'toggleChapterOrder') !== false, '章节管理应提供倒序操作');
check_chapter_editor(strpos($chapterTemplate, '恢复顺序') !== false, '章节倒序后应可以恢复原顺序');
$memberFunctions = file_get_contents($root . '/include/member/include/member.fun.php');
check_chapter_editor(strpos($memberFunctions, 'on duplicate key update id=LAST_INSERT_ID(id)') !== false, '同一作品的自动保存应更新已有草稿而非重复新增');
$register = file_get_contents($root . '/include/member/pc/register.html');
check_chapter_editor(strpos($register, 'name="nickname"') !== false && strpos($register, 'nickname = username') === false, '注册独立提交公开笔名，不再复制登录账号');
check_chapter_editor(strpos($register, '请勿填写手机号') !== false, '注册页提示笔名为公开信息');
check_chapter_editor(trim(file_get_contents($root . '/include/member/wap/yc_edit.html')) === '{include file=../../../include/member/pc/yc_edit.html}', 'WAP 应共用已修复的模板');

echo "PASS: 作家专区正文回填、历史排版、重复回填与模板转义\n";
