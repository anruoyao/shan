<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Use the same disposable loopback database and dispatcher helpers as the existing
// interaction suite. This script never chooses a host or database outside that fixture.
require_once __DIR__ . '/club-interactions.php';

function checkLikeNotice(bool $condition, string $case): void
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
    echo "PASS {$case}\n";
}

function rejectLikeNotice(int $status, callable $operation, string $case): void
{
    try {
        $operation();
    } catch (ClubException $error) {
        checkLikeNotice($error->getCode() === $status, "{$case} (expected {$status}, got {$error->getCode()})");
        return;
    }
    throw new RuntimeException("Not rejected: {$case}");
}

function likeNoticeKey(): string
{
    return bin2hex(random_bytes(16));
}

function likeNoticeCount(PDO $db, int $recipient, ?string $type = null): int
{
    $sql = 'SELECT COUNT(*) FROM ay_club_notification WHERE recipient_id=?';
    $params = [$recipient];
    if ($type !== null) {
        $sql .= ' AND type=?';
        $params[] = $type;
    }
    $query = $db->prepare($sql);
    $query->execute($params);
    return (int) $query->fetchColumn();
}

function testLikeModel(PDO $db, ClubModel $model, int $topic): void
{
    checkLikeNotice($model->schemaReady() && $model->ready(), 'like and notification migration tables are ready');
    $tables = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('ay_club_topic','ay_club_reply','ay_club_topic_book','ay_club_report',
        'ay_club_moderation_log','ay_club_rate_limit','ay_club_repost','ay_club_repost_reply',
        'ay_club_like','ay_club_like_request','ay_club_notification')")->fetchColumn();
    checkLikeNotice((int) $tables === 11, 'all eleven community migration tables exist');
    $initial = $model->likeSummary('topic', $topic, 5012);
    checkLikeNotice(($initial['liked'] ?? true) === false && (int) ($initial['count'] ?? -1) === 0,
        'new public topic starts with an unliked zero count');

    $key = likeNoticeKey();
    $liked = $model->setLike(5012, 'topic', $topic, true, $key);
    $same = $model->setLike(5012, 'topic', $topic, true, $key);
    $sameWithNewKey = $model->setLike(5012, 'topic', $topic, true, likeNoticeKey());
    checkLikeNotice(($liked['liked'] ?? false) && (int) ($liked['count'] ?? -1) === 1
        && $same === $liked && ($sameWithNewKey['liked'] ?? false) && (int) ($sameWithNewKey['count'] ?? -1) === 1,
        'like is idempotent for replayed and repeated set-liked requests');
    checkLikeNotice(likeNoticeCount($db, 5011, 'like') === 1 && likeNoticeCount($db, 5012) === 0,
        'liking notifies the topic author once and never notifies the liker');
    $likeNotificationId = (int) $db->query("SELECT id FROM ay_club_notification WHERE recipient_id=5011 AND type='like'")->fetchColumn();
    checkLikeNotice($model->createNotification(5012, 5011, 'like', 'topic', $topic) === $likeNotificationId
        && likeNoticeCount($db, 5011, 'like') === 1, 'repeated notification event returns the existing event ID');

    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5012]);
    $unliked = $model->setLike(5012, 'topic', $topic, false, likeNoticeKey());
    $unlikedAgain = $model->setLike(5012, 'topic', $topic, false, likeNoticeKey());
    checkLikeNotice(!($unliked['liked'] ?? true) && (int) ($unliked['count'] ?? -1) === 0
        && $unlikedAgain === $unliked, 'unlike is idempotent and decrements the public count once');
    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5012]);
    $relike = $model->setLike(5012, 'topic', $topic, true, likeNoticeKey());
    checkLikeNotice(($relike['liked'] ?? false) && (int) ($relike['count'] ?? -1) === 1
        && likeNoticeCount($db, 5011, 'like') === 1, 'a later relike does not duplicate the same actor-target notification');

    $reply = $model->createReply(5012, $topic, '通知测试主题回复', likeNoticeKey());
    checkLikeNotice(likeNoticeCount($db, 5011, 'reply') === 1, 'topic reply creates one notification for the topic author');
    $repost = $model->createRepost(5012, $topic, '通知测试转发', likeNoticeKey());
    checkLikeNotice(likeNoticeCount($db, 5011, 'repost') === 1, 'repost creates one notification for its source author');
    $repostReply = $model->createRepostReply(5013, $repost, '通知测试转发评论', likeNoticeKey());
    checkLikeNotice(likeNoticeCount($db, 5012, 'repost_reply') === 1, 'repost comment creates one notification for the repost author');

    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5011]);
    $model->setLike(5011, 'reply', $reply, true, likeNoticeKey());
    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5011]);
    $model->setLike(5011, 'repost', $repost, true, likeNoticeKey());
    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5011]);
    $model->setLike(5011, 'repost_reply', $repostReply, true, likeNoticeKey());
    checkLikeNotice(likeNoticeCount($db, 5012, 'like') === 2 && likeNoticeCount($db, 5013, 'like') === 1,
        'likes on each supported content type notify that content author');
    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5012]);
    $model->setLike(5012, 'reply', $reply, true, likeNoticeKey());
    checkLikeNotice(likeNoticeCount($db, 5012, 'like') === 2,
        'liking one’s own reply does not create a self-notification');

    foreach ([0 => 'missing account', 5014 => 'legacy auto-login guest', 5015 => 'disabled account'] as $member => $label) {
        rejectLikeNotice(403, fn () => $model->setLike($member, 'topic', $topic, true, likeNoticeKey()), "{$label} cannot like");
    }
    rejectLikeNotice(404, fn () => $model->setLike(5012, 'topic', PHP_INT_MAX, true, likeNoticeKey()), 'unknown like target is hidden');
    rejectLikeNotice(422, fn () => $model->setLike(5012, 'unsupported', $topic, true, likeNoticeKey()), 'unsupported like target type is rejected');

    foreach ([['topic', $topic, 'ay_club_topic'], ['reply', $reply, 'ay_club_reply'],
        ['repost', $repost, 'ay_club_repost'], ['repost_reply', $repostReply, 'ay_club_repost_reply']] as [$type, $id, $table]) {
        $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id=? AND action='like'")->execute([5012]);
        $db->prepare("UPDATE {$table} SET status='hidden' WHERE id=?")->execute([$id]);
        try {
            rejectLikeNotice(404, fn () => $model->likeSummary($type, $id, 5012), "hidden {$type} summary is invisible");
            rejectLikeNotice(404, fn () => $model->setLike(5012, $type, $id, true, likeNoticeKey()), "hidden {$type} cannot be liked");
            if ($type === 'topic') {
                checkLikeNotice($model->notifications(5011)['items'] === [] && $model->unreadNotificationCount(5011) === 0,
                    'notifications for a hidden topic and its replies are not visible');
            }
        } finally {
            $db->prepare("UPDATE {$table} SET status='visible' WHERE id=?")->execute([$id]);
        }
        $db->prepare("UPDATE {$table} SET status='deleted' WHERE id=?")->execute([$id]);
        try {
            rejectLikeNotice(404, fn () => $model->likeSummary($type, $id, 5012), "deleted {$type} summary is invisible");
            rejectLikeNotice(404, fn () => $model->setLike(5012, $type, $id, true, likeNoticeKey()), "deleted {$type} cannot be liked");
        } finally {
            $db->prepare("UPDATE {$table} SET status='visible' WHERE id=?")->execute([$id]);
        }
    }
}

