<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/include/book-characters.fun.php';
require dirname(__DIR__) . '/wap/include/book-detail.fun.php';

function check($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

function ico($path, $absolute = null) { return 'https://example.test' . $path; }
function pbcode($section, $action) { return '/index.php?p=/' . $section . '/' . $action; }
function wapbase($type) { return 'https://example.test/wap/'; }

$avatar = '/uploads/thumb/characters/7/' . str_repeat('a', 32) . '.png';
$name = '林遥 & 旅人';
$stored = [
    ['name' => $name, 'role' => '主角', 'description' => "青崖一脉。\n游历四海。", 'avatar' => $avatar],
    ['name' => '沈枝', 'role' => '同门', 'description' => '', 'avatar' => ''],
];
$current = ['revision' => 3, 'cards' => $stored];
$form = ['characters_revision' => '3', 'characters_complete' => '1'];
$form['characters'] = [0 => ['name' => ' 林遥 ', 'role' => '主角', 'description' => "一行\r\n二行"],
    2 => ['name' => '叶归', 'avatar' => $avatar]];
$cards = sh_book_characters_form($form, $current);
check(array_keys($cards) === [0, 2], '删除中间行后应保留剩余角色顺序和头像对应关系');
check($cards[0]['name'] === '林遥' && $cards[0]['description'] === "一行\n二行", '应保留多行纯文本');
check($cards[0]['avatar'] === $avatar && $cards[2]['avatar'] === '', '只能沿用服务端保存的同书头像');
$form['characters'][0]['remove_avatar'] = '1';
check(sh_book_characters_form($form, $current)[0]['avatar'] === '', '应允许移除头像');
check(sh_book_characters_form(array_diff_key($form, ['characters' => true]), $current) === [], '应允许清空角色卡');
foreach ([['characters_revision' => '2'] + $form, ['characters_complete' => '0'] + $form,
    ['characters' => [['name' => '　']]] + $form, ['characters' => [['name' => str_repeat('字', 41)]]] + $form] as $invalid) {
    try {
        sh_book_characters_form($invalid, $current);
        throw new RuntimeException('应拒绝陈旧、截断或无效的表单');
    } catch (ShBookCharacterEditException $expected) {
    }
}

$db = new class($stored) {
    public $ready = false;
    public $published = true;
    private $stored;

    public function __construct($stored) { $this->stored = $stored; }
    public function query($sql, $connection)
    {
        check($connection === 'slave' && strpos($sql, 'information_schema.TABLES') !== false, '应在读连接探测迁移');
        return new class($this->ready) {
            private $ready;
            public function __construct($ready) { $this->ready = $ready; }
            public function fetch_assoc() { return $this->ready ? ['ok' => 1] : null; }
            public function free() {}
        };
    }
    public function one($sql, $type)
    {
        check($this->ready && strpos($sql, 'c.id=7 and c.status=1 and c.mcode=18') !== false, '应按已上架小说读取同书角色');
        return $this->published ? ['cards' => json_encode($this->stored)] : [];
    }
};
check(sh_book_characters_public($db, 7) === [], '旧库应继续返回空角色列表');
$db->ready = true;
$db->published = false;
check(sh_book_characters_public($db, 7) === [], '待审或下架作品不应返回角色卡');
$db->published = true;
$public = sh_book_characters_public($db, 7);
check(array_column($public, 'name') === [$name, '沈枝'], '应输出有序公开角色列表');
check($public[0]['avatar'] === ico($avatar) && $public[1]['avatar'] === '', '公开头像应为完整网址，无头像时留空');

$id = 7;
$author = '测试作者';
$over = '连载';
$likes = 0;
$sh_wap_book_detail = sh_wap_book_detail_defaults();
function render_panels($sh_wap_book_detail, $id, $author, $over, $likes)
{
    ob_start();
    require dirname(__DIR__) . '/wap/template/book-panels.html';
    return ob_get_clean();
}
check(strpos(render_panels($sh_wap_book_detail, $id, $author, $over, $likes), 'book-character-rail') === false, '手机网页应隐藏空角色区');
$sh_wap_book_detail['characters'] = $public;
$html = render_panels($sh_wap_book_detail, $id, $author, $over, $likes);
check(strpos($html, '林遥 &amp; 旅人') !== false && strpos($html, $public[0]['avatar']) !== false, '手机网页应安全输出角色资料和头像');
check(substr_count($html, 'data-book-character>') === 2 && strpos($html, '游历四海。') !== false, '角色列表及完整介绍应由服务端渲染');
echo "PASS: 角色卡校验、公开数据与 WAP 模板\n";
