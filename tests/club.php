<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../include/club.fun.php';
require_once __DIR__ . '/../core/function/handle.php';
require_once __DIR__ . '/../include/member/include/auth-dialog.fun.php';

function clubCheck(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
    echo "PASS {$case}\n";
}

function clubRejects(int $httpCode, callable $operation, string $case): void
{
    try {
        $operation();
    } catch (ClubException $error) {
        clubCheck($error->getCode() === $httpCode, $case . " ({$httpCode})");
        return;
    }
    throw new RuntimeException('Unrejected: ' . $case);
}

ob_start();
ini_set('session.use_cookies', '0');
session_start();
$_SESSION = ['pboot_uid' => 5001, 'pboot_ucode' => 99001];
$token = bin2hex(random_bytes(32));
$proof = ['id' => 5001, 'ucode' => 99001, 'csrf' => $token];
clubCheck(sh_club_principal() === null && !sh_club_csrf_valid(5001, $token), 'older session fields alone cannot authenticate');
$_SESSION['sh_club_auth'] = $proof;
clubCheck(sh_club_csrf_valid(5001, $token) && !sh_club_csrf_valid(5002, $token), 'form token is scoped to the authenticated member');
clubCheck(!sh_club_csrf_valid(5001, '') && !sh_club_csrf_valid(5001, [$token]), 'missing or non-string tokens rejected');
$_SESSION['pboot_ucode'] = 99002;
clubCheck(sh_club_principal() === null && !isset($_SESSION['sh_club_auth']), 'account mismatch revokes local proof');
$_SESSION = ['pboot_uid' => '', 'pboot_ucode' => '', 'sh_club_auth' => $proof];
clubCheck(!sh_club_csrf_valid(5001, $token) && !isset($_SESSION['sh_club_auth']), 'signed-out fields cannot authorize a stale form');

$previousId = session_id();
$_SESSION = ['pboot_uid' => '5001', 'pboot_ucode' => '99001', 'M' => 'admin', 'id' => '1',
    'sid' => encrypt_string($previousId . '1'), 'formcheck' => 'fixture-admin-form'];
sh_club_confirm_password_login('5001', '99001');
$firstCsrf = sh_club_csrf(5001);
clubCheck(session_id() !== $previousId && $firstCsrf !== '', 'verified password rotates PHP session and creates a member token');
clubCheck($_SESSION['sid'] === encrypt_string(session_id() . '1') && $_SESSION['formcheck'] === 'fixture-admin-form',
    'an independently authenticated admin remains signed in after member login');

$_SESSION['sid'] = 'incorrect-admin-binding';
sh_club_confirm_password_login(5001, 99001);
clubCheck(sh_club_csrf(5001) !== '' && !sh_club_csrf_valid(5001, $firstCsrf), 'new password login invalidates old forms for the same member');
clubCheck($_SESSION['sid'] === 'incorrect-admin-binding', 'an invalid admin session is not granted a new binding');
sh_club_confirm_password_login(5002, 99002);
clubCheck(sh_club_principal() === null && !isset($_SESSION['sh_club_auth']), 'password proof helper fails closed on an identity mismatch');
session_destroy();
ob_end_flush();

clubCheck(sh_club_positive_id('18446744073709551615') === 0 && sh_club_positive_id(['1']) === 0
    && sh_club_positive_id((string) PHP_INT_MAX) === PHP_INT_MAX, 'IDs do not coerce arrays or overflow');
clubCheck(sh_club_e('<字> & "😀"') === '&lt;字&gt; &amp; &quot;😀&quot;', 'UTF-8 text is safely escaped');
clubCheck(sh_club_is_return_path('/club/t/42/') && !sh_club_is_return_path('/club/t/42/?p=/member/login')
    && !sh_club_is_return_path('//example.test/club/') && !sh_club_is_return_path('/club/t/0/'), 'login return paths stay canonical');
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'reader.example.test:8443';
clubCheck(sh_club_is_login_return('https://reader.example.test:8443/club/t/42/')
    && !sh_club_is_login_return('https://reader.example.test/club/t/42/')
    && !sh_club_is_login_return('https://reader.example.test:8443/club/t/42/?type=x')
    && !sh_club_is_login_return('https://reader.example.test:8443/club/t/42/#reply-10')
    && !sh_club_is_login_return('https://reader.example.test:8443/?member/fav/'), 'community password prompt only accepts exact same-origin return routes');
clubCheck(sh_club_image_url('data:image/png;base64,abc') === '' && sh_club_image_url('javascript:bad') === ''
    && sh_club_image_url('/uploads/../index.php') === '', 'image helper only admits configured public path types');

if (($argv[1] ?? '') !== '--fixture') {
    exit(0);
}

