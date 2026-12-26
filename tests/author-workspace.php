<?php
namespace core\basic {
    class Controller {}
}
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    define('ROOT_PATH', dirname(__DIR__));
    function is_mobile() { return true; }
    function session($key, $value = null) { return $key === 'pboot_ucode' ? 1 : null; }
    function pbcode($section, $action) { return '/index.php?p=/' . $section . '/' . $action; }
    function catoption() { return '<option>测试栏目</option>'; }
    function ico() { return '/cover.jpg'; }
    function check_workspace($condition, $message) {
        if (!$condition) throw new RuntimeException($message);
    }
    require ROOT_PATH . '/apps/home/controller/MemberController.php';
    require ROOT_PATH . '/include/reader.fun.php';
    require ROOT_PATH . '/wap/include/catalog.fun.php';
    require ROOT_PATH . '/wap/include/home.fun.php';

    $dsql = new class {
        public $book = [
            'id' => 7, 'uid' => 1, 'title' => '测试作品', 'author' => '测试作者', 'status' => 1,
            'scode' => 11, 'mcode' => 18, 'ico' => '', 'pics' => '', 'visits' => 203, 'update_time' => '2026-12-26',
            'description' => '<p>&ldquo;诽谤！&rdquo;&nbsp;A &amp; B</p><p>&amp;ldquo;旧稿&#8221; &lt;示例&gt;</p>'
        ];
        private $sql;
        public function query($sql) { $this->sql = $sql; return $this; }
        public function fetch_assoc() {
            if (strpos($this->sql, 'from ay_author_draft ') !== false) {
                return ['id' => 42, 'book_id' => 7, 'xid' => 0, 'revision' => 8, 'title' => '续写',
                    'content' => '<p>正文 &amp; &lt;字面文字&gt;</p>', 'author_say' => '', 'updated_at' => '2026-12-26 11:18:01'];
            }
            return $this->book;
        }
        public function one($sql, $type) {
            if (strpos($sql, 'from ay_content ') !== false) return $this->book;
            return ['name' => '仙侠', 'sign' => 1];
        }
    };
    // 控制器和模板应在不同作用域运行，防止局部变量掩盖未传递的版本号。
    $controller = new class extends \app\home\controller\MemberController {
        public function __construct() {}
        public function tpl($tpl, $forceWap = false) { include ROOT_PATH . '/include/member/pc/yc_add.html'; }
    };
    $page = '7';
    $QUERY_STRING_ARR = ['yc_add', '7', '42'];
    ob_start();
    $controller->yc_add();
    $editor = ob_get_clean();
    check_workspace(strpos($editor, 'id="authorDraftRevision" value="8"') !== false, '继续写作表单应使用数据库版本');
    check_workspace(preg_match('/var authorDraftConfig = (.+);/', $editor, $config) &&
        json_decode($config[1], true)['draftRevision'] === 8, '自动保存应使用同一版本');
    check_workspace(strpos($editor, 'data-draft-text="正文 &amp; &lt;字面文字&gt;') !== false, '手机纯文本框应安全回填草稿正文');
    $plain = "第一行\n第二行 & <原文>";
    check_workspace(author_draft_plain_text(author_draft_editor_content($plain, 1)) === $plain, 'App 草稿只改标题后不应多出空行');

    $my = 'yc';
    $page = 1;
    $expected = '“诽谤！” A &amp; B “旧稿” &lt;示例&gt;';
    check_workspace(strpos(big_list('7'), 'class="aw-work-card__desc">' . $expected . '</p>') !== false, '作品卡片应还原引号且只转义一次');
    check_workspace(strpos(ycbook($dsql->book), 'class="aw-book-summary__desc">' . $expected . '</p>') !== false, '章节管理的作品概要应与卡片一致');
    check_workspace(sh_e(sh_short($dsql->book['description'])) === $expected, 'PC 简介应还原实体并安全输出');
    check_workspace(sh_book_description_text('甲<br>乙', true) === "甲\n乙", '详情页保留换行');
    check_workspace(sh_wap_home_legacy_description('&ldquo;甲&rdquo; &amp; 乙') === '“甲”&乙', '移动首页应先还原标点再截短');
    check_workspace(sh_book_description_text('&AMP;lt; &LT;原文&GT;') === '&lt; <原文>', 'App 字面文本不能被递归解码');
    $dsql->book['description'] = str_repeat('甲', 99) . '&#x1F4DA;后文';
    check_workspace(strpos(big_list('7'), str_repeat('甲', 99) . '📚…</p>') !== false, '简介应按解码后的字符截取，不截断实体或表情');
    $dsql->book['description'] = '<p>&nbsp;</p>';
    check_workspace(strpos(big_list('7'), '>暂无简介</p>') !== false, '空简介不显示多余的省略号');
    echo "PASS: 续写版本回填、作品卡片、概要与 PC/WAP 简介显示\n";
}
