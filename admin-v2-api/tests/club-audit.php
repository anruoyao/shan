<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;
use Shan\AdminV2\Archive;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function clubIntegrationCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function clubIntegrationReject(int $status, Closure $operation): void
{
    try {
        $operation();
    } catch (ClubException $error) {
        clubIntegrationCheck($error->getCode() === $status, 'Unexpected status from the synthetic club write.');
        return;
    }
    throw new RuntimeException('The synthetic club write should have been rejected.');
}

const CLUB_AUDIT_TEST_DSN = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
clubIntegrationCheck(getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') === 'shan_admin_v2_test'
    && getenv('ADMIN_V2_DSN') === CLUB_AUDIT_TEST_DSN
    && getenv('ADMIN_V2_AUDIT_DSN') === CLUB_AUDIT_TEST_DSN
    && getenv('ADMIN_V2_AUDIT_DB_USER') === 'shan_legacy_audit', 'Refusing club audit integration outside the isolated test instance.');
$rootPassword = getenv('MYSQL_ROOT_PASSWORD');
$appPassword = getenv('ADMIN_V2_DB_PASSWORD');
$auditPassword = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
clubIntegrationCheck(is_string($rootPassword) && $rootPassword !== '' && is_string($appPassword) && $appPassword !== ''
    && is_string($auditPassword) && $auditPassword !== '' && getenv('ADMIN_V2_DB_USER') === 'shan_admin_v2',
    'The isolated club audit credentials are not configured.');

$repo = dirname(__DIR__, 2);
require_once $repo . '/apps/home/model/ClubException.php';
require_once $repo . '/apps/home/model/ClubModel.php';
require_once $repo . '/include/club-audit.php';
require_once dirname(__DIR__) . '/src/Archive.php';

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 3,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
];
$root = new PDO(CLUB_AUDIT_TEST_DSN, 'root', $rootPassword, $options);
$schema = 'shan_admin_v2_test_club_' . bin2hex(random_bytes(8));
// No IF NOT EXISTS: a collision must abort rather than write an existing schema.
$root->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$db = new PDO("mysql:host=127.0.0.1;port=13306;dbname=$schema;charset=utf8mb4", 'root', $rootPassword, $options);
$root = null;
clubIntegrationCheck($db->query('SELECT DATABASE()')->fetchColumn() === $schema, 'Unexpected synthetic club schema.');
$fixture = file_get_contents($repo . '/tests/fixtures/club.sql');
clubIntegrationCheck(is_string($fixture), 'Cannot read the synthetic club fixture.');
$fixture = preg_replace('/^(?:CREATE DATABASE shbook_club_fixture [^;]+|USE shbook_club_fixture);\R/m', '', $fixture, -1, $removed);
clubIntegrationCheck(is_string($fixture) && $removed === 2, 'The fixture schema directives are not as expected.');
$migrations = [$fixture];
foreach (['20261220_club.sql', '20261222_club_media_flags.sql'] as $migration) {
    $sql = file_get_contents($repo . '/upgrade/sql/' . $migration);
    clubIntegrationCheck(is_string($sql), 'Cannot read an existing club migration.');
    $migrations[] = $sql;
}
foreach ($migrations as $sql) {
    foreach (explode(";\n", $sql) as $statement) {
        if (trim($statement) !== '') {
            $db->query($statement)->closeCursor();
        }
    }
}

$baseCode = random_int(1_000_000_000_000, 9_999_999_999_990);
$codes = [$baseCode + 1, $baseCode + 2, $baseCode + 3];
$member = $db->prepare('UPDATE ay_member SET ucode=? WHERE id=?');
foreach ($codes as $index => $code) {
    $member->execute([(string) $code, 5001 + $index]);
    clubIntegrationCheck($member->rowCount() === 1, 'Missing synthetic member.');
}
$admin = random_int(10_000_000, 2_000_000_000);
$statement = $db->prepare('UPDATE ay_user SET id=? WHERE id=1');
$statement->execute([$admin]);
clubIntegrationCheck($statement->rowCount() === 1, 'Missing synthetic moderation account.');