// The following cases create records. Never accept a site connection or a remotely hosted database.
$port = filter_var(getenv('CLUB_TEST_MYSQL_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if ($port === false || !getenv('CLUB_TEST_MYSQL_PASSWORD')) {
    throw new RuntimeException('Set CLUB_TEST_MYSQL_PORT and CLUB_TEST_MYSQL_PASSWORD for a disposable localhost shbook_club_fixture database.');
}
$db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=shbook_club_fixture;charset=utf8mb4", 'shbook_club_test', getenv('CLUB_TEST_MYSQL_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if ((int) $db->query("SELECT COUNT(*) FROM ay_member WHERE id BETWEEN 5001 AND 5005 AND username LIKE 'lab!_%' ESCAPE '!'")->fetchColumn() !== 5) {
    throw new RuntimeException('Synthetic reader fixtures not found; refusing writes.');
}
require_once __DIR__ . '/../apps/home/model/ClubException.php';
require_once __DIR__ . '/../apps/home/model/ClubModel.php';
$model = new ClubModel($db);
$key = static fn (): string => bin2hex(random_bytes(16));

clubCheck($model->ready(), 'community migration ready');
clubCheck($model->member(5001, 99001) !== null && $model->member(5001, 99002) === null
    && $model->member(5004, 99004) === null, 'authoritative active-member ID and code checks');

clubRejects(422, fn () => $model->createTopic(5001, 'recommendation', '需要作品', '推书', [], $key()), 'recommendation requires a book');
clubRejects(422, fn () => $model->createTopic(5001, 'discussion', '重复书签', '讨论', [910001, 910001], $key()), 'duplicate linked books');
$topicKey = $key();
$topic = $model->createTopic(5001, 'recommendation', '书友圈合成验收 📖', "第一行\n第二行", [910001, 910002], $topicKey);
clubCheck($model->createTopic(5001, 'recommendation', '书友圈合成验收 📖', "第一行\n第二行", [910001, 910002], $topicKey) === $topic, 'replayed publish returns the existing ID');
$db->exec("UPDATE ay_member SET autologin='fixture-guest' WHERE id=5005");
try {
    clubCheck($model->member(5005, 99005) === null, 'legacy guest accounts are not registered community members');
    clubRejects(403, fn () => $model->createReply(5005, $topic, '临时游客不能回帖', $key()), 'writes recheck registered status inside the transaction');
} finally {
    $db->exec("UPDATE ay_member SET autologin='' WHERE id=5005");
}
$item = $model->topic($topic);
clubCheck($item['body'] === "第一行\n第二行" && array_map('intval', array_column($item['books'], 'id')) === [910001, 910002], 'UTF-8 body, newlines and ordered book links');
clubCheck($model->findBooks(5001, '星港')[0]['id'] === 910001 && $model->findBooks(5002, '%_!') === [], 'search finds public book and treats wildcards literally');
clubRejects(429, fn () => $model->findBooks(5001, '星港'), 'book lookup cooldown');
$bookBefore = $db->query('SELECT title,status FROM ay_content WHERE id=910001')->fetch();
try {
    $db->exec("UPDATE ay_content SET title='合成更新书名' WHERE id=910001");
    clubCheck($model->topic($topic)['books'][0]['title'] === '合成更新书名', 'linked book uses current catalogue data');
    $db->exec('UPDATE ay_content SET status=0 WHERE id=910001');
    $card = $model->topic($topic)['books'][0];
    clubCheck(!$card['available'] && $card['title'] === '' && $card['ico'] === '', 'unpublished book produces a non-leaking placeholder');
    clubRejects(422, fn () => $model->editTopic(5001, $topic, 1, 'recommendation', '下架作品', '关联应无效', [910001]), 'new submission cannot link a downlisted work');
} finally {
    $db->prepare('UPDATE ay_content SET title=?,status=? WHERE id=910001')->execute([$bookBefore['title'], $bookBefore['status']]);
}
clubCheck($model->topic($topic)['books'][0]['title'] === $bookBefore['title'], 'restoring visibility reuses the retained book association');
clubRejects(429, fn () => $model->createTopic(5001, 'discussion', '再发一个', '冷却中', [], $key()), 'per-member topic cooldown');
clubRejects(403, fn () => $model->editTopic(5002, $topic, 1, 'discussion', '不允许编辑', '别人的帖子', []), 'other member cannot edit');
$model->editTopic(5001, $topic, 1, 'discussion', '保留主题', '移除关联', []);
clubRejects(409, fn () => $model->editTopic(5001, $topic, 1, 'discussion', '旧标题', '旧版本', []), 'concurrent edit cannot overwrite newer version');

$replyKey = $key();
clubRejects(403, fn () => $model->createReply(5004, $topic, '停用会员不能回复', $key()), 'disabled member cannot reply');
$reply = $model->createReply(5002, $topic, '已注册会员回帖 📚', $replyKey);
clubCheck($model->createReply(5002, $topic, '已注册会员回帖 📚', $replyKey) === $reply, 'idempotent reply before rate limit');
clubRejects(429, fn () => $model->createReply(5002, $topic, '再发一条', $key()), 'member reply cooldown');
clubCheck($model->report(5001, 'reply', $reply, 'other', '记录第一条'), 'report created');
clubCheck(!$model->report(5001, 'reply', $reply, 'spam', '重复不覆盖'), 'duplicate report is idempotent');
$reports = $model->moderationList('reports', 'open', 1, 'reply', $reply)['items'];
clubCheck(count($reports) === 1 && $reports[0]['note'] === '记录第一条'
    && (int) $reports[0]['target_version'] === 1, 'report keeps first reason and target version');
