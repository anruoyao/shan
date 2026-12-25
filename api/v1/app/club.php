<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;

/**
 * App API：书友圈公开阅读与注册会员写入。
 *
 * GET club/feed  : 主题列表，支持 type=discussion|recommendation 和 cursor。
 * GET club/topic : 主题详情，支持 after/reply/repost_after 分页参数。
 * POST club/create : multipart 发帖（images[]、book_ids[] 为可选数组）。
 * POST club/delete : JSON 删除自己的主题（topic_id、version）。
 * POST club/reply、club/repost、club/like : JSON 互动。
 */
defined('IS_INDEX') || exit('Forbidden');

require_once ROOT_PATH . '/include/club.fun.php';

function app_api_club_require_public(): void
{
    if (sh_club_mode() !== 'public') {
        app_api_fail(404, '书友圈未开放');
    }
}

function app_api_club_model(): ClubModel
{
    app_api_club_require_public();
    try {
        $model = sh_club_model();
        $model->setAuditObserver(sh_club_audit_observer('legacy_member_app'));
    } catch (Throwable $error) {
        app_api_fail(503, '书友圈暂时不可用，请稍后再试');
    }
    if (!$model->ready()) {
        app_api_fail(503, '书友圈暂时不可用，请稍后再试');
    }
    return $model;
}

function app_api_club_require_get()
{
    app_api_club_private_headers();
    if (app_api_method() !== 'GET') {
        app_api_fail(405, '请使用 GET 请求');
    }
}

function app_api_club_private_headers(): void
{
    if (!headers_sent()) {
        // `liked` is viewer-specific; never let a shared proxy replay it to
        // another bearer-token user or to an anonymous visitor.
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        header('Vary: Authorization, X-Token');
    }
}

/** @return int */
function app_api_club_id($key, $required = true)
{
    $value = app_api_input($key);
    if ($value === null || $value === '') {
        if ($required) {
            app_api_fail(400, '缺少' . $key);
        }
        return null;
    }
    if (is_int($value)) {
        if ($value < 1) {
            app_api_fail(422, $key . '无效');
        }
        return $value;
    }
    if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,18}\z/D', $value)) {
        app_api_fail(422, $key . '无效');
    }
    $id = (int) $value;
    if ($id < 1 || (string) $id !== $value) {
        app_api_fail(422, $key . '无效');
    }
    return $id;
}

/** @return array{is_pinned:int,created_at:string,id:int}|null */
function app_api_club_cursor($key)
{
    $raw = app_api_input($key);
    if ($raw === null || $raw === '') {
        return null;
    }
    if (!is_string($raw)) {
        app_api_fail(422, '翻页位置无效，请从列表重新浏览');
    }
    if (preg_match('/\A([01])~(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/D', $raw, $parts)) {
        $pinned = (int) $parts[1];
        $date = $parts[2];
        $rawId = $parts[3];
    } elseif (preg_match('/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/D', $raw, $parts)) {
        $pinned = 0;
        $date = $parts[1];
        $rawId = $parts[2];
    } else {
        app_api_fail(422, '翻页位置无效，请从列表重新浏览');
    }
    $id = (int) $rawId;
    if ($id < 1 || (string) $id !== $rawId) {
        app_api_fail(422, '翻页位置无效，请从列表重新浏览');
    }
    return ['is_pinned' => $pinned, 'created_at' => $date, 'id' => $id];
}

/** @return array{items:array,next:?array} */
function app_api_club_page($page)
{
    $items = [];
    foreach ((array) ($page['items'] ?? []) as $item) {
        if (is_array($item)) {
            $items[] = $item;
        }
    }
    $next = $page['next'] ?? null;
    if (!is_array($next) || !isset($next['created_at'], $next['id'])) {
        $next = null;
    }
    return ['items' => $items, 'next' => $next];
}

function app_api_club_next_cursor($cursor)
{
    return $cursor === null ? null : (int) ($cursor['is_pinned'] ?? 0) . '~' . (string) $cursor['created_at'] . '~' . (int) $cursor['id'];
}

function app_api_club_avatar($raw)
{
    return sh_club_image_url((string) $raw);
}

function app_api_club_book_payload($book)
{
    $id = (int) ($book['id'] ?? 0);
    $available = (bool) ($book['available'] ?? false);
    return [
        'id' => $id,
        'title' => (string) ($book['title'] ?? ''),
        'author' => (string) ($book['author'] ?? ''),
        'cover' => $available ? sh_club_image_url((string) ($book['ico'] ?? '')) : '',
        'available' => $available,
        'detail_url' => $available ? sh_club_book_url($id, (int) ($book['scode'] ?? 0)) : '',
    ];
}

