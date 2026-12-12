<?php
// 一次性修复历史章节正文中的 HTML 实体转义；默认只预览，加 --apply 才写库。
// 目标：本书全部章节，以及全库已知的双重转义章节。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__, 2));
$config = require ROOT_PATH . '/config/database.php';
$db = $config['database'];

$bookId = 9626;
$doubleEscaped = array(10392, 25304);
$apply = in_array('--apply', $argv, true);

$mysqli = new mysqli($db['host'], $db['user'], $db['passwd'], $db['dbname'], (int) $db['port']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, '数据库连接失败：' . $mysqli->connect_error . "\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');

$rows = array();
$result = $mysqli->query('select xid,id,xtitle,content from ay_article where id=' . (int) $bookId);
while ($row = $result->fetch_assoc()) {
    $rows[(int) $row['xid']] = $row;
}
$result->free();

$xids = implode(',', array_map('intval', $doubleEscaped));
$result = $mysqli->query("select xid,id,xtitle,content from ay_article where xid in ($xids)");
while ($row = $result->fetch_assoc()) {
    $rows[(int) $row['xid']] = $row;
}
$result->free();

$updated = 0;
foreach ($rows as $row) {
    $before = $row['content'];
    $after = $before;
    // 双重转义需要连续解码，最多处理四层，正常内容第一轮后即稳定。
    for ($i = 0; $i < 4; $i++) {
        $next = html_entity_decode($after, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($next === $after) {
            break;
        }
        $after = $next;
    }
    if ($after === $before) {
        continue;
    }
    $updated++;
    echo ($apply ? '[修复] ' : '[预览] ') . 'xid=' . $row['xid'] . ' id=' . $row['id'] . ' ' . $row['xtitle'] . "\n";
    if ($apply) {
        $stmt = $mysqli->prepare('update ay_article set content=? where xid=? limit 1');
        $stmt->bind_param('si', $after, $row['xid']);
        $stmt->execute();
        $stmt->close();
    }
}
echo ($apply ? '已修复 ' : '待修复 ') . $updated . " 章\n";
$mysqli->close();
