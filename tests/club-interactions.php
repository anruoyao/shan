<?php
declare(strict_types=1);

use app\home\controller\ClubController;
use app\home\model\ClubException;
use app\home\model\ClubModel;
use core\basic\Config;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run against a fresh loopback MySQL 8.4 server only: load tests/fixtures/club.sql,
// then the club and interaction migrations. The fixture user also needs TRIGGER
// for one temporary fault-injection hook (start the disposable server without binlog).
// CLUB_TEST_MYSQL_PORT=… CLUB_TEST_MYSQL_PASSWORD=… php tests/club-interactions.php

function checkInteraction(bool $condition, string $case): void
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
    echo "PASS {$case}\n";
}

function rejectInteraction(int $status, callable $operation, string $case): void
{
    try {
        $operation();
    } catch (ClubException $error) {
        checkInteraction($error->getCode() === $status, "{$case} (expected {$status}, got {$error->getCode()})");
        return;
    }
    throw new RuntimeException("Not rejected: {$case}");
}

function interactionKey(): string
{
    return bin2hex(random_bytes(16));
}

function seedInteractionTopic(ClubModel $model, int $author, string $title): int
{
    return $model->createTopic($author, 'discussion', $title, '原帖合成正文', [], interactionKey());
}

function testInteractionModel(PDO $db, ClubModel $model, int $topic, int $otherTopic): void
{
    $repostKey = interactionKey();
    $replyKey = interactionKey();
    $repost = $model->createRepost(5001, $topic, '合成转发 📚', $repostKey);
    $reply = $model->createRepostReply(5002, $repost, '合成转发评论 📖', $replyKey);
    checkInteraction($model->publicRepost($repost)['body'] === '合成转发 📚'
        && $model->publicRepostReply($reply)['body'] === '合成转发评论 📖', 'active members can create a repost and a comment');
    checkInteraction($model->publicRepost($repost)['nickname'] === '试读书友'
        && $model->publicRepostReply($reply)['nickname'] === '书友'
        && array_column($model->repostReplies($repost, null, null)['items'], 'nickname') === ['书友'],
        'repost comments hide legacy contact names but keep ordinary nicknames');
    checkInteraction($model->createRepost(5001, $topic, '重试不覆盖转发', $repostKey) === $repost
        && $model->createRepostReply(5002, $repost, '重试不覆盖评论', $replyKey) === $reply
        && array_column($model->reposts($topic, null, null)['items'], 'id') === [$repost]
        && array_column($model->repostReplies($repost, null, null)['items'], 'id') === [$reply]
        && $model->publicRepost($repost)['body'] === '合成转发 📚'
        && $model->publicRepostReply($reply)['body'] === '合成转发评论 📖', 'replay returns the original row without overwriting it or consuming another slot');

    rejectInteraction(429, fn () => $model->createRepost(5001, $otherTopic, '新发布在冷却中', interactionKey()), 'repost cooldown applies across source topics');
    rejectInteraction(429, fn () => $model->createRepostReply(5002, $repost, '新评论在冷却中', interactionKey()), 'repost comment cooldown');
    rejectInteraction(409, fn () => $model->createRepost(5001, $otherTopic, '跨来源重放', $repostKey), 'same-account key cannot replay into another source');
    $otherRepost = $model->createRepost(5002, $otherTopic, '另一个来源的转发', $repostKey);
    rejectInteraction(409, fn () => $model->createRepostReply(5002, $otherRepost, '跨转发重放', $replyKey), 'same-account key cannot replay into another repost');
    $otherReply = $model->createRepostReply(5001, $repost, '另一用户共享合成请求键', $replyKey);
    checkInteraction($otherRepost !== $repost && $otherReply !== $reply, 'keys are isolated by account; repost and comment cooldowns are independent');

    $db->exec("UPDATE ay_member SET autologin='fixture-guest' WHERE id=5005");
    try {
        foreach ([0 => 'missing member', 5004 => 'disabled member', 5005 => 'legacy auto-login guest'] as $member => $name) {
            rejectInteraction(403, fn () => $model->createRepost($member, $topic, '拒绝的转发', interactionKey()), "{$name} cannot repost");
            rejectInteraction(403, fn () => $model->createRepostReply($member, $repost, '拒绝的评论', interactionKey()), "{$name} cannot comment on a repost");
        }
    } finally {
        $db->exec("UPDATE ay_member SET autologin='' WHERE id=5005");
    }

    rejectInteraction(403, fn () => $model->editRepost(5002, $repost, 1, '非转发作者'), 'comment owner cannot edit another account’s repost');
    rejectInteraction(403, fn () => $model->deleteContent(5002, 'repost', $repost, 1), 'comment owner cannot delete another account’s repost');
    rejectInteraction(403, fn () => $model->editRepostReply(5001, $reply, 1, '非评论作者'), 'repost owner cannot edit another account’s comment');
    rejectInteraction(403, fn () => $model->deleteContent(5001, 'repost_reply', $reply, 1), 'repost owner cannot delete another account’s comment');
    checkInteraction($model->editRepost(5001, $repost, 1, '转发更新') === $topic
        && $model->editRepostReply(5002, $reply, 1, '评论更新') === $repost
        && $model->publicRepost($repost)['body'] === '转发更新'
        && $model->publicRepostReply($reply)['body'] === '评论更新', 'owners edit their own text and get the canonical parent');
    rejectInteraction(409, fn () => $model->editRepost(5001, $repost, 1, '转发已更新'), 'stale repost edit is a conflict');
    rejectInteraction(409, fn () => $model->editRepostReply(5002, $reply, 1, '评论已更新'), 'stale comment edit is a conflict');
    rejectInteraction(409, fn () => $model->deleteContent(5001, 'repost', $repost, 1), 'stale repost delete is a conflict');
    rejectInteraction(409, fn () => $model->deleteContent(5002, 'repost_reply', $reply, 1), 'stale comment delete is a conflict');

    foreach (['hidden', 'deleted'] as $status) {
        $db->prepare('UPDATE ay_club_topic SET status=? WHERE id=?')->execute([$status, $topic]);
        checkInteraction($model->publicRepost($repost) === null && $model->publicRepostReply($reply) === null, "{$status} source hides direct repost and comment lookups");
        rejectInteraction(404, fn () => $model->reposts($topic, null, null), "{$status} source hides repost listing");
        rejectInteraction(404, fn () => $model->repostReplies($repost, null, null), "{$status} source also hides comment listing");
        rejectInteraction(404, fn () => $model->createRepost(5001, $topic, '重放转发', $repostKey), "{$status} source rejects repost replay");
        rejectInteraction(404, fn () => $model->createRepost(5003, $topic, '新转发', interactionKey()), "{$status} source rejects new repost");
        rejectInteraction(404, fn () => $model->createRepostReply(5002, $repost, '重放评论', $replyKey), "{$status} source rejects comment replay");
    }
    $db->prepare("UPDATE ay_club_topic SET status='visible' WHERE id=?")->execute([$topic]);

    $db->prepare("UPDATE ay_club_repost SET status='hidden' WHERE id=?")->execute([$repost]);
    checkInteraction($model->reposts($topic, null, null)['items'] === []
        && $model->publicRepostReply($reply) === null, 'hidden repost and all its comments stay out of public views');
    rejectInteraction(404, fn () => $model->createRepost(5001, $topic, '隐藏转发不能重放', $repostKey), 'hidden repost itself cannot be replayed');
    rejectInteraction(404, fn () => $model->createRepostReply(5003, $repost, '隐藏转发不能评论', interactionKey()), 'hidden repost rejects new comments');
    rejectInteraction(404, fn () => $model->createRepostReply(5002, $repost, '隐藏转发不能重放评论', $replyKey), 'hidden repost rejects comment replay');
    rejectInteraction(404, fn () => $model->editRepostReply(5002, $reply, 2, '隐藏转发不能编辑评论'), 'hidden repost rejects comment edit');
    rejectInteraction(404, fn () => $model->deleteContent(5002, 'repost_reply', $reply, 2), 'hidden repost rejects comment deletion');
    $db->prepare("UPDATE ay_club_repost SET status='visible' WHERE id=?")->execute([$repost]);

    $db->prepare("UPDATE ay_club_repost_reply SET status='hidden' WHERE id=?")->execute([$reply]);
    rejectInteraction(404, fn () => $model->createRepostReply(5002, $repost, '隐藏评论不能重放', $replyKey), 'a hidden comment cannot be replayed under a visible repost');
    $db->prepare("UPDATE ay_club_repost_reply SET status='visible' WHERE id=?")->execute([$reply]);

    $model->deleteContent(5002, 'repost_reply', $reply, 2);
    checkInteraction($model->publicRepostReply($reply) === null
        && array_column($model->repostReplies($repost, null, null)['items'], 'id') === [$otherReply], 'a comment owner soft-deletes only their own comment');
    rejectInteraction(404, fn () => $model->repostReplies($repost, null, $reply), 'deleted comment cannot be focused');
    rejectInteraction(404, fn () => $model->createRepostReply(5002, $repost, '不能复活软删评论', $replyKey), 'deleted comment cannot be revived by replay');
    $model->deleteContent(5001, 'repost', $repost, 2);
    checkInteraction($model->publicRepost($repost) === null && $model->publicRepostReply($otherReply) === null, 'soft-deleting a repost hides even comments that were not individually deleted');
    rejectInteraction(404, fn () => $model->createRepost(5001, $topic, '不能复活软删转发', $repostKey), 'deleted repost cannot be revived by replay');
    rejectInteraction(404, fn () => $model->createRepostReply(5003, $repost, '软删转发不能评论', interactionKey()), 'deleted repost rejects new comments');
    rejectInteraction(404, fn () => $model->createRepostReply(5001, $repost, '软删转发不能重放评论', $replyKey), 'deleted repost rejects comment replay');
    rejectInteraction(404, fn () => $model->editRepostReply(5001, $otherReply, 1, '软删转发不能编辑评论'), 'deleted repost rejects comment edit');
    rejectInteraction(404, fn () => $model->deleteContent(5001, 'repost_reply', $otherReply, 1), 'deleted repost rejects comment deletion');

    testInteractionPages($db, $model, $topic, $otherTopic, $otherRepost);
    testInteractionRollback($db, $model, $otherRepost);
}

