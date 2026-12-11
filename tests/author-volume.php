<?php
// 无数据库连接的分卷校验和历史计费标签回归。
require_once dirname(__DIR__) . '/include/author-volume.fun.php';
function author_object_id($value) {
    if ((!is_string($value) && !is_int($value)) || !ctype_digit((string) $value)) return 0;
    $id = (int) $value;
    return $id > 0 && (string) $id === ltrim((string) $value, '0') ? $id : 0;
}
function volume_check($value, $message) {
    if (!$value) throw new RuntimeException($message);
}
class VolumeFixtureResult {
    public function fetch_assoc() { return array('total' => 2); }
}
class VolumeFixtureDatabase {
    public $ready = true;
    public function query($sql) { return new VolumeFixtureResult(); }
    public function all($sql, $type = null) {
        if (strpos($sql, 'select volume_id,title') === 0) return array(array('volume_id' => 1, 'title' => '第一卷', 'sort_order' => 1));
        if (strpos($sql, 'select m.xid') === 0) return array(array('xid' => 12, 'volume_id' => 1));
        return array(array('xid' => 10, 'status' => 1), array('xid' => 11, 'status' => 3), array('xid' => 12, 'status' => 1));
    }
}
volume_check(sh_author_volume_title(' 第一卷 ') === '第一卷', '卷名未去除空白');
volume_check(sh_author_volume_ids('10,12,10') === array(10,12), '批量章节未去重');
foreach (array('', '1,0', '1,-2', '1,2 OR 1=1', array('1'), implode(',', range(1,501))) as $invalid) {
    try {
        sh_author_volume_ids($invalid);
        throw new RuntimeException('接受了无效章节列表');
    } catch (InvalidArgumentException $expected) {}
}
foreach (array('', str_repeat('卷',81), array('title')) as $invalid) {
    try {
        sh_author_volume_title($invalid);
        throw new RuntimeException('接受了无效卷名');
    } catch (InvalidArgumentException $expected) {}
}
$GLOBALS['free_chapter'] = 1;
$GLOBALS['chapter_jb'] = 7;
$GLOBALS['vip_all'] = '';
$db = new VolumeFixtureDatabase();
$book = array('id' => 5, 'gid' => 1, 'jinbi' => 10, 'jifen' => 0);
volume_check(sh_author_volume_ready($db), '未检测分卷表');
$data = sh_author_volume_data($db,$book);
volume_check($data['billing'] === array(10 => '免费', 11 => '未发布', 12 => '付费 · 7 金币'), '免费阈值错误或未发布章节参与计数');
volume_check($data['assignments'][12] === 1 && $data['labels'][0] === '未分卷', '章节分卷错误');
$book['jifen'] = 10;
volume_check(sh_author_volume_data($db,$book)['billing'][12] === '沿用作品权限', '积分模式被错误标为金币');
$book['gid'] = 0;
volume_check(sh_author_volume_data($db,$book)['billing'][12] === '免费', '免费作品被标为付费');
$GLOBALS['vip_all'] = '2-10-0';
volume_check(sh_author_volume_data($db,$book)['billing'][12] === '付费 · 7 金币', '全站权限未被计入');
print "author-volume validation and legacy billing labels passed\n";