function app_api_club_like_payload($model, $content, $targetType, $viewerId, $url)
{
    $id = (int) ($content['id'] ?? 0);
    if ($id < 1) {
        $content['like_count'] = 0;
        $content['liked'] = false;
        return $content;
    }
    try {
        $summary = $model->likeSummary($targetType, $id, $viewerId > 0 ? $viewerId : null);
    } catch (Throwable $error) {
        app_api_fail(503, '书友圈点赞数据暂时不可用');
    }
    $content['like_count'] = max(0, (int) ($summary['count'] ?? 0));
    $content['liked'] = (bool) ($summary['liked'] ?? false);
    $content['url'] = $url;
    return $content;
}

function app_api_club_topic_payload($model, $topic, $viewerId)
{
    $id = (int) ($topic['id'] ?? 0);
    $version = (int) ($topic['version'] ?? 0);
    $canDelete = $viewerId > 0 && $viewerId === (int) ($topic['author_id'] ?? 0)
        && $version > 0 && sh_club_write_enabled();
    $url = '/club/t/' . $id . '/';
    $books = [];
    foreach ((array) ($topic['books'] ?? []) as $book) {
        if (is_array($book)) {
            $books[] = app_api_club_book_payload($book);
        }
    }
    $images = [];
    foreach ((array) ($topic['images'] ?? []) as $image) {
        if (!is_array($image)) {
            continue;
        }
        $path = (string) ($image['path'] ?? '');
        $imageUrl = app_api_club_avatar($path);
        if ($imageUrl !== '') {
            $images[] = ['position' => (int) ($image['position'] ?? 0), 'path' => $path, 'url' => $imageUrl];
        }
    }
    $payload = [
        'id' => $id,
        'topic_id' => $id,
        'author_id' => (int) ($topic['author_id'] ?? 0),
        'can_delete' => $canDelete,
        'version' => $canDelete ? $version : null,
        'ucode' => isset($topic['ucode']) && $topic['ucode'] !== null ? (int) $topic['ucode'] : null,
        'nickname' => trim((string) ($topic['nickname'] ?? '')) ?: '书友',
        'headpic' => (string) ($topic['headpic'] ?? ''),
        'avatar' => app_api_club_avatar($topic['headpic'] ?? ''),
        'type' => (string) ($topic['type'] ?? 'discussion'),
        'is_pinned' => (int) ($topic['is_pinned'] ?? 0),
        'is_featured' => (int) ($topic['is_featured'] ?? 0),
        'title' => (string) ($topic['title'] ?? ''),
        'body' => (string) ($topic['body'] ?? ''),
        'created_at' => (string) ($topic['created_at'] ?? ''),
        'updated_at' => (string) ($topic['updated_at'] ?? ''),
        'books' => $books,
        'images' => $images,
        'topic_url' => $url,
    ];
    return app_api_club_like_payload($model, $payload, 'topic', $viewerId, $url);
}

function app_api_club_reply_payload($model, $reply, $targetType, $viewerId, $topicId)
{
    $id = (int) ($reply['id'] ?? 0);
    $repost = $targetType === 'repost';
    $parentId = $repost ? (int) ($reply['source_topic_id'] ?? $topicId) : (int) ($reply['topic_id'] ?? $topicId);
    $url = $repost
        ? '/club/reposts/' . $id . '/'
        : '/club/t/' . $parentId . '/?reply=' . $id . '#reply-' . $id;
    $payload = [
        'id' => $id,
        'topic_id' => $parentId,
        'repost_id' => $repost ? $id : 0,
        'author_id' => (int) ($reply['author_id'] ?? 0),
        'ucode' => isset($reply['ucode']) && $reply['ucode'] !== null ? (int) $reply['ucode'] : null,
        'nickname' => trim((string) ($reply['nickname'] ?? '')) ?: '书友',
        'headpic' => (string) ($reply['headpic'] ?? ''),
        'avatar' => app_api_club_avatar($reply['headpic'] ?? ''),
        'body' => (string) ($reply['body'] ?? ''),
        'created_at' => (string) ($reply['created_at'] ?? ''),
        'updated_at' => (string) ($reply['updated_at'] ?? ''),
    ];
    return app_api_club_like_payload($model, $payload, $targetType === 'repost' ? 'repost' : 'reply', $viewerId, $url);
}