function testInteractionPages(PDO $db, ClubModel $model, int $topic, int $otherTopic, int $otherRepost): void
{
    $db->beginTransaction();
    try {
        foreach (['repost', 'repost_reply'] as $kind) {
            $foreignKey = $kind === 'repost' ? 'source_topic_id' : 'repost_id';
            $insert = $db->prepare("INSERT INTO ay_club_{$kind} ({$foreignKey},author_id,body,request_key,status,created_at,updated_at)"
                . " VALUES (?,5003,'合成翻页',?,?,'2090-01-01 00:00:00.000000','2090-01-01 00:00:00.000000')");
            $parent = $topic;
            if ($kind === 'repost_reply') {
                $insertRepost = $db->prepare("INSERT INTO ay_club_repost (source_topic_id,author_id,body,request_key,created_at,updated_at)"
                    . " VALUES (?,5003,'有评论的合成转发',?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))");
                $insertRepost->execute([$topic, interactionKey()]);
                $parent = (int) $db->lastInsertId();
            }
            $ids = [];
            for ($i = 0; $i < 31; ++$i) {
                $insert->execute([$parent, interactionKey(), 'visible']);
                $ids[] = (int) $db->lastInsertId();
                if ($i === 15) {
                    $insert->execute([$parent, interactionKey(), 'hidden']);
                    $hidden = (int) $db->lastInsertId();
                }
            }
            $list = $kind === 'repost' ? $model->reposts(...) : $model->repostReplies(...);
            $first = $list($parent, null, null);
            $second = $list($parent, $first['next'], null);
            checkInteraction(array_column($first['items'], 'id') === array_slice($ids, 0, 30)
                && $first['next'] === $ids[29] && array_column($second['items'], 'id') === [$ids[30]]
                && $second['next'] === null, "{$kind} cursor skips hidden rows and never drops or duplicates same-timestamp rows");
            checkInteraction(array_column($list($parent, null, $ids[30])['items'], 'id') === [$ids[30]], "{$kind} can focus the last visible row");
            rejectInteraction(404, fn () => $list($parent, null, $hidden), "{$kind} focus refuses hidden rows");
            rejectInteraction(404, fn () => $list($kind === 'repost' ? $otherTopic : $otherRepost, null, $ids[30]), "{$kind} focus refuses rows belonging to another parent");
            rejectInteraction(422, fn () => $list($parent, $ids[0], $ids[1]), "{$kind} rejects simultaneous cursor and focus");
        }
    } finally {
        $db->rollBack();
    }
}

