<?php
declare(strict_types=1);
/**
 * App API：书友圈消息中心。
 *
 * The WAP message center is backed by ay_club_notification.  ay_message is the
 * public guest/message-board table and has no recipient/read-state contract, so
 * it is intentionally not queried here.
 */
defined('IS_INDEX') || exit('Forbidden');

require_once ROOT_PATH . '/include/club.fun.php';

/**
 * Keep viewer-specific notification responses out of shared caches.
 */
function app_api_messages_private_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Vary: Authorization, X-Token');
}

function app_api_messages_require_get(): void
{
    app_api_messages_private_headers();
    if (app_api_method() !== 'GET') {
        app_api_fail(405, '请使用 GET 请求');
    }
}

function app_api_messages_require_post(): void
{
    app_api_messages_private_headers();
    if (app_api_method() !== 'POST') {
        app_api_fail(405, '请使用 POST 请求');
    }
}

/**
 * app_api_current_user() retains the legacy ?token fallback for older routes.
 * The messages contract deliberately accepts credentials only from Bearer or
 * X-Token headers, never from a query string or a browser session.
 */
function app_api_messages_has_header_token(): bool
{
    $authorization = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
        $authorization = trim($_SERVER['HTTP_AUTHORIZATION']);
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authorization = trim($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }
    if ($authorization !== '' && preg_match('/\ABearer[ \t]+[^ \t].*\z/i', $authorization) === 1) {
        return true;
    }
    if (!isset($_SERVER['HTTP_X_TOKEN']) || !is_string($_SERVER['HTTP_X_TOKEN'])) {
        return false;
    }
    $token = trim($_SERVER['HTTP_X_TOKEN']);
    // app_api_token() treats the string "0" as empty; reject it here so a
    // query-string token can never be selected as a fallback for this route.
    return $token !== '' && $token !== '0';
}

function app_api_messages_current_user(): array
{
    if (!app_api_messages_has_header_token()) {
        app_api_fail(401, '请使用 Bearer 或 X-Token 登录');
    }
    $user = app_api_current_user(true);
    if (!is_array($user) || (int) ($user['id'] ?? 0) < 1) {
        app_api_fail(401, '请先登录');
    }
    return $user;
}

/** @return string */
function app_api_messages_type(): string
{
    $raw = app_api_input('type', null);
    if ($raw === null || $raw === '') {
        return 'all';
    }
    if (!is_string($raw)) {
        app_api_fail(422, '消息类型无效');
    }
    $type = trim($raw);
    if (!in_array($type, ['all', 'likes', 'comments', 'follows'], true)) {
        app_api_fail(422, '消息类型无效');
    }
    return $type;
}

/** @return array{created_at:string,id:int}|null */
function app_api_messages_cursor(): ?array
{
    $raw = app_api_input('cursor', null);
    if ($raw === null || $raw === '') {
        return null;
    }
    if (!is_string($raw) || !preg_match(
        '/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/D',
        $raw,
        $parts,
    )) {
        app_api_fail(422, '消息翻页位置无效，请从消息中心重新浏览');
    }
    $id = (int) $parts[2];
    if ($id < 1 || (string) $id !== $parts[2]) {
        app_api_fail(422, '消息翻页位置无效，请从消息中心重新浏览');
    }
    return ['created_at' => $parts[1], 'id' => $id];
}

function app_api_messages_next_cursor(mixed $cursor): ?string
{
    if (!is_array($cursor)) {
        return null;
    }
    $date = $cursor['created_at'] ?? null;
    $rawId = $cursor['id'] ?? null;
    $id = 0;
    if (is_int($rawId)) {
        $id = $rawId;
    } elseif (is_string($rawId) && preg_match('/\A[1-9][0-9]{0,18}\z/D', $rawId) === 1) {
        $id = (int) $rawId;
        if ((string) $id !== $rawId) {
            return null;
        }
    }
    if (!is_string($date) || $date === '' || $id < 1) {
        return null;
    }
    return $date . '~' . $id;
}

function app_api_messages_model()
{
    if (function_exists('sh_club_mode') && sh_club_mode() !== 'public') {
        app_api_fail(404, '书友圈未开放');
    }
    try {
        $model = sh_club_model();
    } catch (Throwable $error) {
        app_api_fail(503, '书友圈消息暂时不可用，请稍后再试');
    }
    if (!is_object($model) || !method_exists($model, 'ready') || !$model->ready()) {
        app_api_fail(503, '书友圈消息暂时不可用，请稍后再试');
    }
    return $model;
}

function app_api_messages_action_text(string $eventType): string
{
    return match ($eventType) {
        'like' => '赞了你的动态',
        'reply' => '评论了你的动态',
        'repost' => '转发了你的动态',
        'repost_reply' => '回复了你的转发',
        'follow' => '关注了你',
        default => '与你有新的互动',
    };
}

