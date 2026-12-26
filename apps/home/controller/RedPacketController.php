<?php
declare(strict_types=1);

namespace app\home\controller;

use app\home\model\ClubException;
use app\home\model\RedPacketException;
use app\home\model\RedPacketFeed;
use app\home\model\RedPacketModel;
use Throwable;

final class RedPacketController
{
    public function index(): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $errorData = [];
        try {
            if (!in_array($method, ['GET', 'POST'], true)) {
                header('Allow: GET, POST');
                throw new RedPacketException('仅支持 GET 和 POST。', 405);
            }
            $proof = sh_club_principal() ?? sh_club_adopt_existing_login();
            $viewer = $proof === null ? null : sh_club_viewer(sh_club_model());
            if ($method === 'POST') {
                $result = $this->submit($viewer);
                $this->json(200, '操作成功', $result);
            } else {
                $this->showBook($viewer);
            }
            return;
        } catch (RedPacketException | ClubException $e) {
            $status = $e->getCode();
            $message = $e->getMessage();
            if ($e instanceof RedPacketException && $e->state !== null) {
                $errorData['state'] = $e->state;
            }
        } catch (Throwable $e) {
            error_log('[redpacket] ' . $e::class);
            $status = 503;
            $message = '红包服务暂时不可用，请稍后重试。';
        }
        if ($method !== 'GET') {
            $this->json($status, $message, $errorData);
            return;
        }
        http_response_code($status);
        $page = 'error';
        $title = '红包';
        require ROOT_PATH . '/template/tpl/html/redpacket/layout.php';
    }

    private function showBook(?array $viewer): void
    {
        $bookId = sh_club_positive_id($_GET['book_id'] ?? null);
        $page = $_GET['page'] ?? 'list';
        $type = $page === 'send' ? ($_GET['type'] ?? null) : '';
        $rules = RedPacketModel::rules();
        if (!$bookId || $bookId > 4294967295 || !in_array($page, ['list', 'types', 'send'], true)
            || ($page === 'send' && (!is_string($type) || !isset($rules[$type])))) {
            throw new RedPacketException('没有找到这个红包页面。', 404);
        }
        $feed = new RedPacketFeed(sh_club_database());
        $book = $feed->book($bookId);
        $title = $book['title'] . ' · 红包';
        if ($page === 'list') {
            $data = self::listData($viewer, $book);
        } else {
            $loginUrl = self::loginUrl('/redpacket.php?book_id=' . $bookId . '&page=' . $page . ($type ? '&type=' . $type : ''));
            if ($viewer === null) {
                if ($loginUrl === '') {
                    throw new RedPacketException('会员登录入口暂不可用，请稍后重试。', 503);
                }
                header('Location: ' . $loginUrl, true, 302);
                return;
            }
            if (!sh_red_packet_available()) {
                throw new RedPacketException('红包服务暂未开放，请稍后再试。', 503);
            }
            $title = $rules[$type]['name'] ?? '选择红包类型';
            $balance = $feed->balance($viewer);
            $csrf = sh_club_csrf($viewer['id']);
            $requestId = bin2hex(random_bytes(16));
            $payUrl = pbcode('member', 'pay', '', 'all');
        }
        require ROOT_PATH . '/template/tpl/html/redpacket/layout.php';
    }

    public static function listData(?array $viewer, ?array $book = null): array
    {
        $rank = $book === null ? ($_GET['rank'] ?? '') : '';
        $before = isset($_GET['before']) ? sh_club_positive_id($_GET['before']) : null;
        if (!in_array($rank, ['', 'books', 'users'], true) || $before === 0) {
            throw new ClubException('红包列表参数无效，请返回第一页。', 422);
        }
        $url = $book === null ? '/club/?tab=redpacket' : '/redpacket.php?book_id=' . $book['id'];
        $data = [
            'book' => $book, 'rank' => $rank, 'items' => [], 'rules' => RedPacketModel::rules(), 'error' => false,
            'startUrl' => $before ? $url : '', 'nextUrl' => '', 'canShare' => self::canShare(),
            'loginUrl' => self::loginUrl($url . ($before ? '&before=' . $before : '')),
            'csrf' => $viewer === null ? '' : sh_club_csrf($viewer['id']),
        ];
        try {
            if (!sh_red_packet_available()) {
                $data['error'] = true;
                return $data;
            }
            $feed = new RedPacketFeed(sh_club_database());
            if ($rank !== '') {
                $data['items'] = $feed->ranking($rank);
            } else {
                $page = $feed->page($viewer['ucode'] ?? 0, $book['id'] ?? null, $before);
                $data['items'] = $page['items'];
                if ($page['next'] !== null) {
                    $data['nextUrl'] = $url . '&before=' . $page['next'];
                }
            }
        } catch (Throwable $e) {
            error_log('[redpacket] list unavailable: ' . $e::class);
            $data['error'] = true;
        }
        return $data;
    }

    private function submit(?array $viewer): array
    {
        if ($viewer === null) {
            throw new RedPacketException('请先登录注册账号。', 401);
        }
        if (!sh_club_csrf_valid($viewer['id'], $_POST['csrf'] ?? null)) {
            throw new RedPacketException('页面已失效，请刷新后重试。', 403);
        }
        $model = new RedPacketModel(sh_club_database());
        $action = $_POST['action'] ?? null;
        if ($action === 'send') {
            if (($_POST['type'] ?? '') === 'share' && (!self::canShare() || !sh_club_model()->ready())) {
                throw new RedPacketException('书友圈暂不可发布荐书帖，请选择其他红包类型。', 503);
            }
            return $model->send($viewer, $_POST);
        }
        $packetId = sh_club_positive_id($_POST['packet_id'] ?? null);
        if ($action !== 'claim' || !$packetId) {
            throw new RedPacketException('红包操作无效。', 422);
        }
        try {
            return $model->claim($viewer, $packetId, ($_POST['vote'] ?? null) === '1');
        } catch (RedPacketException $e) {
            // 只有仍缺少分享记录且本人明确提交荐书正文时才发帖。已领、过期、重试均不额外发帖。
            if ($e->getCode() !== 412 || !isset($_POST['share'])) {
                throw $e;
            }
        }
        if (!self::canShare() || !sh_club_model()->ready()) {
            throw new RedPacketException('书友圈暂时无法发布荐书帖。', 503);
        }
        $body = $_POST['share'];
        $key = $_POST['request_id'] ?? null;
        if (!is_string($body) || trim($body) === '' || mb_strlen($body, 'UTF-8') > 200 || !is_string($key)) {
            throw new RedPacketException('请填写 1～200 字的荐书正文。', 422);
        }
        $book = (new RedPacketFeed(sh_club_database()))->shareBook($packetId);
        $title = '推荐《' . mb_substr($book['title'], 0, 76, 'UTF-8') . '》';
        sh_club_model()->createTopic($viewer['id'], 'recommendation', $title, $body, [$book['id']], $key);
        // 发帖走原有频控、审计及幂等流程；实际领取仍须重新验证公开记录和剩余份额。
        try {
            return $model->claim($viewer, $packetId);
        } catch (RedPacketException $e) {
            throw new RedPacketException('荐书帖已发布。' . $e->getMessage(), $e->getCode(), $e, $e->state);
        }
    }

    private static function canShare(): bool
    {
        return sh_club_mode() === 'public' && sh_club_write_enabled();
    }

    private static function loginUrl(string $path): string
    {
        require_once ROOT_PATH . '/include/member/include/auth-dialog.fun.php';
        $returnUrl = sh_member_auth_return_url($path);
        if (!sh_club_is_login_return($returnUrl)) {
            return sh_club_login_url('/club/');
        }
        $loginUrl = sh_member_auth_login_url($returnUrl, '', is_mobile() ? 'wap' : '');
        return sh_member_auth_origin(parse_url($loginUrl) ?: []) === sh_member_auth_origin(parse_url($returnUrl)) ? $loginUrl : '';
    }

    private function json(int $status, string $message, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['code' => $status === 200 ? 1 : $status, 'msg' => $message, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