function testInteractionRollback(PDO $db, ClubModel $model, int $repost): void
{
    $key = interactionKey();
    $before = $model->publicRepost($repost);
    $rate = $db->prepare("SELECT next_allowed_at FROM ay_club_rate_limit WHERE member_id=5005 AND action='repost_reply'");
    $rate->execute();
    $beforeRate = $rate->fetchColumn();
    $db->exec("CREATE TRIGGER club_fixture_repost_reply_failure BEFORE INSERT ON ay_club_repost_reply FOR EACH ROW"
        . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic child insert failure'");
    try {
        rejectInteraction(503, fn () => $model->createRepostReply(5005, $repost, '合成原子性检查', $key), 'forced child insert failure fails the whole write');
        $rate->execute();
        checkInteraction(!$db->inTransaction() && $rate->fetchColumn() === $beforeRate
            && $model->publicRepost($repost) === $before
            && $model->repostReplies($repost, null, null)['items'] === [], 'failed child insert leaves no comment, parent mutation, or cooldown');
    } finally {
        $db->exec('DROP TRIGGER club_fixture_repost_reply_failure');
    }
    $id = $model->createRepostReply(5005, $repost, '同键重试成功', $key);
    checkInteraction($model->createRepostReply(5005, $repost, '同键重试成功', $key) === $id
        && array_column($model->repostReplies($repost, null, null)['items'], 'id') === [$id], 'failed insertion never consumes the request key; one retry commits');
}

function pcbase(string $mode = ''): string
{
    return 'https://127.0.0.1:8443/';
}

function wapbase(string $mode = ''): string
{
    return pcbase();
}

function pbcode(string $route, string $mode = '', string $unused = '', string $origin = ''): string
{
    return pcbase() . '?p=/' . $route . '/' . $mode;
}

function interactionSession(int $member, ?string $proof): array
{
    $session = ['pboot_uid' => $member, 'pboot_ucode' => $member + 94000];
    if ($proof !== null) {
        $session['sh_club_auth'] = ['id' => $member, 'ucode' => $member + 94000, 'csrf' => $proof];
    }
    return $session;
}

/** Direct dispatcher test. Only the legacy navigation URLs and session fixtures are synthetic. */
function interactionRequest(string $method, string $url, array $session = [], array $post = []): array
{
    $_SERVER = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $url, 'HTTP_HOST' => '127.0.0.1:8443', 'HTTPS' => 'on'];
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $_GET);
    $_POST = $post;
    $_SESSION = $session;
    http_response_code(200);
    ob_start();
    try {
        (new ClubController())->index();
        return [http_response_code(), ob_get_contents()];
    } finally {
        ob_end_clean();
    }
}