function app_api_club_feed()
{
    app_api_club_require_get();
    $rawType = app_api_input('type');
    if ($rawType === null || $rawType === '') {
        $type = null;
    } elseif (!is_string($rawType)) {
        app_api_fail(422, '请选择有效的帖子类型');
    } else {
        $type = trim($rawType);
        if (!in_array($type, ['discussion', 'recommendation'], true)) {
            app_api_fail(422, '请选择有效的帖子类型');
        }
    }
    $cursor = app_api_club_cursor('cursor');
    $user = app_api_current_user(false);
    $viewerId = (int) ($user['id'] ?? 0);
    $model = app_api_club_model();
    try {
        $page = app_api_club_page($model->topics($type, $cursor));
    } catch (Throwable $error) {
        $code = $error->getCode();
        app_api_fail($code >= 400 && $code < 500 ? $code : 503, $code >= 400 && $code < 500 ? $error->getMessage() : '书友圈暂时不可用，请稍后再试');
    }
    $items = [];
    foreach ($page['items'] as $topic) {
        $items[] = app_api_club_topic_payload($model, $topic, $viewerId);
    }
    app_api_ok([
        'items' => $items,
        'next' => app_api_club_next_cursor($page['next']),
        'type' => $type ?? '',
    ]);
}

function app_api_club_topic()
{
    app_api_club_require_get();
    $id = app_api_club_id('topic_id', false);
    if ($id === null) {
        $id = app_api_club_id('id');
    }
    $after = app_api_club_id('after', false);
    $focus = app_api_club_id('reply', false);
    $repostAfter = app_api_club_id('repost_after', false);
    if ($after !== null && $focus !== null) {
        app_api_fail(422, '请选择一种回复定位方式');
    }
    $user = app_api_current_user(false);
    $viewerId = (int) ($user['id'] ?? 0);
    $model = app_api_club_model();
    try {
        $topic = $model->topic($id);
        if ($topic === null) {
            app_api_fail(404, '这个帖子不存在或已不可见');
        }
        $replies = $model->replies($id, $after, $focus);
        $reposts = $model->reposts($id, $repostAfter, null);
    } catch (Throwable $error) {
        $code = $error->getCode();
        app_api_fail($code >= 400 && $code < 500 ? $code : 503, $code >= 400 && $code < 500 ? $error->getMessage() : '书友圈暂时不可用，请稍后再试');
    }
    $replyItems = [];
    foreach ((array) ($replies['items'] ?? []) as $reply) {
        $replyItems[] = app_api_club_reply_payload($model, $reply, 'reply', $viewerId, $id);
    }
    $repostItems = [];
    foreach ((array) ($reposts['items'] ?? []) as $repost) {
        $repostItems[] = app_api_club_reply_payload($model, $repost, 'repost', $viewerId, $id);
    }
    app_api_ok([
        'topic' => app_api_club_topic_payload($model, $topic, $viewerId),
        'replies' => $replyItems,
        'reposts' => $repostItems,
        'next_reply' => isset($replies['next']) && $replies['next'] !== null ? (int) $replies['next'] : null,
        'next_repost' => isset($reposts['next']) && $reposts['next'] !== null ? (int) $reposts['next'] : null,
    ]);
}

/** @return array{0:ClubModel,1:int} */
function app_api_club_write_context(string $mediaType): array
{
    app_api_club_private_headers();
    app_api_require_post();
    app_api_club_require_public();

    // Require an explicit App token header. Neither website cookies nor the
    // legacy App token query/body fallback can authenticate these writes.
    try {
        $user = app_api_current_user(true, true);
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    if (!sh_club_write_enabled()) {
        app_api_fail(503, '书友圈暂时停写，仍可浏览讨论。');
    }
    $actualType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($actualType !== $mediaType) {
        app_api_fail(415, $mediaType === 'multipart/form-data' ? '请使用 multipart/form-data 提交帖子。' : '请使用 JSON 提交。');
    }

    $model = app_api_club_model();
    $memberId = (int) $user['id'];
    try {
        $member = $model->member($memberId, (int) $user['ucode']);
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    if ($member === null) {
        app_api_fail(403, '请登录启用的注册账号后再试。');
    }
    return [$model, $memberId];
}

function app_api_club_write_error(Throwable $error): never
{
    if ($error instanceof ClubException) {
        app_api_fail($error->getCode(), $error->getMessage());
    }
    error_log('[club] App write failed: ' . $error::class);
    app_api_fail(503, '书友圈暂时不可用，请稍后再试');
}

function app_api_club_json_body(): array
{
    $body = app_api_body();
    if (array_is_list($body)) {
        app_api_fail(400, '请提交有效的 JSON 对象。');
    }
    return $body;
}

function app_api_club_delete_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false) {
        app_api_fail(400, 'JSON 请求格式无效。');
    }
    if (strlen($raw) > 8192) {
        app_api_fail(413, 'JSON 请求过大。');
    }
    try {
        $body = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        app_api_fail(400, 'JSON 请求格式无效。');
    }
    if (!$body instanceof stdClass) {
        app_api_fail(400, '请提交有效的 JSON 对象。');
    }
    return get_object_vars($body);
}

function app_api_club_delete_id(array $body, string $key, string $label): int
{
    $value = $body[$key] ?? null;
    if (!is_int($value) || $value < 1) {
        app_api_fail(422, $label . '无效，请刷新后再试。');
    }
    return $value;
}

