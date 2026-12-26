<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\RedPacketException;
use app\home\model\RedPacketFeed;
use app\home\model\RedPacketModel;

defined('IS_INDEX') || exit('Forbidden');

/** App 只适配令牌和 JSON；发放、领取、资格检查、幂等和退款均沿用网页账本。 */
function app_api_redpacket(): never
{
    $route = app_api_route();
    $read = in_array($route, ['redpacket/feed', 'redpacket/rank'], true);
    if ($read) {
        app_api_club_require_get();
    } else {
        app_api_club_private_headers();
        app_api_require_post();
    }
    try {
        // Never bind web sessions or accept a token from a URL or the JSON body.
        if (!$read) {
            $user = app_api_current_user(true, true);
            $media = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($media !== 'application/json') {
                app_api_fail(415, '请使用 JSON 提交。');
            }
            $body = app_api_club_json_body();
            $result = $route === 'redpacket/send'
                ? app_api_redpacket_send($user, $body)
                : app_api_redpacket_claim($user, $body);
        } else {
            if (!sh_red_packet_available()) {
                app_api_fail(503, '红包服务暂未开放，请稍后再试。');
            }
            $feed = new RedPacketFeed(sh_club_database());
            $result = $route === 'redpacket/rank'
                ? app_api_redpacket_rank($feed)
                : app_api_redpacket_feed($feed);
        }
    } catch (RedPacketException | ClubException $error) {
        $extra = $error instanceof RedPacketException && $error->state !== null ? ['state' => $error->state] : null;
        app_api_fail($error->getCode(), $error->getMessage(), $extra);
    } catch (Throwable $error) {
        error_log('[redpacket] App operation failed: ' . $error::class);
        app_api_fail(503, '红包服务暂时不可用，请稍后重试。');
    }
    app_api_ok($result);
}

function app_api_redpacket_can_share(): bool
{
    return sh_club_mode() === 'public' && sh_club_write_enabled();
}

function app_api_redpacket_feed(RedPacketFeed $feed): array
{
    $bookId = app_api_club_id('book_id', false);
    $before = app_api_club_id('before', false);
    if ($bookId !== null) {
        $feed->book($bookId); // Distinguish an empty book from a removed one.
    } else {
        // Discovery belongs to the public club; individual books have a separate entry.
        app_api_club_require_public();
    }
    $user = app_api_current_user(false, true);
    $page = $feed->page((int) ($user['ucode'] ?? 0), $bookId, $before);
    $items = [];
    foreach ($page['items'] as $row) {
        // Only pass the public, normalized fields, not raw headpic/ico or internal IDs.
        $items[] = [
            'id' => (int) $row['id'], 'book_id' => (int) $row['book_id'],
            'book_title' => $row['book_title'], 'cover' => $row['cover'],
            'nickname' => $row['nickname'], 'avatar' => $row['avatar'],
            'message' => $row['message'], 'type' => $row['type'], 'created_at' => $row['created_at'],
            'total_amount' => (int) $row['total_amount'], 'total_count' => (int) $row['total_count'],
            'remaining_count' => (int) $row['remaining_count'], 'state' => $row['state'],
            'claimed_amount' => (int) $row['claimed_amount'],
        ];
    }
    return ['items' => $items, 'next' => $page['next'], 'book_id' => $bookId,
        'can_share' => app_api_redpacket_can_share()];
}

function app_api_redpacket_rank(RedPacketFeed $feed): array
{
    app_api_club_require_public();
    $rank = app_api_input('rank');
    if (!in_array($rank, ['books', 'users'], true)) {
        app_api_fail(422, '请选择有效的红包榜单。');
    }
    $items = [];
    foreach ($feed->ranking($rank) as $row) {
        $items[] = [
            'id' => (int) $row['id'], 'name' => $row['name'], 'image' => $row['image'],
            'amount' => (int) $row['amount'], 'count' => (int) $row['count'],
        ];
    }
    return ['rank' => $rank, 'items' => $items];
}

function app_api_redpacket_send(array $user, array $body): array
{
    foreach (['book_id', 'count', 'amount'] as $field) {
        // The common model accepts canonical decimal form fields. Do not coerce floats or bools.
        if (is_int($body[$field] ?? null)) {
            $body[$field] = (string) $body[$field];
        }
    }
    if (($body['type'] ?? '') === 'share' && (!app_api_redpacket_can_share() || !sh_club_model()->ready())) {
        app_api_fail(503, '书友圈暂不可发布荐书帖，请选择其他红包类型。');
    }
    return (new RedPacketModel(sh_club_database()))->send($user, $body);
}

function app_api_redpacket_claim(array $user, array $body): array
{
    $id = app_api_club_write_id($body, 'packet_id', '红包编号');
    $vote = $body['vote'] ?? false;
    if (!is_bool($vote) || ($vote && isset($body['share']))) {
        app_api_fail(422, '红包操作无效。');
    }
    $model = new RedPacketModel(sh_club_database());
    try {
        return $model->claim($user, $id, $vote);
    } catch (RedPacketException $error) {
        // Only a missing qualifying recommendation may trigger a new public post.
        if ($error->getCode() !== 412 || !isset($body['share'])) {
            throw $error;
        }
    }
    if (!app_api_redpacket_can_share()) {
        app_api_fail(503, '书友圈暂时无法发布荐书帖。');
    }
    $text = $body['share'];
    $key = $body['request_id'] ?? null;
    if (!is_string($text) || trim($text) === '' || mb_strlen($text, 'UTF-8') > 200
        || !is_string($key) || !preg_match('/\A[0-9a-f]{32}\z/D', $key)) {
        app_api_fail(422, '请填写 1～200 字的荐书正文并使用有效提交编号。');
    }
    $book = (new RedPacketFeed(sh_club_database()))->shareBook($id);
    $title = '推荐《' . mb_substr($book['title'], 0, 76, 'UTF-8') . '》';
    app_api_club_model()->createTopic((int) $user['id'], 'recommendation', $title, $text, [$book['id']], $key);
    try {
        return $model->claim($user, $id);
    } catch (RedPacketException $error) {
        throw new RedPacketException('荐书帖已发布。' . $error->getMessage(), $error->getCode(), $error, $error->state);
    }
}