function checkInteractionStatus(int $expected, array $response, string $case): void
{
    [$status] = $response;
    checkInteraction($status === $expected, "{$case} (expected {$expected}, got {$status})");
}

function testInteractionPageLinks(PDO $db, int $topic, int $repost): void
{
    $cases = [
        ['ay_club_repost', 'source_topic_id', $topic, "/club/t/{$topic}/", 'repost_after', 'reposts'],
        ['ay_club_repost_reply', 'repost_id', $repost, "/club/reposts/{$repost}/", 'after', 'replies'],
    ];
    foreach ($cases as [$table, $parentKey, $parent, $path, $queryKey, $anchor]) {
        // Each destination already has one visible row. Add enough for precisely two pages.
        $insert = $db->prepare("INSERT INTO {$table} ({$parentKey},author_id,body,request_key,created_at,updated_at)"
            . ' VALUES (?,5003,?,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))');
        $bodies = [$table . '_fixture_first', $table . '_fixture_last'];
        for ($i = 0; $i < 30; ++$i) {
            $insert->execute([$parent, $bodies[$i === 29 ? 1 : 0], interactionKey()]);
            if ($i === 28) {
                $cursor = (int) $db->lastInsertId();
            }
        }
        $next = "{$path}?{$queryKey}={$cursor}#{$anchor}";
        [$firstStatus, $first] = interactionRequest('GET', $path);
        checkInteraction($firstStatus === 200 && str_contains($first, $bodies[0]) && !str_contains($first, $bodies[1])
            && str_contains($first, $next), "{$table} first page links to its following page");
        [$secondStatus, $second] = interactionRequest('GET', $next);
        checkInteraction($secondStatus === 200 && !str_contains($second, $bodies[0]) && str_contains($second, $bodies[1]),
            "{$table} next link advances the page without repeating rows");
    }
}