function app_api_messages_plain_text(mixed $value, int $limit = 240): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = trim(strip_tags((string) $value));
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    if ($limit > 0 && function_exists('mb_substr')) {
        $text = mb_substr($text, 0, $limit, 'UTF-8');
    } elseif ($limit > 0) {
        $text = substr($text, 0, $limit);
    }
    return $text;
}

function app_api_messages_target_url(array $item): string
{
    $targetType = (string) ($item['target_type'] ?? '');
    $targetId = (int) ($item['target_id'] ?? 0);
    $referenceType = (string) ($item['reference_type'] ?? '');
    $referenceId = (int) ($item['reference_id'] ?? 0);
    if ($targetId < 1) {
        return '/club/';
    }
    if ($targetType === 'topic') {
        $url = '/club/t/' . $targetId . '/';
        return $referenceType === 'reply' && $referenceId > 0
            ? $url . '?reply=' . $referenceId . '#reply-' . $referenceId
            : $url;
    }
    if ($targetType === 'reply') {
        if ($referenceType === 'topic' && $referenceId > 0) {
            return '/club/t/' . $referenceId . '/?reply=' . $targetId . '#reply-' . $targetId;
        }
        return '/club/';
    }
    if ($targetType === 'repost') {
        $url = '/club/reposts/' . $targetId . '/';
        return $referenceType === 'repost_reply' && $referenceId > 0
            ? $url . '?reply=' . $referenceId . '#reply-' . $referenceId
            : $url;
    }
    if ($targetType === 'repost_reply') {
        if ($referenceType === 'repost' && $referenceId > 0) {
            return '/club/reposts/' . $referenceId . '/?reply=' . $targetId . '#reply-' . $targetId;
        }
        return '/club/';
    }
    return '/club/';
}

function app_api_messages_read_flag(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value > 0;
    }
    if (is_string($value)) {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
    return false;
}

/** @return array<string,mixed> */
function app_api_messages_item(array $item): array
{
    $eventType = (string) ($item['type'] ?? $item['notification_type'] ?? '');
    $nickname = app_api_messages_plain_text($item['nickname'] ?? $item['actor_nickname'] ?? '书友', 80);
    if ($nickname === '') {
        $nickname = '书友';
    }
    $actionText = app_api_messages_action_text($eventType);
    $excerpt = app_api_messages_plain_text(
        $item['excerpt'] ?? $item['target_title'] ?? $item['title'] ?? $item['body'] ?? '',
        240,
    );
    $targetUrl = app_api_messages_target_url($item);
    $readAt = $item['read_at'] ?? null;
    $isRead = array_key_exists('is_read', $item)
        ? app_api_messages_read_flag($item['is_read'])
        : ($readAt !== null && (string) $readAt !== '');
    $ucode = (int) ($item['ucode'] ?? $item['actor_ucode'] ?? 0);
    $headpic = (string) ($item['headpic'] ?? $item['actor_headpic'] ?? '');

    return [
        'id' => (int) ($item['id'] ?? 0),
        'title' => $nickname . $actionText,
        'body' => $excerpt !== '' ? $excerpt : $actionText,
        'type' => $eventType,
        'created_at' => (string) ($item['created_at'] ?? ''),
        'read' => $isRead,
        'target_url' => $targetUrl,
        // Keep the WAP message-center fields available to App clients that need
        // richer rendering, while never exposing recipient or private account data.
        'actor_id' => (int) ($item['actor_id'] ?? $item['member_id'] ?? 0),
        'actor_ucode' => $ucode > 0 ? $ucode : null,
        'actor_nickname' => $nickname,
        'actor_headpic' => $headpic,
        'ucode' => $ucode > 0 ? $ucode : null,
        'nickname' => $nickname,
        'headpic' => $headpic,
        'action_text' => $actionText,
        'excerpt' => $excerpt,
        'url' => $targetUrl,
        'target_type' => (string) ($item['target_type'] ?? ''),
        'target_id' => (int) ($item['target_id'] ?? 0),
        'reference_type' => (string) ($item['reference_type'] ?? ''),
        'reference_id' => (int) ($item['reference_id'] ?? 0),
        'read_at' => $readAt === null ? null : (string) $readAt,
    ];
}

/**
 * The existing notification query intentionally returns event metadata only.
 * Resolve a short public target excerpt through ClubModel's visibility-aware
 * lookups when those methods are available; fixture models may provide an
 * excerpt directly and do not need these optional calls.
 */