function responseJson(array $response): array
{
    [$status, $body] = $response;
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Expected JSON response, got: ' . $body);
    }
    return [$status, $decoded];
}

function testLikeController(PDO $db, ClubModel $model, int $topic): void
{
    $db->prepare("DELETE FROM ay_club_rate_limit WHERE member_id IN (5012,5016) AND action='like'")->execute();
    $csrf = bin2hex(random_bytes(32));
    $owner = interactionSession(5016, $csrf);
    $actor = interactionSession(5012, bin2hex(random_bytes(32)));
    $path = '/club/likes/';
    $form = ['csrf' => $csrf, 'target_type' => 'topic', 'target_id' => (string) $topic,
        'liked' => '1', 'request_key' => likeNoticeKey()];

    foreach (['anonymous guest' => [], 'legacy session fields' => interactionSession(5011, null),
        'disabled member' => interactionSession(5015, $csrf), 'auto-login guest' => interactionSession(5014, $csrf)] as $label => $session) {
        checkInteractionStatus(401, interactionRequest('POST', $path, $session, $form), "{$label} cannot like");
    }
    checkInteractionStatus(403, interactionRequest('POST', $path, $actor, $form), 'valid CSRF for another account cannot like');
    [$status, $first] = responseJson(interactionRequest('POST', $path, $owner, $form));
    checkLikeNotice($status === 200 && ($first['target_type'] ?? null) === 'topic'
        && (int) ($first['target_id'] ?? 0) === $topic && ($first['liked'] ?? null) === true,
        'authenticated like returns the public state and count');
    [$status, $retry] = responseJson(interactionRequest('POST', $path, $owner, $form));
    checkLikeNotice($status === 200 && $retry === $first, 'replayed like request returns the same result');
    checkInteractionStatus(405, interactionRequest('GET', $path, $owner), 'like route rejects GET');
    checkInteractionStatus(404, interactionRequest('POST', '/club/likes/not-a-route/', $owner, $form), 'unknown like path is not routed');
    checkInteractionStatus(422, interactionRequest('POST', $path, $owner, array_replace($form, ['target_type' => 'other'])),
        'like route rejects unsupported target types');

    foreach (['hidden', 'deleted'] as $state) {
        $db->prepare('UPDATE ay_club_topic SET status=? WHERE id=?')->execute([$state, $topic]);
        try {
            checkInteractionStatus(404, interactionRequest('POST', $path, $owner, [
                'csrf' => $owner['sh_club_auth']['csrf'], 'target_type' => 'topic', 'target_id' => (string) $topic,
                'liked' => '1', 'request_key' => likeNoticeKey(),
            ]), "{$state} target cannot be liked by HTTP");
        } finally {
            $db->prepare("UPDATE ay_club_topic SET status='visible' WHERE id=?")->execute([$topic]);
        }
    }

    $freshForm = $form;
    $freshForm['request_key'] = likeNoticeKey();
    $freshForm['csrf'] = $actor['sh_club_auth']['csrf'];
    $freshForm['liked'] = '1';
    [$status, $cross] = responseJson(interactionRequest('POST', $path, $actor, $freshForm));
    checkLikeNotice($status === 200 && ($cross['liked'] ?? null) === true
        && likeNoticeCount($db, 5016, 'like') === 1, 'a second account likes and notifies the target author');

    checkInteractionStatus(401, interactionRequest('GET', '/club/notifications/', interactionSession(5016, null)),
        'message center requires a signed-in member');
    checkInteractionStatus(405, interactionRequest('POST', '/club/notifications/', $owner), 'message center rejects POST');
    checkInteractionStatus(403, interactionRequest('POST', '/club/notifications/read/', $actor, [
        'csrf' => $owner['sh_club_auth']['csrf'], 'id' => '1',
    ]), 'message read state rejects cross-account CSRF');
}