$reportId = (int) $reports[0]['id'];
$model->moderate(1, 'hide', 'reply', $reply, 1, $reportId, '隔离验收隐藏');
clubCheck($model->replies($topic, null, null)['items'] === []
    && $model->reportDetails($reportId)['status'] === 'resolved', 'hide and report resolution commit together');
clubRejects(409, fn () => $model->moderate(1, 'hide', 'reply', $reply, 1, $reportId, '重复处置'), 'processed report cannot be handled twice');
clubCheck(count($model->moderationList('logs', 'all', 1, 'reply', $reply)['items']) === 1, 'one successful moderation action creates one audit');
$model->moderate(1, 'hide', 'topic', $topic, 2, null, '验证整帖隐藏');
clubCheck($model->topic($topic) === null, 'moderated topic is no longer public');
clubRejects(404, fn () => $model->createReply(5003, $topic, '隐藏时禁止回帖', $key()), 'hidden parent rejects new replies');
clubRejects(404, fn () => $model->createReply(5002, $topic, '重试不能定位已隐藏的回复', $replyKey), 'hidden parent also rejects idempotent replay');
clubRejects(409, fn () => $model->moderate(1, 'restore', 'reply', $reply, 2, null, '父主题仍隐藏'), 'hidden parent prevents reply restore');
$model->moderate(1, 'restore', 'topic', $topic, 3, null, '恢复主题');
clubCheck($model->topic($topic) !== null && $model->replies($topic, null, null)['items'] === [], 'restoring parent keeps separately hidden replies hidden');
clubRejects(404, fn () => $model->createReply(5002, $topic, '回复仍由运营隐藏', $replyKey), 'hidden reply rejects idempotent replay under a visible parent');
$model->moderate(1, 'restore', 'reply', $reply, 2, null, '恢复回复');
clubCheck((int) $model->replies($topic, null, $reply)['items'][0]['id'] === $reply
    && $model->reportDetails($reportId)['status'] === 'resolved', 'restore exposes reply without reopening report');
clubCheck($model->createReply(5002, $topic, '恢复后重试仍是原回复', $replyKey) === $reply, 'restored reply replays the original result');
$model->deleteContent(5002, 'reply', $reply, 3);
clubRejects(404, fn () => $model->replies($topic, null, $reply), 'removed reply cannot be located publicly');
clubRejects(404, fn () => $model->createReply(5002, $topic, '重试不能复活软删回复', $replyKey), 'deleted reply cannot be revived by a replay');
clubRejects(409, fn () => $model->moderate(1, 'restore', 'reply', $reply, 4, null, '不能还原软删'), 'moderation cannot restore author-deleted content');

// Identical timestamps must not break tie-based cursor paging. Roll back the bulk fixtures.
$db->beginTransaction();
try {
    $addTopic = $db->prepare("INSERT INTO ay_club_topic (author_id,type,title,body,request_key,created_at,updated_at)"
        . " VALUES (5001,'discussion','同时间测试主题','合成正文',?,'2090-01-01 00:00:00.000000','2090-01-01 00:00:00.000000')");
    $topicIds = [];
    for ($i = 0; $i < 21; ++$i) {
        $addTopic->execute([$key()]);
        $topicIds[] = (int) $db->lastInsertId();
    }
    $firstPage = $model->topics('discussion', null);
    $secondPage = $model->topics('discussion', $firstPage['next']);
    clubCheck(array_column($firstPage['items'], 'id') === array_slice(array_reverse($topicIds), 0, 20)
        && $secondPage['items'][0]['id'] === $topicIds[0], 'twenty-item cursor retains the ID tiebreaker');
    $addReply = $db->prepare("INSERT INTO ay_club_reply (topic_id,author_id,body,request_key,created_at,updated_at)"
        . " VALUES (?,5002,'翻页测试回复',?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))");
    $replyIds = [];
    for ($i = 0; $i < 31; ++$i) {
        $addReply->execute([$topic, $key()]);
        $replyIds[] = (int) $db->lastInsertId();
    }
    $firstPage = $model->replies($topic, null, null);
    $secondPage = $model->replies($topic, $firstPage['next'], null);
    clubCheck(array_column($firstPage['items'], 'id') === array_slice($replyIds, 0, 30)
        && array_column($secondPage['items'], 'id') === [$replyIds[30]] && $secondPage['next'] === null, 'thirty-item reply cursor does not skip or repeat');
    clubCheck($model->replies($topic, null, $replyIds[30])['items'][0]['id'] === $replyIds[30], 'last reply can be focused directly');
    clubRejects(404, fn () => $model->replies($topicIds[0], null, $replyIds[30]), 'reply focus stays within its parent');
} finally {
    $db->rollBack();
}
