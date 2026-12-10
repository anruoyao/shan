<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/scripts/score-recovery.php';

function score_recovery_check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$statement = "INSERT INTO `ay_member` (`nickname`,`score`,`register_time`,`id`,`ucode`) VALUES\n" .
    "('O\\'Reilly',17,'2026-11-16 23:59:59',1,101)," .
    "('window',99,'2026-11-17 00:00:00',2,102)," .
    "('end',88,'2026-12-10 23:59:59',3,103)," .
    "('new',77,'2026-12-11 00:00:00',4,104);";
$rows = score_recovery_parse_insert($statement);
score_recovery_check(count($rows) === 4, 'mysqldump insert parser should retain every tuple');
score_recovery_check($rows[0]['score'] === 17 && $rows[0]['id'] === 1, 'parser should select only authorized fields');

$stream = fopen('php://memory', 'w+');
fwrite($stream, "SET NAMES utf8mb4;\n" . $statement . "\nINSERT INTO ay_other (id) VALUES (1);");
rewind($stream);
$streamRows = score_recovery_dump_rows($stream);
fclose($stream);
score_recovery_check(count($streamRows) === 4, 'dump scanner should ignore non-member statements');

$liveRows = array(
    array('id' => 1, 'ucode' => 101, 'register_time' => '2026-11-16 23:59:59', 'score' => 888),
    array('id' => 2, 'ucode' => 102, 'register_time' => '2026-11-17 00:00:00', 'score' => 999),
    array('id' => 3, 'ucode' => 103, 'register_time' => '2026-12-10 23:59:59', 'score' => 777),
    array('id' => 5, 'ucode' => 105, 'register_time' => '2026-11-20 10:00:00', 'score' => 123)
);
$plan = score_recovery_plan($rows, $liveRows);
score_recovery_check(count($plan['candidates']) === 4, 'all live accounts before Dec 11 should be candidates');
score_recovery_check($plan['newer'] === 1 && $plan['ambiguous'] === 0 && $plan['invalid'] === 0, 'newer accounts should remain untouched');
score_recovery_check($plan['candidates'][0]['target_score'] === 17, 'older account should restore backup score');
score_recovery_check($plan['candidates'][1]['target_score'] === 0 && $plan['candidates'][2]['target_score'] === 0, 'window accounts should force score to zero');
score_recovery_check($plan['candidates'][3]['target_score'] === 0, 'newly registered live account in window should also be zeroed');

$duplicate = $rows;
$duplicate[] = $rows[1];
$duplicatePlan = score_recovery_plan($duplicate);
score_recovery_check($duplicatePlan['ambiguous'] === 1, 'duplicate identity should block apply');

$negative = $rows;
$negative[] = array('id' => 9, 'ucode' => 109, 'register_time' => '2026-11-18 00:00:00', 'score' => -1);
$negativePlan = score_recovery_plan($negative);
score_recovery_check($negativePlan['invalid'] === 1, 'negative score should be rejected');

echo "积分恢复解析、日期窗口、零分优先级和歧义检测通过\n";