$reader = new PDO(CLUB_AUDIT_TEST_DSN, 'shan_admin_v2', $appPassword, $options);
$beforeHead = $reader->query('SELECT last_event_id,last_hash FROM ay_v2_audit_chain WHERE id=1')->fetch();
clubIntegrationCheck(is_array($beforeHead), 'Missing test audit chain head.');
$eventsQuery = $reader->prepare("SELECT * FROM ay_v2_audit_events WHERE id>? AND action LIKE 'club.content.%'
    AND ((actor_type='member' AND actor_id IN (?,?,?)) OR (actor_type='legacy_admin' AND actor_id=?)) ORDER BY id");
$events = static function () use ($eventsQuery, $beforeHead, $codes, $admin): array {
    $eventsQuery->execute([(int) $beforeHead['last_event_id'], ...array_map('strval', $codes), (string) $admin]);
    return $eventsQuery->fetchAll();
};

$marker = 'club_private_fixture_';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.23';
$_SERVER['HTTP_USER_AGENT'] = $marker . 'user_agent';
$_SERVER['HTTP_X_REQUEST_ID'] = $marker . 'request';
$key = static fn (): string => bin2hex(random_bytes(16));
$model = new ClubModel($db);
clubIntegrationCheck($model->ready(), 'Fresh club fixture is not ready.');
$model->setAuditObserver(sh_club_audit_observer('legacy_member_web'));
$topicKey = $key();
$topic = $model->createTopic(5001, 'discussion', $marker . 'title', $marker . 'body', [910001], $topicKey);
clubIntegrationCheck($model->createTopic(5001, 'discussion', $marker . 'replay', $marker . 'body', [], $topicKey) === $topic,
    'Topic replay changed the existing return value.');
$model->editTopic(5001, $topic, 1, 'discussion', $marker . 'edited', $marker . 'body', []);
clubIntegrationReject(409, fn () => $model->editTopic(5001, $topic, 1, 'discussion', $marker . 'conflict', $marker . 'body', []));

$model->setAuditObserver(sh_club_audit_observer('legacy_member_app'));
$replyKey = $key();
$repostKey = $key();
$reply = $model->createReply(5002, $topic, $marker . 'reply', $replyKey);
$repost = $model->createRepost(5002, $topic, $marker . 'repost', $repostKey);
clubIntegrationCheck($model->createReply(5002, $topic, $marker . 'new_reply', $replyKey) === $reply
    && $model->createRepost(5002, $topic, $marker . 'new_repost', $repostKey) === $repost, 'App replay changed a content ID.');

$model->setAuditObserver(sh_club_audit_observer('legacy_member_web'));
$repostReplyKey = $key();
$repostReply = $model->createRepostReply(5001, $repost, $marker . 'repost_reply', $repostReplyKey);
clubIntegrationCheck($model->createRepostReply(5001, $repost, $marker . 'replayed_reply', $repostReplyKey) === $repostReply,
    'Repost reply replay changed the existing return value.');
$model->editReply(5002, $reply, 1, $marker . 'edit_reply');
$model->editRepost(5002, $repost, 1, $marker . 'edit_repost');
$model->editRepostReply(5001, $repostReply, 1, $marker . 'edit_repost_reply');

$readCount=$model->markNotificationsRead(5001);
clubIntegrationCheck($readCount>0 && $model->markNotificationsRead(5001)===0,'Mark read must be idempotent.');
$receipts=$events();
$last=end($receipts);
clubIntegrationCheck($last['action']==='club.content.notifications_read' && $last['actor_id']===(string)$codes[0]
    && $last['object_type']==='club_inbox' && $last['object_id']==='5001'
    && json_decode($last['detail_json'],true)===['changed'=>$readCount], 'One inbox receipt only, never message identifiers.');

$model->setLike(5002, 'topic', $topic, false, $key());
$likeKey = $key();
clubIntegrationCheck($model->setLike(5002, 'topic', $topic, true, $likeKey)['liked'] === true, 'First like did not persist.');
$model->setLike(5002, 'topic', $topic, true, $likeKey);
$model->setLike(5002, 'topic', $topic, true, $key());
$db->exec("UPDATE ay_club_rate_limit SET next_allowed_at=CURRENT_TIMESTAMP(6) WHERE member_id=5002 AND action='like'");
$unlikeKey = $key();
clubIntegrationCheck($model->toggleLike(5002, 'topic', $topic, $unlikeKey)['liked'] === false
    && $model->toggleLike(5002, 'topic', $topic, $unlikeKey)['liked'] === false, 'Like toggle or its replay is incorrect.');

clubIntegrationCheck($model->report(5001, 'reply', $reply, 'other', $marker . 'note')
    && !$model->report(5001, 'reply', $reply, 'spam', $marker . 'duplicate'), 'Duplicate report changed the first result.');
$reportQuery = $db->prepare("SELECT id FROM ay_club_report WHERE reporter_id=5001 AND target_type='reply' AND target_id=?");
$reportQuery->execute([$reply]);
$report = (int) $reportQuery->fetchColumn();
clubIntegrationCheck($report > 0, 'The report was not persisted.');
$model->moderate($admin, 'pin', 'topic', $topic, 2, null, $marker . 'reason');
clubIntegrationReject(409, fn () => $model->moderate($admin, 'pin', 'topic', $topic, 3, null, $marker . 'stale_reason'));
$model->moderate($admin, 'hide', 'reply', $reply, 2, $report, $marker . 'reason');
$model->moderate($admin, 'restore', 'reply', $reply, 3, null, $marker . 'reason');
$model->deleteContent(5001, 'repost_reply', $repostReply, 2);
$model->deleteContent(5002, 'repost', $repost, 2);
$model->deleteContent(5002, 'reply', $reply, 4);

$db->exec("CREATE TRIGGER club_audit_fixture_fail_notification BEFORE INSERT ON ay_club_notification FOR EACH ROW
    BEGIN IF NEW.actor_id=5003 AND NEW.type='reply' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic notification rollback';
    END IF; END");
$failedReplyKey = $key();
clubIntegrationReject(503, fn () => $model->createReply(5003, $topic, $marker . 'rolled_back', $failedReplyKey));
$statement = $db->prepare('SELECT COUNT(*) FROM ay_club_reply WHERE author_id=5003 AND request_key=?');
$statement->execute([$failedReplyKey]);
clubIntegrationCheck((int) $statement->fetchColumn() === 0, 'Notification failure did not roll the reply back.');

putenv('ADMIN_V2_AUDIT_DB_PASSWORD=synthetic-incorrect-credential');
try {
    $noAuditTopic = $model->createTopic(5003, 'discussion', $marker . 'writer_down', $marker . 'body', [], $key());
    clubIntegrationCheck($model->topic($noAuditTopic) !== null, 'Audit connection failure changed the committed business result.');
} finally {
    putenv('ADMIN_V2_AUDIT_DB_PASSWORD=' . $auditPassword);
}
$model->deleteContent(5001, 'topic', $topic, 3);

$allEvents = $events();
$rows = array_values(array_filter($allEvents,static fn(array $row):bool=>$row['object_type']!=='club_inbox'));
clubIntegrationCheck(count($allEvents)===count($rows)+1,'No second receipt for a no-op.');
$expectedActions = [
    'created', 'updated', 'created', 'created', 'created', 'updated', 'updated', 'updated',
    'like_changed', 'like_changed', 'reported', 'moderated', 'moderated', 'moderated',
    'deleted', 'deleted', 'deleted', 'deleted',
];
clubIntegrationCheck(array_column($rows, 'action') === array_map(static fn (string $action): string => 'club.content.' . $action, $expectedActions),
    'A committed event was missing, or a replay, no-op, failed append, or rolled-back operation emitted a row.');
clubIntegrationCheck($rows[0]['actor_id'] === (string) $codes[0] && $rows[0]['source'] === 'legacy_member_web'
    && $rows[2]['actor_id'] === (string) $codes[1] && $rows[2]['source'] === 'legacy_member_app'
    && $rows[3]['source'] === 'legacy_member_app' && $rows[11]['actor_id'] === (string) $admin
    && $rows[11]['actor_type'] === 'legacy_admin' && $rows[11]['source'] === 'legacy_admin', 'Incorrect persisted actor or source attribution.');
foreach ([0 => ['club_topic', $topic], 2 => ['club_reply', $reply], 3 => ['club_repost', $repost], 4 => ['club_repost_reply', $repostReply]] as $index => [$type, $id]) {
    clubIntegrationCheck($rows[$index]['object_type'] === $type && $rows[$index]['object_id'] === (string) $id,
        'Wrong persisted object ID or type.');
}
$decode = static fn (array $row, string $key): array => json_decode($row[$key], true, 16, JSON_THROW_ON_ERROR);
clubIntegrationCheck($decode($rows[1], 'before_json')['version'] === 1 && $decode($rows[1], 'after_json')['version'] === 2
    && $decode($rows[8], 'before_json') === ['liked' => false] && $decode($rows[8], 'after_json') === ['liked' => true]
    && $decode($rows[9], 'after_json') === ['liked' => false]
    && $decode($rows[11], 'before_json')['is_pinned'] === 0 && $decode($rows[11], 'after_json')['is_pinned'] === 1
    && $decode($rows[12], 'before_json')['report_status'] === 'open' && $decode($rows[12], 'after_json')['report_status'] === 'resolved'
    && $decode($rows[12], 'after_json')['status'] === 'hidden' && $decode($rows[12], 'detail_json')['report_id'] === $report
    && $decode($rows[13], 'after_json')['status'] === 'visible' && $decode($rows[17], 'after_json')['status'] === 'deleted',
    'A committed state snapshot does not match the change.');

$archive = new Archive($reader);
$validate = new ReflectionMethod(Archive::class, 'validEvent');
foreach ($allEvents as $row) {
    $encoded = json_encode($row, JSON_THROW_ON_ERROR);
    clubIntegrationCheck($row['ip_address'] === '127.0.0.1' && $row['user_agent'] === '' && $row['result'] === 'success'
        && !str_contains($encoded, $marker) && !str_contains($encoded, $topicKey) && !str_contains($encoded, $replyKey)
        && !str_contains($encoded, $repostKey) && !str_contains($encoded, $repostReplyKey)
        && $validate->invoke($archive, $row), 'Raw content, credentials, or a noncanonical hash reached the audit chain.');
}
echo "PASS committed club activity, replay/no-op/rollback exclusion, writer failure, privacy, and archive-compatible hashes; fixture=$schema\n";