function htmlNotificationIds(string $html): array
{
    preg_match_all('/data-club-notification-item[^>]*data-notification-id="([1-9][0-9]*)"/i', $html, $matches);
    return array_map('intval', $matches[1] ?? []);
}

function testNotificationCenter(PDO $db, ClubModel $model, int $topic): void
{
    $owner = interactionSession(5011, bin2hex(random_bytes(32)));
    $actor = interactionSession(5012, bin2hex(random_bytes(32)));
    $ownRows = $db->prepare('SELECT id FROM ay_club_notification WHERE recipient_id=? ORDER BY id');
    $ownRows->execute([5011]);
    $ids = array_map('intval', $ownRows->fetchAll(PDO::FETCH_COLUMN));
    checkLikeNotice(count($ids) >= 3 && $model->unreadNotificationCount(5011) >= 3
        && $model->unreadNotificationCount(5012) >= 1, 'notifications are scoped to each recipient and unread count');

    foreach (['likes', 'comments', 'follows', 'all'] as $tab) {
        [$status, $html] = interactionRequest('GET', '/club/notifications/?tab=' . $tab, $owner);
        checkLikeNotice($status === 200 && str_contains($html, 'data-club-notification-center')
            && str_contains($html, 'data-club-notification-tab="' . $tab . '"'), "message center renders the {$tab} category");
    }
    $typesByTab = ['likes' => ['like'], 'comments' => ['reply', 'repost', 'repost_reply']];
    foreach ($typesByTab as $tab => $types) {
        $placeholders = implode(',', array_fill(0, count($types), '?'));
        $query = $db->prepare("SELECT id FROM ay_club_notification WHERE recipient_id=? AND type IN ({$placeholders})");
        $query->execute([5011, ...$types]);
        $expectedIds = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        [, $html] = interactionRequest('GET', '/club/notifications/?tab=' . $tab, $owner);
        checkLikeNotice($expectedIds !== [] && count(array_diff($expectedIds, htmlNotificationIds($html))) === 0,
            "{$tab} category contains its matching notification events");
    }
    [$status, $html] = interactionRequest('GET', '/club/notifications/?tab=likes', $owner);
    checkLikeNotice($status === 200 && !str_contains($html, 'data-fixture="inbox-actor"')
        && str_contains($html, '消息作者 &amp; 📚'), 'message center displays the public actor nickname as escaped text');
    $actorNickname = $db->query('SELECT nickname FROM ay_member WHERE id=5012')->fetchColumn();
    $db->exec('UPDATE ay_member SET nickname=username WHERE id=5012');
    try {
        [$status, $html] = interactionRequest('GET', '/club/notifications/?tab=likes', $owner);
        checkLikeNotice($status === 200 && str_contains($html, 'class="club-notification-name">书友</a>')
            && !str_contains($html, 'lab_inbox_'), 'web message center does not render actor or viewer login names');
    } finally {
        $db->prepare('UPDATE ay_member SET nickname=? WHERE id=5012')->execute([$actorNickname]);
    }
    [$foreignStatus, $foreignHtml] = interactionRequest('GET', '/club/notifications/', $actor);
    checkLikeNotice($foreignStatus === 200 && array_intersect($ids, htmlNotificationIds($foreignHtml)) === [],
        'another account cannot list the recipient’s private notification IDs');

    $readId = $ids[0];
    $readForm = ['csrf' => $owner['sh_club_auth']['csrf'], 'id' => (string) $readId, 'tab' => 'all'];
    [$status] = interactionRequest('POST', '/club/notifications/read/', $owner, $readForm);
    $read = $db->prepare('SELECT read_at FROM ay_club_notification WHERE id=? AND recipient_id=5011');
    $read->execute([$readId]);
    $readAt = $read->fetchColumn();
    checkLikeNotice($status === 303 && $readAt !== false && $readAt !== null, 'member can mark one owned notification read');
    [, $readHtml] = interactionRequest('GET', '/club/notifications/?tab=all', $owner);
    checkLikeNotice(str_contains($readHtml, 'data-notification-id="' . $readId . '" data-notification-read="true"'),
        'message center marks a read notification in its row state');
    [$foreignReadStatus] = interactionRequest('POST', '/club/notifications/read/', $actor, [
        'csrf' => $actor['sh_club_auth']['csrf'], 'id' => (string) $ids[1], 'tab' => 'all',
    ]);
    $read->execute([$ids[1]]);
    $foreignReadAt = $read->fetchColumn();
    checkLikeNotice($foreignReadStatus === 303 && ($foreignReadAt === false || $foreignReadAt === null),
        'mark-read request cannot change another recipient’s notification');
    [$allReadStatus] = interactionRequest('POST', '/club/notifications/read/', $owner, [
        'csrf' => $owner['sh_club_auth']['csrf'], 'tab' => 'all',
    ]);
    checkLikeNotice($allReadStatus === 303 && $model->unreadNotificationCount(5011) === 0,
        'empty notification ID list marks all owned notifications read');

    // Seed 21 same-timestamp public like events to exercise the controller's filtered cursor walk.
    $insertTopic = $db->prepare("INSERT INTO ay_club_topic (author_id,type,title,body,request_key,created_at,updated_at)
        VALUES (5011,'discussion',?,'分页目标',?,'2090-01-01 00:00:00.000000','2090-01-01 00:00:00.000000')");
    $insertNotification = $db->prepare("INSERT INTO ay_club_notification
        (actor_id,recipient_id,type,target_type,target_id,reference_type,reference_id,read_at,created_at)
        VALUES (5012,5011,'like','topic',?,'',0,NULL,'2090-01-01 00:00:00.000000')");
    $seededIds = [];
    for ($index = 0; $index < 21; ++$index) {
        $insertTopic->execute(['消息分页目标 ' . $index, likeNoticeKey()]);
        $target = (int) $db->lastInsertId();
        $insertNotification->execute([$target]);
        $seededIds[] = (int) $db->lastInsertId();
    }
    $seededPlaceholders = implode(',', array_fill(0, count($seededIds), '?'));
    $seededQuery = $db->prepare("SELECT COUNT(*) FROM ay_club_notification WHERE id IN ({$seededPlaceholders})");
    $seededQuery->execute($seededIds);
    $seededCount = (int) $seededQuery->fetchColumn();
    checkLikeNotice($seededCount === 21, 'all same-timestamp like pagination rows were inserted (' . $seededCount . ')');
    $directLikePage = $model->notifications(5011, null, 'likes');
    checkLikeNotice(count($directLikePage['items']) === 20 && $directLikePage['next'] !== null,
        'model returns the next cursor after the first like page');
    [$status, $html] = interactionRequest('GET', '/club/notifications/?tab=likes', $owner);
    $firstPageIds = htmlNotificationIds($html);
    preg_match('/href="([^"]*cursor=[^"]*)"/i', $html, $nextLink);
    if ($status !== 200 || count($firstPageIds) !== 20 || count(array_unique($firstPageIds)) !== 20 || !isset($nextLink[1])) {
        throw new RuntimeException('like notification pagination failed: status=' . $status
            . ', rows=' . count($firstPageIds) . ', cursor=' . (isset($nextLink[1]) ? 'yes' : 'no'));
    }
    checkLikeNotice(true, 'like notifications paginate 20 items without duplicates and expose a cursor');
    if (isset($nextLink[1])) {
        $nextUrl = html_entity_decode($nextLink[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        [$nextStatus, $nextHtml] = interactionRequest('GET', $nextUrl, $owner);
        $nextIds = htmlNotificationIds($nextHtml);
        checkLikeNotice($nextStatus === 200 && count($nextIds) > 0 && count(array_intersect($firstPageIds, $nextIds)) === 0
            && count(array_unique([...$firstPageIds, ...$nextIds])) === count($firstPageIds) + count($nextIds),
            'filtered cursor pagination advances without repeating notification rows');
    }
    checkLikeNotice(count($seededIds) === 21 && in_array($seededIds[0], [...$firstPageIds, ...htmlNotificationIds($nextHtml ?? '')], true),
        'same-timestamp notification pagination retains its ID tiebreaker');

    // Seed a separate comment stream so category filtering must paginate before returning its second page.
    $insertReply = $db->prepare("INSERT INTO ay_club_reply (topic_id,author_id,body,request_key,status,created_at,updated_at)
        VALUES (?,5012,'分页回复',?,'visible','2090-01-01 00:00:00.000000','2090-01-01 00:00:00.000000')");
    $insertReplyNotification = $db->prepare("INSERT INTO ay_club_notification
        (actor_id,recipient_id,type,target_type,target_id,reference_type,reference_id,read_at,created_at)
        VALUES (5012,5011,'reply','reply',?,'topic',?,NULL,'2090-01-01 00:00:00.000000')");
    for ($index = 0; $index < 21; ++$index) {
        $insertReply->execute([$topic, likeNoticeKey()]);
        $replyId = (int) $db->lastInsertId();
        $insertReplyNotification->execute([$replyId, $topic]);
    }
    [$commentStatus, $commentHtml] = interactionRequest('GET', '/club/notifications/?tab=comments', $owner);
    $commentFirstIds = htmlNotificationIds($commentHtml);
    preg_match('/href="([^"]*cursor=[^"]*)"/i', $commentHtml, $commentNextLink);
    checkLikeNotice($commentStatus === 200 && count($commentFirstIds) === 20 && isset($commentNextLink[1]),
        'comment notifications paginate independently');
    if (isset($commentNextLink[1])) {
        $commentNextUrl = html_entity_decode($commentNextLink[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        [$commentNextStatus, $commentNextHtml] = interactionRequest('GET', $commentNextUrl, $owner);
        $commentNextIds = htmlNotificationIds($commentNextHtml);
        checkLikeNotice($commentNextStatus === 200 && $commentNextIds !== []
            && count(array_intersect($commentFirstIds, $commentNextIds)) === 0,
            'comment notification cursor does not repeat rows');
    }
    [$followStatus, $followHtml] = interactionRequest('GET', '/club/notifications/?tab=follows', $owner);
    checkLikeNotice($followStatus === 200 && str_contains($followHtml, 'data-club-notification-empty')
        && htmlNotificationIds($followHtml) === [], 'follows category is empty until the contract adds follow events');
    checkLikeNotice(interactionRequest('GET', '/club/notifications/?tab=unknown', $owner)[0] === 422,
        'unknown message category is rejected');
    checkLikeNotice(interactionRequest('GET', '/club/notifications/?tab=likes&cursor=invalid', $owner)[0] === 422,
        'malformed notification cursor is rejected');
}

function testMissingNotificationTable(PDO $db, ClubModel $model): void
{
    $db->exec('RENAME TABLE ay_club_notification TO ay_club_notification_fixture_backup');
    try {
        checkLikeNotice(!$model->schemaReady() && !$model->ready(), 'missing notification table marks the module unavailable');
        checkInteractionStatus(503, interactionRequest('GET', '/club/notifications/', interactionSession(5011, bin2hex(random_bytes(32)))),
            'message center returns 503 when its migration table is missing');
        $session = interactionSession(5016, bin2hex(random_bytes(32)));
        checkInteractionStatus(503, interactionRequest('POST', '/club/likes/', $session, [
            'csrf' => $session['sh_club_auth']['csrf'], 'target_type' => 'topic',
            'target_id' => '1', 'liked' => '1', 'request_key' => likeNoticeKey(),
        ]), 'like endpoint returns 503 when a migration table is missing');
    } finally {
        $db->exec('RENAME TABLE ay_club_notification_fixture_backup TO ay_club_notification');
    }
    $db->exec('RENAME TABLE ay_club_like_request TO ay_club_like_request_fixture_backup');
    try {
        checkLikeNotice(!$model->schemaReady() && !$model->ready(), 'missing like idempotency table marks the module unavailable');
    } finally {
        $db->exec('RENAME TABLE ay_club_like_request_fixture_backup TO ay_club_like_request');
    }
}

function testMissingAuthorPrivacyColumn(PDO $db, ClubModel $model): void
{
    $db->exec('ALTER TABLE ay_member RENAME COLUMN useremail TO useremail_fixture_backup');
    try {
        checkLikeNotice(!$model->schemaReady(), 'missing member privacy column marks the module unavailable');
        checkInteractionStatus(503, interactionRequest('GET', '/club/notifications/', interactionSession(5011, bin2hex(random_bytes(32)))),
            'message center does not fall back to unfiltered names if a privacy column is missing');
    } finally {
        $db->exec('ALTER TABLE ay_member RENAME COLUMN useremail_fixture_backup TO useremail');
    }
}

function testWriteDisabledChild(PDO $db): void
{
    $topic = (int) $db->query("SELECT id FROM ay_club_topic WHERE status='visible' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($topic < 1) {
        throw new RuntimeException('Visible synthetic topic fixture missing for disabled-write test.');
    }
    withInteractionSite(dirname(__DIR__), function () use ($topic): void {
        $session = interactionSession(5016, bin2hex(random_bytes(32)));
        checkInteractionStatus(503, interactionRequest('POST', '/club/likes/', $session, [
            'csrf' => $session['sh_club_auth']['csrf'], 'target_type' => 'topic', 'target_id' => (string) $topic,
            'liked' => '1', 'request_key' => likeNoticeKey(),
        ]), 'disabled write switch rejects likes');
        checkInteractionStatus(503, interactionRequest('POST', '/club/notifications/read/', $session, [
            'csrf' => $session['sh_club_auth']['csrf'],
        ]), 'disabled write switch rejects notification updates');
    }, false);
}

function runWriteDisabledChild(): never
{
    $db = interactionFixtureDb();
    testWriteDisabledChild($db);
    exit(0);
}

function testWriteDisabledProcess(): void
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, __FILE__, '--write-disabled'], $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch isolated disabled-write assertion.');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException("Disabled-write child failed ({$status}): {$output}{$errors}");
    }
    checkLikeNotice(str_contains($output, 'PASS disabled write switch rejects likes')
        && str_contains($output, 'PASS disabled write switch rejects notification updates'),
        'disabled-write subprocess rejects both like and read mutations');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && ($argv[1] ?? '') === '--write-disabled') {
    loadInteractionClasses(dirname(__DIR__));
    runWriteDisabledChild();
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $repo = dirname(__DIR__);
    loadInteractionClasses($repo);
    $db = interactionFixtureDb();
    $model = new ClubModel($db);
    ob_start();
    try {
        checkLikeNotice($model->ready(), 'club migration is available');
        $topic = $model->createTopic(5011, 'discussion', '点赞和消息中心验收', '收件箱目标主题', [], likeNoticeKey());
        testLikeModel($db, $model, $topic);
        $httpTopic = $model->createTopic(5016, 'discussion', 'HTTP 点赞验收', '不同作者目标主题', [], likeNoticeKey());
        withInteractionSite($repo, function () use ($db, $model, $httpTopic): void {
            testLikeController($db, $model, $httpTopic);
            testNotificationCenter($db, $model, $httpTopic);
            testMissingNotificationTable($db, $model);
            testMissingAuthorPrivacyColumn($db, $model);
        });
        testWriteDisabledProcess();
    } finally {
        ob_end_flush();
    }
}