function testInteractionController(PDO $db, ClubModel $model, int $topic): void
{
    $csrf = bin2hex(random_bytes(32));
    $act = interactionSession(5003, $csrf);
    $otherAccount = interactionSession(5002, bin2hex(random_bytes(32)));
    // Inert markup with attribute-shaped content checks text rather than executing script.
    $repostText = '<em data-fixture="repost">转发 & 📚</em>';
    $commentText = '<em data-fixture="comment">评论 & 📖</em>';
    $sourceText = '<em data-fixture="source">原帖 & 📘</em>';
    $model->editTopic(5002, $topic, 1, 'discussion', '路由和转义来源', $sourceText, []);
    checkInteraction(array_column($model->memberTopics(5002)['items'], 'nickname', 'id')[$topic] === '书友',
        'member topic listings apply the same public nickname rule');
    $repostForm = ['csrf' => $csrf, 'body' => $repostText, 'request_key' => interactionKey()];
    $commentForm = ['csrf' => $csrf, 'body' => $commentText, 'request_key' => interactionKey()];
    $repostPath = "/club/t/{$topic}/reposts/";

    $legacyReply = $model->createReply(5003, $topic, '用于验证平铺回复旧路由', interactionKey());
    $legacyEdit = [
        'csrf' => $act['sh_club_auth']['csrf'],
        'version' => '1',
        'body' => '平铺回复编辑成功',
    ];
    checkInteraction(interactionRequest('POST', "/club/replies/{$legacyReply}/edit/", $act, $legacyEdit)[0] === 303
        && $model->publicReply($legacyReply)['body'] === '平铺回复编辑成功', 'existing reply edit route remains writable');
    checkInteraction(interactionRequest('POST', "/club/replies/{$legacyReply}/delete/", $act, [
        'csrf' => $act['sh_club_auth']['csrf'],
        'version' => '2',
    ])[0] === 303 && $model->publicReply($legacyReply) === null, 'existing reply delete route remains writable');

    $db->exec("UPDATE ay_member SET autologin='fixture-guest' WHERE id=5005");
    try {
        $deniedSessions = [
            'anonymous reader' => [],
            'session with legacy fields only' => interactionSession(5003, null),
            'disabled account even with a stale proof' => interactionSession(5004, $csrf),
            'legacy guest account even with a stale proof' => interactionSession(5005, $csrf),
        ];
        foreach ($deniedSessions as $name => $session) {
            checkInteractionStatus(401, interactionRequest('POST', $repostPath, $session, $repostForm), "{$name} cannot submit a repost");
        }
        checkInteraction(interactionRequest('POST', $repostPath, $otherAccount, $repostForm)[0] === 403
            && $model->reposts($topic, null, null)['items'] === [], 'cross-account CSRF or unauthenticated requests leave no repost');
        checkInteraction(interactionRequest('POST', $repostPath, $act, $repostForm)[0] === 303, 'authorized repost POST redirects after commit');
        $repost = $model->reposts($topic, null, null)['items'][0]['id'];
        checkInteraction(interactionRequest('POST', $repostPath, $act, $repostForm)[0] === 303
            && array_column($model->reposts($topic, null, null)['items'], 'id') === [$repost], 'reposted HTTP form is idempotent');

        $detailPath = "/club/reposts/{$repost}/";
        $commentPath = $detailPath . 'replies/';
        foreach ($deniedSessions as $name => $session) {
            checkInteractionStatus(401, interactionRequest('POST', $commentPath, $session, $commentForm), "{$name} cannot submit a repost comment");
        }
        checkInteraction(interactionRequest('POST', $commentPath, $otherAccount, $commentForm)[0] === 403
            && $model->repostReplies($repost, null, null)['items'] === [], 'cross-account CSRF or unauthenticated requests leave no comment');
        checkInteraction(interactionRequest('POST', $commentPath, $act, $commentForm)[0] === 303, 'authorized comment POST redirects after commit');
        $comment = $model->repostReplies($repost, null, null)['items'][0]['id'];
        checkInteraction(interactionRequest('POST', $commentPath, $act, $commentForm)[0] === 303
            && array_column($model->repostReplies($repost, null, null)['items'], 'id') === [$comment], 'reposted HTTP comment form is idempotent');
        $otherWrite = ['csrf' => $otherAccount['sh_club_auth']['csrf'], 'version' => '1', 'body' => '另一账户不能修改'];
        foreach (["/club/reposts/{$repost}/", "/club/repost-replies/{$comment}/"] as $targetPath) {
            checkInteractionStatus(403, interactionRequest('POST', $targetPath . 'edit/', $otherAccount, $otherWrite), 'a valid session and CSRF do not authorize another account’s edit');
            checkInteractionStatus(403, interactionRequest('POST', $targetPath . 'delete/', $otherAccount, $otherWrite), 'a valid session and CSRF do not authorize another account’s deletion');
        }

        [$status, $html] = interactionRequest('GET', $detailPath . '?reply=' . $comment);
        checkInteraction($status === 200 && preg_match('/<em\s+data-fixture\s*=/i', $html) === 0
            && str_contains($html, htmlspecialchars($repostText, ENT_QUOTES, 'UTF-8'))
            && str_contains($html, htmlspecialchars($commentText, ENT_QUOTES, 'UTF-8'))
            && str_contains($html, htmlspecialchars($sourceText, ENT_QUOTES, 'UTF-8')), 'guest-facing HTML escapes repost, quoted source, and comment text');
        $draft = '<em data-fixture="draft">未发布评论 & 📕</em>';
        [$status, $html] = interactionRequest('POST', $commentPath, $act, ['body' => $draft, 'request_key' => interactionKey()] + $commentForm);
        checkInteraction($status === 429 && preg_match('/<em\s+data-fixture\s*=/i', $html) === 0
            && str_contains($html, htmlspecialchars($draft, ENT_QUOTES, 'UTF-8')), 'rate-limited comment draft is retained as escaped text');
        $db->prepare("UPDATE ay_club_topic SET status='hidden' WHERE id=?")->execute([$topic]);
        try {
            [$status, $html] = interactionRequest('GET', $detailPath . '?reply=' . $comment);
            checkInteraction($status === 404 && !str_contains($html, 'data-fixture'), 'HTTP detail reveals neither repost nor comment when the source is hidden');
        } finally {
            $db->prepare("UPDATE ay_club_topic SET status='visible' WHERE id=?")->execute([$topic]);
        }
        testInteractionPageLinks($db, $topic, $repost);
    } finally {
        $db->exec("UPDATE ay_member SET autologin='' WHERE id=5005");
    }
}