function app_api_club_write_text(array $body, string $key, string $label): string
{
    $value = $body[$key] ?? null;
    if (!is_string($value)) {
        app_api_fail(422, $label . '格式无效，请重新填写。');
    }
    return $value;
}

function app_api_club_write_id(array $body, string $key, string $label): int
{
    $id = sh_club_positive_id($body[$key] ?? null);
    if ($id === 0) {
        app_api_fail(422, $label . '无效，请刷新页面后再试。');
    }
    return $id;
}

function app_api_club_write_key(array $body): string
{
    $key = $body['request_key'] ?? null;
    if (!is_string($key) || !preg_match('/\A[0-9a-f]{32}\z/D', $key)) {
        app_api_fail(422, '提交编号无效，请重新提交。');
    }
    return $key;
}

function app_api_club_create(): void
{
    [$model, $memberId] = app_api_club_write_context('multipart/form-data');
    $type = app_api_club_write_text($_POST, 'type', '帖子类型');
    if (!in_array($type, ['discussion', 'recommendation'], true)) {
        app_api_fail(422, '请选择有效的帖子类型。');
    }
    $title = app_api_club_write_text($_POST, 'title', '标题');
    $body = app_api_club_write_text($_POST, 'body', '正文');
    $key = app_api_club_write_key($_POST);
    $books = $_POST['book_ids'] ?? [];
    if (!is_array($books)) {
        app_api_fail(422, '关联作品格式不正确，最多可选三本。');
    }
    if (array_key_exists('images', $_POST)) {
        app_api_fail(422, '图片上传数据无效，请重新选择。');
    }

    try {
        $id = sh_club_write_topic_with_images(
            $model,
            $_FILES['images'] ?? null,
            static fn (array $paths): int => $model->createTopic($memberId, $type, $title, $body, $books, $key, $paths),
        );
        $topic = $model->topic($id);
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    if ($topic === null) {
        app_api_fail(404, '这个帖子不存在或已不可见');
    }
    app_api_ok(['topic' => app_api_club_topic_payload($model, $topic, $memberId)]);
}

function app_api_club_delete(): void
{
    [$model, $memberId] = app_api_club_write_context('application/json');
    $fields = app_api_club_delete_json_body();
    $topicId = app_api_club_delete_id($fields, 'topic_id', '主题编号');
    $version = app_api_club_delete_id($fields, 'version', '内容版本');
    try {
        $model->deleteContent($memberId, 'topic', $topicId, $version);
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    app_api_ok(['topic_id' => $topicId, 'deleted' => true]);
}

function app_api_club_reply(): void
{
    app_api_club_write_response('reply');
}

function app_api_club_repost(): void
{
    app_api_club_write_response('repost');
}

function app_api_club_write_response(string $targetType): void
{
    [$model, $memberId] = app_api_club_write_context('application/json');
    $fields = app_api_club_json_body();
    $reply = $targetType === 'reply';
    $topicId = app_api_club_write_id($fields, 'topic_id', $reply ? '主题编号' : '原主题');
    $body = app_api_club_write_text($fields, 'body', $reply ? '回复' : '转发正文');
    $key = app_api_club_write_key($fields);
    try {
        $content = $reply
            ? $model->publicReply($model->createReply($memberId, $topicId, $body, $key))
            : $model->publicRepost($model->createRepost($memberId, $topicId, $body, $key));
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    if ($content === null) {
        app_api_fail(404, '内容不存在或已不可见。');
    }
    app_api_ok([$targetType => app_api_club_reply_payload($model, $content, $targetType, $memberId, $topicId)]);
}

function app_api_club_like(): void
{
    [$model, $memberId] = app_api_club_write_context('application/json');
    $fields = app_api_club_json_body();
    $targetType = app_api_club_write_text($fields, 'target_type', '点赞对象类型');
    if (!in_array($targetType, ['topic', 'reply', 'repost', 'repost_reply'], true)) {
        app_api_fail(422, '请选择有效的点赞对象。');
    }
    $targetId = app_api_club_write_id($fields, 'target_id', '点赞对象');
    $liked = $fields['liked'] ?? null;
    if (!is_bool($liked)) {
        app_api_fail(422, '点赞状态无效，请刷新后重试。');
    }
    try {
        // Desired state makes repeated requests safe; callers can also reuse
        // a key so an old replay cannot undo a later, opposite action.
        $key = array_key_exists('request_key', $fields) ? app_api_club_write_key($fields) : bin2hex(random_bytes(16));
        $result = $model->setLike($memberId, $targetType, $targetId, $liked, $key);
    } catch (Throwable $error) {
        app_api_club_write_error($error);
    }
    app_api_ok(['liked' => $result['liked'], 'like_count' => $result['count']]);
}
