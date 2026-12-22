<?php
/**
 * App API：书友圈只读数据。
 *
 * GET club/feed  : 主题列表，支持 type=discussion|recommendation 和 cursor。
 * GET club/topic : 主题详情，支持 after/reply/repost_after 分页参数。
 */
defined('IS_INDEX') || exit('Forbidden');

require_once ROOT_PATH . '/include/club.fun.php';

/**
 * Require a GET request and the public community read model.
 * The bearer token remains optional; it is only used for liked state.
 */
function app_api_club_model()
{
    if (function_exists('sh_club_mode') && sh_club_mode() !== 'public') {
        app_api_fail(404, '书友圈未开放');
    }
    try {
        $model = sh_club_model();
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
    if (app_api_method() !== 'GET') {
        app_api_fail(405, '请使用 GET 请求');
    }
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