/** Copy the unmodified club helper into a private root so it can only load fixture settings. */
function withInteractionSite(string $repo, callable $run, bool $writeEnabled = true): void
{
    $root = sys_get_temp_dir() . '/shbook-club-fixture-' . interactionKey();
    if (!mkdir($root, 0700)) {
        throw new RuntimeException('Unable to create isolated test root.');
    }
    try {
        mkdir($root . '/config');
        mkdir($root . '/include');
        symlink($repo . '/include/member', $root . '/include/member');
        symlink($repo . '/template', $root . '/template');
        symlink($repo . '/wap', $root . '/wap');
        copy($repo . '/include/club.fun.php', $root . '/include/club.fun.php');
        symlink($repo . '/include/club-audit.php', $root . '/include/club-audit.php');
        $settings = <<<'PHP'
            <?php
            return [
                'club_mode' => 'public',
                'club_write_enabled' => %s,
                'database' => [
                    'prefix' => 'ay_', 'type' => 'pdo_mysql', 'host' => '127.0.0.1',
                    'port' => (int) getenv('CLUB_TEST_MYSQL_PORT'), 'dbname' => 'shbook_club_fixture',
                    'user' => 'shbook_club_test', 'passwd' => getenv('CLUB_TEST_MYSQL_PASSWORD'),
                ],
            ];
            PHP;
        $configPath = $root . '/config/club.php';
        file_put_contents($configPath, sprintf($settings, $writeEnabled ? 'true' : 'false'));
        define('ROOT_PATH', $root);
        if (!Config::assign($configPath)) {
            throw new RuntimeException('Unable to load isolated configuration.');
        }
        ini_set('session.use_cookies', '0');
        ini_set('session.save_path', $root);
        session_start();
        try {
            $run();
        } finally {
            session_destroy();
        }
    } finally {
        foreach (['include/member', 'template', 'wap', 'include/club.fun.php', 'include/club-audit.php', 'config/club.php'] as $entry) {
            $path = $root . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        foreach (['include', 'config', ''] as $entry) {
            $path = $root . '/' . $entry;
            if (is_dir($path)) {
                rmdir($path);
            }
        }
    }
}

function interactionFixtureDb(): PDO
{
    $port = filter_var(getenv('CLUB_TEST_MYSQL_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
    $password = getenv('CLUB_TEST_MYSQL_PASSWORD');
    if ($port === false || $password === false || $password === '') {
        throw new RuntimeException('Set CLUB_TEST_MYSQL_PORT and CLUB_TEST_MYSQL_PASSWORD for a disposable localhost shbook_club_fixture database.');
    }
    $db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=shbook_club_fixture;charset=utf8mb4", 'shbook_club_test', $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ((int) $db->query("SELECT COUNT(*) FROM ay_member WHERE id BETWEEN 5001 AND 5005 AND username LIKE 'lab!_%' ESCAPE '!'")->fetchColumn() !== 5) {
        throw new RuntimeException('Synthetic reader fixtures not found; refusing writes.');
    }
    return $db;
}

function loadInteractionClasses(string $repo): void
{
    require_once $repo . '/core/basic/Config.php';
    require_once $repo . '/core/function/helper.php';
    require_once $repo . '/core/function/handle.php';
    require_once $repo . '/apps/home/model/ClubException.php';
    require_once $repo . '/apps/home/model/ClubModel.php';
    require_once $repo . '/apps/home/controller/ClubController.php';
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $repo = dirname(__DIR__);
    loadInteractionClasses($repo);
    $db = interactionFixtureDb();
    $model = new ClubModel($db);
    ob_start();
    try {
        checkInteraction($model->ready(), 'club and interaction migrations are ready');
        testInteractionModel($db, $model, seedInteractionTopic($model, 5003, '互动来源'), seedInteractionTopic($model, 5005, '不同来源'));
        withInteractionSite($repo, fn () => testInteractionController($db, $model, seedInteractionTopic($model, 5002, '路由和转义来源')));
    } finally {
        ob_end_flush();
    }
}