function app_api_messages_enrich_excerpt($model, array $item): array
{
    foreach (['excerpt', 'target_title', 'title', 'body'] as $field) {
        if (isset($item[$field]) && app_api_messages_plain_text($item[$field]) !== '') {
            return $item;
        }
    }
    $targetId = (int) ($item['target_id'] ?? 0);
    if ($targetId < 1) {
        return $item;
    }
    $method = match ((string) ($item['target_type'] ?? '')) {
        'topic' => 'topic',
        'reply' => 'publicReply',
        'repost' => 'publicRepost',
        'repost_reply' => 'publicRepostReply',
        default => '',
    };
    if ($method === '' || !is_object($model) || !method_exists($model, $method)) {
        return $item;
    }
    try {
        $target = $model->{$method}($targetId);
    } catch (Throwable $error) {
        return $item;
    }
    if (!is_array($target)) {
        return $item;
    }
    $item['excerpt'] = $target['body'] ?? $target['title'] ?? '';
    if (isset($target['title']) && app_api_messages_plain_text($target['title']) !== '') {
        $item['target_title'] = $target['title'];
    }
    return $item;
}

/**
 * Shared pure-ish page operation used by the route and the isolated fixture
 * tests. ClubModel itself reads ay_club_notification from its primary PDO.
 *
 * @return array{items:list<array<string,mixed>>,next:?string,unread_count:int,counts:array{all:int}}
 */
function app_api_messages_inbox_data($model, int $recipientId, string $type, ?array $cursor = null): array
{
    if ($recipientId < 1) {
        throw new InvalidArgumentException('消息收件人无效');
    }
    if (!in_array($type, ['all', 'likes', 'comments', 'follows'], true)) {
        throw new InvalidArgumentException('消息类型无效');
    }
    $page = $model->notifications($recipientId, $cursor, $type);
    $items = [];
    foreach ((array) ($page['items'] ?? []) as $item) {
        if (is_array($item)) {
            $items[] = app_api_messages_item(app_api_messages_enrich_excerpt($model, $item));
        }
    }
    $unread = max(0, (int) $model->unreadNotificationCount($recipientId));
    return [
        'items' => $items,
        'next' => app_api_messages_next_cursor($page['next'] ?? null),
        'unread_count' => $unread,
        // Only the aggregate total is available from the existing model. Do not
        // fabricate per-category unread counts from page rows.
        'counts' => ['all' => $unread],
    ];
}

/** @return list<int> */
function app_api_messages_parse_ids(mixed $value): ?array
{
    if ($value === null || $value === '') {
        return [];
    }
    if (!is_array($value)) {
        $value = [$value];
    }
    if (!array_is_list($value) || count($value) > 100) {
        return null;
    }
    $ids = [];
    foreach ($value as $rawId) {
        $id = $rawId;
        if (is_string($rawId) && preg_match('/\A[1-9][0-9]{0,18}\z/D', $rawId) === 1) {
            $id = (int) $rawId;
            if ((string) $id !== $rawId) {
                return null;
            }
        }
        if (!is_int($id) || $id < 1) {
            return null;
        }
        if (!in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

/** @return array{updated:int,unread_count:int} */
function app_api_messages_read_data($model, int $recipientId, array $ids): array
{
    if ($recipientId < 1) {
        throw new InvalidArgumentException('消息收件人无效');
    }
    $updated = (int) $model->markNotificationsRead($recipientId, $ids);
    return [
        'updated' => max(0, $updated),
        'unread_count' => max(0, (int) $model->unreadNotificationCount($recipientId)),
    ];
}

function app_api_messages_inbox(): void
{
    app_api_messages_require_get();
    $user = app_api_messages_current_user();
    $type = app_api_messages_type();
    $cursor = app_api_messages_cursor();
    $model = app_api_messages_model();
    try {
        app_api_ok(app_api_messages_inbox_data($model, (int) $user['id'], $type, $cursor));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        if ($code >= 400 && $code < 500) {
            app_api_fail($code, $error->getMessage());
        }
        app_api_fail(503, '书友圈消息暂时不可用，请稍后再试');
    }
}

function app_api_messages_read(): void
{
    app_api_messages_require_post();
    $user = app_api_messages_current_user();
    $value = app_api_input('ids', null);
    if ($value === null) {
        $value = app_api_input('id', null);
    }
    $ids = app_api_messages_parse_ids($value);
    if ($ids === null) {
        app_api_fail(422, '已读消息编号无效');
    }
    $model = app_api_messages_model();
    try {
        app_api_ok(app_api_messages_read_data($model, (int) $user['id'], $ids));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        if ($code >= 400 && $code < 500) {
            app_api_fail($code, $error->getMessage());
        }
        app_api_fail(503, '书友圈消息暂时不可用，请稍后再试');
    }
}
