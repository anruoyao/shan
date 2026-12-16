<?php
$root = dirname(__DIR__, 2);
define('ROOT_PATH', $root);
$config = require $root . '/config/database.php';
$database = $config['database'];
require_once $root . '/include/member/include/book-contract.fun.php';
$force = in_array('--force', $argv, true);

mysqli_report(MYSQLI_REPORT_OFF);
$connection = new mysqli(
    $database['host'],
    $database['user'],
    $database['passwd'],
    $database['dbname'],
    (int) $database['port']
);
if ($connection->connect_errno) {
    fwrite(STDERR, "无法连接本机数据库。\n");
    exit(1);
}
$connection->set_charset('utf8mb4');

$query = "SELECT bc.id,bc.book_id,bc.contract_no,c.title,m.username,m.nickname,m.usermobile,m.qq,m.xingming
    FROM ay_book_contract bc
    INNER JOIN ay_content c ON c.id=bc.book_id
    LEFT JOIN ay_member m ON m.ucode=bc.author_uid
    WHERE bc.source='legacy'
      AND bc.status IN ('signed','cancelled')
      " . ($force ? '' : "AND (bc.contract_file IS NULL OR bc.contract_file='')") . "
    ORDER BY bc.id";
$result = $connection->query($query);
if (!$result) {
    fwrite(STDERR, "读取历史签约记录失败。\n");
    $connection->close();
    exit(1);
}

$updateSql = 'UPDATE ay_book_contract SET contract_file=?,contract_data=?,updated_at=NOW() WHERE id=? AND source=\'legacy\'';
if (!$force) {
    $updateSql .= " AND (contract_file IS NULL OR contract_file='')";
}
$update = $connection->prepare($updateSql);
if (!$update) {
    fwrite(STDERR, "准备历史合同更新语句失败。\n");
    $result->free();
    $connection->close();
    exit(1);
}

$generated = 0;
$failed = 0;
while ($row = $result->fetch_assoc()) {
    $contractNo = (string) $row['contract_no'];
    $datePart = substr($contractNo, strrpos($contractNo, '-') + 1);
    $dateObject = DateTime::createFromFormat('Ymd', $datePart);
    $date = $dateObject ? $dateObject->format('Y-m-d') : date('Y-m-d');
    $book = array('id' => $row['book_id'], 'title' => $row['title']);
    $profile = array(
        'username' => $row['username'],
        'nickname' => $row['nickname'],
        'usermobile' => $row['usermobile'],
        'qq' => $row['qq'],
        'xingming' => $row['xingming']
    );
    $snapshot = book_contract_snapshot($book, $profile, $contractNo, $date, true);
    $fileName = '';
    if (!book_contract_generate_docx((int) $row['id'], (int) $row['book_id'], $snapshot, $fileName)) {
        $failed++;
        continue;
    }
    $encoded = base64_encode(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $contractId = (int) $row['id'];
    $update->bind_param('ssi', $fileName, $encoded, $contractId);
    if (!$update->execute()) {
        @unlink($root . '/uploads/contracts/' . $fileName);
        $failed++;
        continue;
    }
    $generated++;
}

$update->close();
$result->free();
$connection->close();
echo '历史合同生成完成：' . $generated . ' 份；失败：' . $failed . ' 份。' . PHP_EOL;
exit($failed > 0 ? 1 : 0);
