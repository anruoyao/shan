<?php
// 在隔离 MySQL 容器中创建空的 author_draft_picker_test 库，再传入临时 Unix socket。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$socket = realpath($argv[1] ?? '') ?: '';
if (!preg_match('~^/tmp/shbook-draft-picker-mysql\.[a-zA-Z0-9]+/mysqld\.sock$~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('必须指定隔离测试容器的临时 Unix socket');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '', 'author_draft_picker_test', 0, $socket);
$db->set_charset('utf8mb4');
$dsql = new class($db) {
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function query($sql) { return $this->db->query($sql); }
    public function all($sql, $type) { return $this->query($sql)->fetch_all(MYSQLI_ASSOC); }
    public function one($sql, $type) { return $this->query($sql)->fetch_assoc(); }
    public function amd($sql) { $this->query($sql); return $this->db->affected_rows; }
    public function insertId() { return $this->db->insert_id; }
};
function is_mobile() { return false; }
function get_datetime() { return '2026-12-06 13:15:00'; }
function check_picker($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function apply_picker_sql($db, $file) {
    $db->multi_query(file_get_contents(__DIR__ . '/../upgrade/sql/' . $file));
    do {
        if ($result = $db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());
}
require __DIR__ . '/../include/member/include/member.fun.php';

$db->query('create table ay_content (id int unsigned primary key, uid int unsigned, title varchar(255))');
$db->query("insert into ay_content values (7,1,'作品甲'),(8,1,'作品乙'),(9,2,'作品丙')");
apply_picker_sql($db, '20261205_author_draft.sql');
$old = author_draft_save(1, 7, 0, '旧稿', '<p>旧正文</p>');
check_picker($old > 0 && $old < 4294967296, '旧版草稿编号应保留');
apply_picker_sql($db, '20261206_author_draft_picker.sql');
apply_picker_sql($db, '20261206_author_draft_picker.sql');
check_picker(author_draft_picker_ready(), '迁移后应启用草稿提醒');
check_picker(author_draft_find(1, $old)['title'] === '旧稿', '迁移应保留历史草稿');

$key = str_repeat('a', 32);
check_picker(author_draft_save(1, 7, 0, '第一稿', '<p>甲</p>', '', 0, $key) === false, '缺少版本的页面不能写入云草稿');
$first = author_draft_save(1, 7, 0, '第一稿', '<p>甲</p>', '', 0, $key, 0);
$second = author_draft_save(1, 7, 0, '第二稿', '<p>乙</p>', '', 0, str_repeat('b', 32), 0);
check_picker($first >= 4294967296 && $second > $first, '同一作品应分配互不冲突的草稿编号');
check_picker(author_draft_save(1, 7, 0, '第一稿', '<p>甲</p>', '', 0, $key, 0) === $first, '首次保存重试应复用相同记录');
check_picker(author_draft_save(1, 7, 0, '第一稿', '不同内容', '', 0, $key, 0) === false, '首次保存重试不能覆盖不同内容');
author_draft_save(1, 8, 0, '另一本书的稿', '其他内容', '', 0, $key, 0);
author_draft_save(2, 9, 0, '别的作者的稿', '其他内容', '', 0, $key, 0);
check_picker(array_map('intval', array_column(author_draft_picker_rows(1, 7), 'id')) === [$second, $first, $old], '弹窗应按时间和编号排序且限定作品与作者');
check_picker(author_draft_save(2, 7, 0, '不能改', '无效内容', '', $first, '', 1) === false, '不能更新其他作者的草稿');
check_picker(author_draft_save(1, 8, 0, '不能改', '无效内容', '', $first, '', 1) === false, '不能更新另一作品的草稿');
check_picker(!author_draft_set_muted(2, 7, $first, true), '不能关闭其他作者的提醒');

$db->query("update ay_author_chapter_draft set updated_at='2026-12-05 07:15:00' where id=$first");
check_picker(author_draft_set_muted(1, 7, $first, true), '应能关闭一份草稿的提醒');
check_picker(author_draft_find(1, $first)['updated_at'] === '2026-12-05 07:15:00', '关闭提醒不应改变保存时间');
check_picker((int)author_draft_find(1, $first)['revision'] === 2, '重开草稿应读到更改提醒后的版本');
check_picker(author_draft_save(1, 7, 0, '第一稿', '<p>甲修改后</p>', '', $first, '', 2) === $first, '应能继续保存关闭提醒的草稿');
check_picker(author_draft_save(1, 7, 0, '第一稿', '过期页面', '', $first, '', 2) === false, '已失效的版本不能覆盖新稿');
check_picker(author_draft_find(1, $first)['content'] === '<p>甲修改后</p>', '冲突后保留最新内容');
check_picker((int)author_draft_find(1, $first)['picker_muted'] === 1, '正文保存不应重开提醒');
check_picker(array_map('intval', array_column(author_draft_picker_rows(1, 7), 'id')) === [$second, $old], '已关闭的草稿应从弹窗移除');
check_picker(in_array($first, array_map('intval', array_column(author_draft_rows(1), 'id')), true), '已关闭的草稿仍应留在草稿箱');
check_picker(author_draft_set_muted(1, 7, $first, false), '应能恢复草稿提醒');
check_picker(author_draft_set_muted(1, 7, $old, true), '应能关闭历史草稿的提醒');
check_picker(array_map('intval', array_column(author_draft_picker_rows(1, 7), 'id')) === [$second, $first], '历史和新草稿应各自保存提醒状态');
check_picker(author_draft_delete_submitted(1, 7, $first), '提交成功后应能清理指定草稿');
check_picker(author_draft_find(1, $second)['content'] === '<p>乙</p>', '清理指定草稿不应影响同书其他草稿');
check_picker(author_draft_save(1, 7, 0, '不能改', '无效内容', '', $first, '', 4) === false, '失效编号不应回退创建或更新其他草稿');
check_picker(!author_draft_delete(2, $second) && author_draft_delete(1, $second), '删除应限定草稿和作者');
check_picker(author_draft_find(1, $old)['title'] === '旧稿', '清理新草稿不应影响历史草稿');
check_picker(author_draft_save(1, 7, 0, '旧稿', '继续写作', '', $old, '', 2) === $old, '旧表草稿也应能按当前版本续写');
check_picker(author_draft_save(1, 7, 0, '旧稿', '旧版本', '', $old, '', 2) === false, '旧表草稿也应防止过期覆盖');
echo "PASS: 草稿迁移、独立保存、首次重试、版本冲突、提醒偏好和提交清理\n";
