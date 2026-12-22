<?php

declare(strict_types=1);

namespace app\home\controller;

use app\home\model\ClubException;
use app\home\model\ClubModel;

final class ClubController
{
    private const TYPES = ['discussion' => '讨论', 'recommendation' => '推书'];
    private const ROUTES = [
        '/club' => ['home-redirect', 'GET'],
        '/club/' => ['list', 'GET'],
        '/club/new/' => ['new', 'GET'],
        '/club/api/books' => ['books', 'GET'],
        '/club/topics/' => ['create-topic', 'POST'],
        '/club/reposts/' => ['create-repost', 'POST'],
        '/club/reports/' => ['report', 'POST'],
        '/club/likes/' => ['toggle-like', 'POST'],
        '/club/notifications/' => ['notifications', 'GET'],
        '/club/notifications/read/' => ['read-notifications', 'POST'],
    ];

    private ?ClubModel $model = null;
    private ?array $viewer = null;
    private bool $clubVisible = false;
    private bool $writeEnabled = false;
    private bool $modelReady = false;

    public function index(): void
    {
        $this->model = null;
        $this->viewer = null;
        $this->clubVisible = false;
        $this->writeEnabled = false;
        $this->modelReady = false;
        $this->headers();
        require_once ROOT_PATH . '/include/club.fun.php';
        $path = sh_club_request_path();
        $route = $this->route($path);
        $json = $this->jsonPath($path);
        $loginPath = null;

        try {
            $mode = sh_club_mode();
            if ($route === null || !in_array($mode, ['pilot', 'public'], true)) {
                throw new ClubException('没有找到这个页面。', 404);
            }
            [$action, $allowed, $id] = $route;
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            $this->clubVisible = $mode === 'public';
            if ($mode === 'pilot') {
                $this->loadViewer(pilot: true);
                if ($this->viewer === null) {
                    // A fresh allowlisted member has no proof until the existing
                    // password form completes. Give GET routes a same-origin
                    // onboarding URL; keep direct writes fail-closed.
                    if ($method === 'GET') {
                        $loginUrl = sh_club_login_url($path);
                        if ($loginUrl !== '') {
                            $this->redirect($loginUrl, 302);
                            return;
                        }
                    }
                    throw new ClubException('没有找到这个页面。', 404);
                }
                $this->clubVisible = true;
            }
            if (!in_array($method, explode(', ', $allowed), true)) {
                header('Allow: ' . $allowed);
                throw new ClubException('此地址不支持当前请求方法。', 405);
            }
            if ($mode === 'public') {
                $this->loadViewer();
            }

            $this->writeEnabled = sh_club_write_enabled();
            $post = $method === 'POST';
            $formPage = $action === 'new' || $action === 'repost-editor'
                || ($action === 'edit-topic' && !$post);
            $needsMember = $post || $formPage || $action === 'books' || $action === 'notifications';
            $needsWrite = $post || $formPage || $action === 'books';
            if ($needsMember && $this->viewer === null) {
                if ($formPage) {
                    $loginUrl = sh_club_login_url($path);
                    if ($loginUrl === '') {
                        throw new ClubException('会员登录入口暂不可用，请稍后再试。', 503);
                    }
                    $this->redirect($loginUrl, 302);
                    return;
                }
                if ($action === 'notifications') {
                    $loginPath = '/club/notifications/';
                }
                if ($post) {
                    $loginPath = match ($action) {
                        'create-topic' => '/club/new/',
                        'create-repost' => $id === null ? '/club/' : $this->topicUrl($id),
                        'create-repost-reply', 'edit-repost', 'delete-repost' => $this->repostDetailUrl($id),
                        'edit-repost-reply', 'delete-repost-reply' => '/club/',
                        'create-reply', 'edit-topic', 'delete-topic' => $this->topicUrl($id),
                        'read-notifications' => '/club/notifications/',
                        default => '/club/',
                    };
                }
                throw new ClubException('请登录启用的注册账号后再试。', 401);
            }
            if ($needsWrite && !$this->writeEnabled) {
                throw new ClubException('书友圈暂时停写，仍可浏览讨论。', 503);
            }
            $memberId = (int) ($this->viewer['id'] ?? 0);
            if ($post && !sh_club_csrf_valid($memberId, $_POST['csrf'] ?? null)) {
                throw new ClubException('表单已失效，请返回页面刷新后重试。', 403);
            }
            $this->model ??= sh_club_model();
            if (!$this->model->ready()) {
                throw new ClubException('书友圈暂不可用，请稍后再来。', 503);
            }
            $this->modelReady = true;

            match ($action) {
                'home-redirect' => $this->redirect($this->listUrl(...$this->listQuery()), 308),
                'list' => $this->showList(),
                'book-list' => $this->showList($id),
                'media' => $this->serveTopicImage($path),
                'topic' => $this->showTopicFromQuery($id),
                'new' => $this->showEditor(null),
                'repost-editor' => $this->showRepostEditor($id),
                'books' => $this->searchBooks($memberId),
                'create-topic' => $this->saveTopic($memberId, null),
                'create-repost' => $this->saveRepost($memberId, $id),
                'edit-topic' => $post ? $this->saveTopic($memberId, $id) : $this->showEditor($this->ownTopic($id)),
                'create-reply' => $this->saveReply($memberId, $id),
                'repost' => $this->showRepostFromQuery($id),
                'create-repost-reply' => $this->saveRepostReply($memberId, $id),
                'edit-repost' => $this->editRepost($memberId, $id),
                'delete-repost' => $this->deleteContent($memberId, 'repost', $id),
                'edit-repost-reply' => $this->editRepostReply($memberId, $id),
                'delete-repost-reply' => $this->deleteContent($memberId, 'repost_reply', $id),
                'edit-reply' => $this->editReply($memberId, $id),
                'delete-topic' => $this->deleteContent($memberId, 'topic', $id),
                'delete-reply' => $this->deleteContent($memberId, 'reply', $id),
                'report' => $this->report($memberId),
                'toggle-like' => $this->toggleLike($memberId),
                'notifications' => $this->showNotifications($memberId),
                'read-notifications' => $this->readNotifications($memberId),
            };
        } catch (ClubException $error) {
            $this->fail($error->getCode(), $error->getMessage(), $json, $loginPath);
        } catch (\Throwable $error) {
            // Do not log request/form content, credentials, or driver exception messages.
            error_log('[club] Reader request failed: ' . $error::class);
            $this->fail(500, '暂时无法完成请求，请稍后再试。', $json);
        }
    }

    private function loadViewer(bool $pilot = false): void
    {
        $proof = sh_club_principal() ?? sh_club_adopt_existing_login();
        if ($proof === null || ($pilot && !sh_club_is_pilot_member((int) $proof['id']))) {
            return;
        }
        $this->viewer = sh_club_viewer($this->model ??= sh_club_model());
    }

    private function route(string $path): ?array
    {
        if (isset(self::ROUTES[$path])) {
            return [...self::ROUTES[$path], null];
        }
        if (preg_match('~\A/club/media/[0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z~D', $path)) {
            return ['media', 'GET', null];
        }
        if (preg_match('~\A/club/book/([1-9][0-9]{0,18})/\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            return $id === null ? null : ['book-list', 'GET', $id];
        }
        if (preg_match('~\A/club/t/([1-9][0-9]{0,18})/(?:(edit|delete|replies|repost|reposts)/)?\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            return $id === null ? null : match ($parts[2] ?? '') {
                '' => ['topic', 'GET', $id],
                'edit' => ['edit-topic', 'GET, POST', $id],
                'delete' => ['delete-topic', 'POST', $id],
                'replies' => ['create-reply', 'POST', $id],
                'repost' => ['repost-editor', 'GET', $id],
                'reposts' => ['create-repost', 'POST', $id],
            };
        }
        if (preg_match('~\A/club/(?:reposts|r)/([1-9][0-9]{0,18})/(?:replies/)?\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            if ($id === null) {
                return null;
            }
            return str_ends_with($path, '/replies/')
                ? ['create-repost-reply', 'POST', $id]
                : ['repost', 'GET', $id];
        }
        if (preg_match('~\A/club/reposts/([1-9][0-9]{0,18})/(edit|delete)/\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            return $id === null ? null : [$parts[2] . '-repost', 'POST', $id];
        }
        if (preg_match('~\A/club/replies/([1-9][0-9]{0,18})/(edit|delete)/\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            return $id === null ? null : [$parts[2] . '-reply', 'POST', $id];
        }
        if (preg_match('~\A/club/repost-replies/([1-9][0-9]{0,18})/(edit|delete)/\z~', $path, $parts)) {
            $id = $this->positiveId($parts[1]);
            return $id === null ? null : [$parts[2] . '-repost-reply', 'POST', $id];
        }
        return null;
    }

    private function listQuery(): array
    {
        $type = $_GET['type'] ?? null;
        if ($type !== null && (!is_string($type) || !isset(self::TYPES[$type]))) {
            throw new ClubException('请选择有效的帖子类型。', 422);
        }
        $raw = $_GET['cursor'] ?? null;
        $cursor = null;
        if ($raw !== null) {
            if (!is_string($raw)) {
                throw new ClubException('翻页位置无效，请从列表重新浏览。', 422);
            }
            if (preg_match(
                '/\A([01])~(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/',
                $raw,
                $parts,
            )) {
                $id = $this->positiveId($parts[3]);
                $pinned = (int) $parts[1];
                $date = $parts[2];
            } elseif (preg_match(
                '/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/',
                $raw,
                $parts,
            )) {
                $id = $this->positiveId($parts[2]);
                $pinned = 0;
                $date = $parts[1];
            } else {
                throw new ClubException('翻页位置无效，请从列表重新浏览。', 422);
            }
            if ($id === null) {
                throw new ClubException('翻页位置无效，请从列表重新浏览。', 422);
            }
            $cursor = ['is_pinned' => $pinned, 'created_at' => $date, 'id' => $id];
        }
        return [$type, $cursor];
    }

    private function showList(?int $bookId = null): void
    {
        [$type, $cursor] = $this->listQuery();
        $bookTitle = null;
        if ($bookId !== null) {
            $bookTitle = $this->model->publicBookTitle($bookId);
            if ($bookTitle === null) {
                throw new ClubException('没有找到这本作品。', 404);
            }
        }
        $page = $this->model->topics($type, $cursor, $bookId);
        $topics = array_map(function (array $topic): array {
            $topicId = (int) $topic['id'];
            $topic['repostUrl'] = $this->repostEditorUrl($topicId);
            $topic['replyUrl'] = $this->topicUrl($topicId) . '#replies';
            return $this->decorateLike($topic, 'topic', $this->topicUrl($topicId));
        }, $page['items']);
        $pinnedTopics = array_values(array_filter($topics, static fn (array $topic): bool => (int) ($topic['is_pinned'] ?? 0) === 1));
        $topics = array_values(array_filter($topics, static fn (array $topic): bool => (int) ($topic['is_pinned'] ?? 0) !== 1));
        $canWrite = $this->viewer !== null && $this->writeEnabled;
        $this->render('list', '书友圈', [
            'topics' => $topics,
            'pinnedTopics' => $pinnedTopics,
            'type' => $type,
            'startUrl' => $cursor === null ? '' : $this->listUrl($type, null, $bookId),
            'nextUrl' => $page['next'] === null ? '' : $this->listUrl($type, $page['next'], $bookId),
            'bookId' => $bookId,
            'bookTitle' => $bookTitle,
            'newUrl' => !$this->writeEnabled ? '' : ($this->viewer === null ? sh_club_login_url('/club/new/') : '/club/new/'),
            'csrf' => $canWrite ? sh_club_csrf((int) $this->viewer['id']) : '',
        ]);
    }

    private function serveTopicImage(string $requestPath): never
    {
        if (preg_match('~\A/club/media/([0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif))\z~D', $requestPath, $parts) !== 1) {
            throw new ClubException('没有找到这个页面。', 404);
        }
        $relative = 'uploads/club/' . $parts[1];
        $stored = $this->model->visibleTopicImagePath($relative);
        if ($stored === null) {
            throw new ClubException('没有找到这张图片。', 404);
        }
        $absolute = rtrim(ROOT_PATH, '/') . '/' . $stored;
        if (!is_file($absolute) || !is_readable($absolute)) {
            throw new ClubException('没有找到这张图片。', 404);
        }
        $mime = match (strtolower(pathinfo($absolute, PATHINFO_EXTENSION))) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => throw new ClubException('没有找到这张图片。', 404),
        };
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . (string) filesize($absolute));
        readfile($absolute);
        exit;
    }

    private function showTopicFromQuery(int $id): void
    {
        $after = isset($_GET['after']) ? $this->requireId($_GET['after'], '翻页位置') : null;
        $focus = isset($_GET['reply']) ? $this->requireId($_GET['reply'], '回复位置') : null;
        $repostAfter = isset($_GET['repost_after']) ? $this->requireId($_GET['repost_after'], '转发翻页位置') : null;
        if ($after !== null && $focus !== null) {
            throw new ClubException('请选择一种回复定位方式。', 422);
        }
        $this->showTopic($id, $after, $focus, repostAfter: $repostAfter,
            notice: ($_GET['reported'] ?? null) === '1' && $this->viewer !== null);
    }

    private function showTopic(
        int $id,
        ?int $after = null,
        ?int $focus = null,
        ?int $repostAfter = null,
        array $draft = [],
        ?ClubException $error = null,
        bool $notice = false,
    ): void {
        $topic = $this->decorateLike($this->visibleTopic($id), 'topic', $this->topicUrl($id));
        $page = $this->model->replies($id, $after, $focus);
        $repostPage = $this->model->reposts($id, $repostAfter, null);
        $reposts = array_map(fn (array $repost): array => $this->decorateRepost($repost), $repostPage['items']);
        $replies = array_map(fn (array $reply): array => $this->decorateLike(
            $reply,
            'reply',
            $this->replyUrl($id, (int) $reply['id']),
        ), $page['items']);
        $replyQuery = [];
        if ($after !== null) {
            $replyQuery['after'] = $after;
        } elseif ($focus !== null) {
            $replyQuery['reply'] = $focus;
        }
        $topicWithQuery = static function (int $topicId, array $query): string {
            return '/club/t/' . $topicId . '/'
                . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        };
        $replyNextQuery = $replyQuery;
        $replyNextQuery['after'] = $page['next'];
        unset($replyNextQuery['reply']);
        $repostNextQuery = $replyQuery;
        $repostNextQuery['repost_after'] = $repostPage['next'];
        $repostStartUrl = $topicWithQuery($id, $replyQuery) . '#reposts';
        $canWrite = $this->viewer !== null && $this->writeEnabled;
        $this->render('topic', (string) $topic['title'], [
            'topic' => $topic,
            'replies' => $replies,
            'topicUrl' => $this->topicUrl($id),
            'nextUrl' => $page['next'] === null ? '' : $topicWithQuery($id, $replyNextQuery) . '#replies',
            'reposts' => $reposts,
            'repostUrl' => $this->repostEditorUrl($id),
            'repostNextUrl' => $repostPage['next'] === null ? '' : $topicWithQuery($id, $repostNextQuery) . '#reposts',
            'repostPageUrl' => $repostAfter === null ? '' : $repostStartUrl,
            'isLaterPage' => $after !== null || $focus !== null,
            'loginUrl' => $this->viewer === null && $this->writeEnabled ? sh_club_login_url($this->topicUrl($id)) : '',
            'csrf' => $canWrite ? sh_club_csrf((int) $this->viewer['id']) : '',
            'replyKey' => $canWrite ? ($draft['replyKey'] ?? bin2hex(random_bytes(16))) : '',
            'draft' => $draft,
            'notice' => $notice,
            'noticeReply' => $notice ? $focus : null,
            'error' => $error,
        ], $error?->getCode() ?? 200);
    }

    private function showRepostEditor(int $topicId, array $draft = [], ?ClubException $error = null): void
    {
        $topic = $this->visibleTopic($topicId);
        $this->render('repost-editor', '转发回复', [
            'topic' => $topic,
            'topicUrl' => $this->topicUrl($topicId),
            'action' => $this->topicRepostUrl($topicId),
            'csrf' => sh_club_csrf((int) $this->viewer['id']),
            'requestKey' => $draft['requestKey'] ?? bin2hex(random_bytes(16)),
            'body' => $draft['body'] ?? '',
            'error' => $error,
        ], $error?->getCode() ?? 200);
    }

    private function showRepostFromQuery(int $id): void
    {
        $after = isset($_GET['after']) ? $this->requireId($_GET['after'], '翻页位置') : null;
        $focus = isset($_GET['reply']) ? $this->requireId($_GET['reply'], '回复位置') : null;
        if ($after !== null && $focus !== null) {
            throw new ClubException('请选择一种回复定位方式。', 422);
        }
        $this->showRepost($id, $after, $focus);
    }

    private function showRepost(
        int $id,
        ?int $after = null,
        ?int $focus = null,
        array $draft = [],
        ?ClubException $error = null,
    ): void {
        $repost = $this->model->publicRepost($id) ?? throw new ClubException('这条转发不存在或已不可见。', 404);
        $sourceTopicId = (int) $repost['source_topic_id'];
        $sourceTopic = $this->decorateLike(
            $this->visibleTopic($sourceTopicId),
            'topic',
            $this->topicUrl($sourceTopicId),
        );
        $page = $this->model->repostReplies($id, $after, $focus);
        $replies = array_map(fn (array $reply): array => $this->decorateRepostReply($reply), $page['items']);
        $canWrite = $this->viewer !== null && $this->writeEnabled;
        $this->render('repost', '转发详情', [
            'repost' => $this->decorateRepost($repost),
            'topic' => $sourceTopic,
            'topicUrl' => $this->topicUrl((int) $sourceTopic['id']),
            'repostUrl' => $this->repostDetailUrl($id),
            'newRepostUrl' => $this->repostEditorUrl((int) $sourceTopic['id']),
            'replies' => $replies,
            'replyAction' => $this->repostReplyUrl($id),
            'nextUrl' => $page['next'] === null ? '' : $this->repostDetailUrl($id) . '?after=' . (int) $page['next'] . '#replies',
            'isLaterPage' => $after !== null || $focus !== null,
            'loginUrl' => !$canWrite && $this->writeEnabled ? sh_club_login_url($this->repostDetailUrl($id)) : '',
            'csrf' => $canWrite ? sh_club_csrf((int) $this->viewer['id']) : '',
            'replyKey' => $canWrite ? ($draft['replyKey'] ?? bin2hex(random_bytes(16))) : '',
            'draft' => $draft,
            'error' => $error,
        ], $error?->getCode() ?? 200);
    }

    private function saveRepost(int $memberId, ?int $topicId): void
    {
        $topicId ??= $this->requireId($_POST['topic_id'] ?? null, '原主题');
        try {
            $id = $this->model->createRepost($memberId, $topicId, $this->postText('body', '转发正文'), $this->postedRequestKey());
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $this->showRepostEditor($topicId, [
                'body' => $this->draftText($_POST['body'] ?? null, 1000),
                'requestKey' => $error->getCode() === 409
                    ? bin2hex(random_bytes(16))
                    : $this->requestKey($_POST['request_key'] ?? null),
            ], $error);
            return;
        }
        $this->redirect($this->repostDetailUrl($id));
    }

    private function saveRepostReply(int $memberId, int $id): void
    {
        try {
            $reply = $this->model->createRepostReply($memberId, $id, $this->postText('body', '评论回复'), $this->postedRequestKey());
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $this->showRepost($id, draft: [
                'newReply' => $this->draftText($_POST['body'] ?? null, 1000),
                'replyKey' => $error->getCode() === 409
                    ? bin2hex(random_bytes(16))
                    : $this->requestKey($_POST['request_key'] ?? null),
            ], error: $error);
            return;
        }
        $this->redirect($this->repostReplyUrl($id, $reply));
    }

    private function editRepost(int $memberId, int $id): void
    {
        try {
            $topicId = $this->model->editRepost($memberId, $id, $this->postedVersion(), $this->postText('body', '转发正文'));
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $repost = $this->visibleRepost($id);
            $this->requireOwner($repost);
            $this->showRepost($id, draft: [
                'repostEdit' => $id,
                'repostBody' => $this->draftText($_POST['body'] ?? null, 1000),
                'stale' => $error->getCode() === 409,
                'version' => $this->positiveId($_POST['version'] ?? null),
            ], error: $error);
            return;
        }
        $this->redirect($this->repostDetailUrl($id));
    }

    private function editRepostReply(int $memberId, int $id): void
    {
        try {
            $repostId = $this->model->editRepostReply($memberId, $id, $this->postedVersion(), $this->postText('body', '评论回复'));
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $reply = $this->visibleRepostReply($id);
            $this->requireOwner($reply);
            $this->showRepost($repostId = (int) $reply['repost_id'], focus: $id, draft: [
                'replyEdit' => $id,
                'replyBody' => $this->draftText($_POST['body'] ?? null, 1000),
                'stale' => $error->getCode() === 409,
                'version' => $this->positiveId($_POST['version'] ?? null),
            ], error: $error);
            return;
        }
        $this->redirect($this->repostReplyUrl($repostId, $id));
    }

    private function searchBooks(int $memberId): void
    {
        $query = $_GET['q'] ?? null;
        if (!is_string($query)) {
            throw new ClubException('请输入书名或作者名。', 422);
        }
        $books = array_map(fn (array $book): array => [
            'id' => (int) $book['id'],
            'title' => $this->legacyText((string) $book['title']),
            'author' => $this->legacyText((string) $book['author']),
            'cover_url' => sh_club_image_url((string) $book['ico']),
            'detail_url' => sh_club_book_url((int) $book['id'], (int) $book['scode']),
        ], $this->model->findBooks($memberId, $query));
        $this->json(array_values($books), 200);
    }

    private function showEditor(?array $topic, array $draft = [], ?ClubException $error = null): void
    {
        $editing = $topic !== null;
        $id = $editing ? (int) $topic['id'] : null;
        $this->render('editor', $editing ? '编辑帖子' : '写新帖', [
            'editing' => $editing,
            'action' => $editing ? $this->topicUrl($id) . 'edit/' : '/club/topics/',
            'backUrl' => $editing ? $this->topicUrl($id) : '/club/',
            'csrf' => sh_club_csrf((int) $this->viewer['id']),
            'type' => $draft['type'] ?? $topic['type'] ?? 'discussion',
            'title' => $draft['title'] ?? $topic['title'] ?? '',
            'body' => $draft['body'] ?? $topic['body'] ?? '',
            'images' => $topic['images'] ?? [],
            'books' => $draft['books'] ?? $topic['books'] ?? [],
            'shelfBooks' => $this->model->shelfBooks((int) ($this->viewer['ucode'] ?? 0)),
            'version' => $draft['version'] ?? $topic['version'] ?? null,
            'requestKey' => $editing ? '' : ($draft['requestKey'] ?? bin2hex(random_bytes(16))),
            'stale' => $editing && $error !== null && (
                $error->getCode() === 409 || ($draft['version'] ?? null) !== (int) $topic['version']
            ),
            'error' => $error,
        ], $error?->getCode() ?? 200);
    }

    private function saveTopic(int $memberId, ?int $id): void
    {
        $editing = $id !== null;
        $imagePaths = [];
        try {
            $type = $this->postText('type', '帖子类型');
            if (!isset(self::TYPES[$type])) {
                throw new ClubException('请选择有效的帖子类型。', 422);
            }
            $title = $this->postText('title', '标题');
            $body = $this->postText('body', '正文');
            $bookIds = $this->postedBooks();
            $imagePaths = $this->storeTopicImages($_FILES['images'] ?? null);
            if ($editing) {
                $this->model->editTopic($memberId, $id, $this->postedVersion(), $type, $title, $body, $bookIds, $imagePaths);
            } else {
                $id = $this->model->createTopic($memberId, $type, $title, $body, $bookIds, $this->postedRequestKey(), $imagePaths);
            }
            try {
                $savedImages = $this->model->storedTopicImagePaths((int) $id);
                $this->removeTopicImages(array_values(array_diff($imagePaths, $savedImages)));
            } catch (\Throwable $error) {
                // The write already committed; keep uploaded files if cleanup state is uncertain.
                error_log('[club] uploaded image cleanup deferred: ' . $error::class);
            }
        } catch (ClubException $error) {
            $this->removeTopicImages($imagePaths);
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $type = $_POST['type'] ?? null;
            $this->showEditor($editing ? $this->ownTopic($id) : null, [
                'type' => is_string($type) && isset(self::TYPES[$type]) ? $type : 'discussion',
                'title' => $this->draftText($_POST['title'] ?? null, 80),
                'body' => $this->draftText($_POST['body'] ?? null, 5000),
                'books' => $this->model->booksForSelection($this->draftBookIds()),
                'version' => $this->positiveId($_POST['version'] ?? null),
                'requestKey' => $this->requestKey($_POST['request_key'] ?? null),
            ], $error);
            return;
        } catch (\Throwable $error) {
            $this->removeTopicImages($imagePaths);
            throw $error;
        }
        $this->redirect($this->topicUrl($id));
    }

    private function saveReply(int $memberId, int $id): void
    {
        try {
            $reply = $this->model->createReply($memberId, $id, $this->postText('body', '回复'), $this->postedRequestKey());
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $this->showTopic($id, draft: [
                'newReply' => $this->draftText($_POST['body'] ?? null, 1000),
                'replyKey' => $this->requestKey($_POST['request_key'] ?? null),
            ], error: $error);
            return;
        }
        $this->redirect($this->replyUrl($id, $reply));
    }

    private function toggleLike(int $memberId): void
    {
        $targetType = $this->postText('target_type', '点赞对象类型');
        if (!in_array($targetType, ['topic', 'reply', 'repost', 'repost_reply'], true)) {
            throw new ClubException('请选择有效的点赞对象。', 422);
        }
        $targetId = $this->requireId($_POST['target_id'] ?? null, '点赞对象');
        $requestKey = $this->postedRequestKey();
        $target = $this->visibleContent($targetType, $targetId);
        $desired = $_POST['liked'] ?? null;
        if ($desired === null) {
            $result = $this->model->toggleLike($memberId, $targetType, $targetId, $requestKey);
        } else {
            if (!is_string($desired) || !in_array($desired, ['0', '1'], true)) {
                throw new ClubException('点赞状态无效，请刷新后重试。', 422);
            }
            $result = $this->model->setLike($memberId, $targetType, $targetId, $desired === '1', $requestKey);
        }
        $liked = (bool) ($result['liked'] ?? false);
        $this->json([
            'target_type' => (string) ($result['target_type'] ?? $targetType),
            'target_id' => (int) ($result['target_id'] ?? $targetId),
            'liked' => $liked,
            'count' => max(0, (int) ($result['count'] ?? 0)),
        ], 200);
    }

    private function showNotifications(int $memberId): void
    {
        $tab = $this->notificationTab($_GET['tab'] ?? null);
        $cursor = $this->notificationCursor($_GET['cursor'] ?? null);
        $page = $this->notificationPage($memberId, $tab, $cursor);
        $items = array_map(fn (array $item): array => $this->decorateNotification($item), $page['items']);
        $unread = $this->model->unreadNotificationCount($memberId);
        // The current model exposes one exact unread total. Category totals are
        // intentionally omitted until a grouped count contract is available.
        $counts = ['all' => $unread];
        $this->render('notifications', '消息中心', [
            'notifications' => $items,
            'notificationTab' => $tab,
            'notificationCounts' => $counts,
            'notificationUrls' => array_combine(
                ['all', 'likes', 'comments', 'follows'],
                array_map(
                    fn (string $value): string => $this->notificationUrl($value),
                    ['all', 'likes', 'comments', 'follows'],
                ),
            ),
            'notificationReadAction' => '/club/notifications/read/',
            'notificationCanRead' => $this->writeEnabled,
            'notificationUnreadCount' => $unread,
            'csrf' => sh_club_csrf($memberId),
            'startUrl' => $cursor === null ? '' : $this->notificationUrl($tab),
            'nextUrl' => $page['next'] === null ? '' : $this->notificationUrl($tab, $page['next']),
        ]);
    }

    private function readNotifications(int $memberId): void
    {
        $ids = $this->notificationIds($_POST['ids'] ?? ($_POST['id'] ?? null));
        $updated = $this->model->markNotificationsRead($memberId, $ids);
        $tab = $this->notificationTab($_POST['tab'] ?? null);
        if ($this->jsonPath('/club/notifications/read/')) {
            $this->json([
                'updated' => $updated,
                'unread_count' => $this->model->unreadNotificationCount($memberId),
            ], 200);
            return;
        }
        $this->redirect($this->notificationUrl($tab));
    }

    private function notificationPage(int $memberId, string $tab, ?array $cursor): array
    {
        $page = $this->model->notifications($memberId, $cursor, $tab);
        return [
            'items' => array_values(array_filter((array) ($page['items'] ?? []), 'is_array')),
            'next' => $this->notificationCursorValue($page['next'] ?? null),
        ];
    }

    private function decorateNotification(array $item): array
    {
        $item['id'] = (int) ($item['id'] ?? 0);
        $item['actor_id'] = (int) ($item['actor_id'] ?? $item['member_id'] ?? 0);
        $item['nickname'] = trim((string) ($item['nickname'] ?? $item['actor_nickname'] ?? '')) ?: '书友';
        $item['headpic'] = (string) ($item['headpic'] ?? $item['actor_headpic'] ?? '');
        $item['ucode'] = (int) ($item['ucode'] ?? $item['actor_ucode'] ?? 0);
        $item['type'] = (string) ($item['type'] ?? $item['notification_type'] ?? '');
        $item['target_type'] = (string) ($item['target_type'] ?? '');
        $item['target_id'] = (int) ($item['target_id'] ?? 0);
        $item['reference_type'] = (string) ($item['reference_type'] ?? '');
        $item['reference_id'] = (int) ($item['reference_id'] ?? 0);
        $item['is_read'] = isset($item['is_read'])
            ? (bool) $item['is_read']
            : (($item['read_at'] ?? null) !== null && (string) ($item['read_at'] ?? '') !== '');
        $item['action_text'] = match ($item['type']) {
            'like' => '赞了你的动态',
            'reply' => '评论了你的动态',
            'repost' => '转发了你的动态',
            'repost_reply' => '回复了你的转发',
            'follow' => '关注了你',
            default => '与你有新的互动',
        };
        $item['excerpt'] = trim((string) ($item['excerpt'] ?? $item['target_title'] ?? $item['title'] ?? $item['body'] ?? ''));
        $item['url'] = $this->notificationTargetUrl($item);
        return $item;
    }

    private function notificationTargetUrl(array $item): string
    {
        $targetType = (string) ($item['target_type'] ?? '');
        $targetId = (int) ($item['target_id'] ?? 0);
        $referenceType = (string) ($item['reference_type'] ?? '');
        $referenceId = (int) ($item['reference_id'] ?? 0);
        if ($targetId < 1) {
            return '/club/';
        }
        if ($targetType === 'topic') {
            $url = $this->topicUrl($targetId);
            return $referenceType === 'reply' && $referenceId > 0
                ? $this->replyUrl($targetId, $referenceId)
                : $url;
        }
        if ($targetType === 'reply') {
            if ($referenceType === 'topic' && $referenceId > 0) {
                return $this->replyUrl($referenceId, $targetId);
            }
            try {
                $reply = $this->visibleReply($targetId);
                return $this->replyUrl((int) $reply['topic_id'], $targetId);
            } catch (ClubException) {
                return '/club/';
            }
        }
        if ($targetType === 'repost') {
            $url = $this->repostDetailUrl($targetId);
            return $referenceType === 'repost_reply' && $referenceId > 0
                ? $this->repostReplyUrl($targetId, $referenceId)
                : $url;
        }
        if ($targetType === 'repost_reply') {
            if ($referenceType === 'repost' && $referenceId > 0) {
                return $this->repostReplyUrl($referenceId, $targetId);
            }
            try {
                $reply = $this->visibleRepostReply($targetId);
                return $this->repostReplyUrl((int) $reply['repost_id'], $targetId);
            } catch (ClubException) {
                return '/club/';
            }
        }
        return '/club/';
    }

    private function notificationTab(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'all';
        }
        if (!is_string($value) || !in_array($value, ['all', 'likes', 'comments', 'follows'], true)) {
            throw new ClubException('消息分类无效。', 422);
        }
        return $value;
    }

    private function notificationCursor(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match(
            '/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{6})?)~([1-9][0-9]{0,18})\z/',
            $value,
            $parts,
        ) || ($id = $this->positiveId($parts[2])) === null) {
            throw new ClubException('消息翻页位置无效，请从消息中心重新浏览。', 422);
        }
        return ['created_at' => $parts[1], 'id' => $id];
    }

    private function notificationCursorValue(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $date = $value['created_at'] ?? null;
        $rawId = $value['id'] ?? null;
        // Model cursors are typed integers; only request cursors arrive as strings.
        // Do not send a valid next page back as an empty URL merely because the
        // internal cursor has already been normalized by PDO/model code.
        $id = is_int($rawId) && $rawId > 0 ? $rawId : $this->positiveId($rawId);
        return is_string($date) && $id !== null ? ['created_at' => $date, 'id' => $id] : null;
    }

    private function notificationUrl(string $tab, ?array $cursor = null): string
    {
        $query = ['tab' => $tab];
        if ($cursor !== null) {
            $query['cursor'] = (string) ($cursor['created_at'] ?? '') . '~' . (int) ($cursor['id'] ?? 0);
        }
        return '/club/notifications/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function notificationIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_array($value)) {
            $value = [$value];
        }
        if (!array_is_list($value) || count($value) > 100) {
            throw new ClubException('已读消息编号格式无效。', 422);
        }
        $ids = [];
        foreach ($value as $id) {
            $parsed = $this->requireId($id, '消息编号');
            if (!in_array($parsed, $ids, true)) {
                $ids[] = $parsed;
            }
        }
        return $ids;
    }

    private function jsonPath(string $path): bool
    {
        if (in_array($path, ['/club/api/books', '/club/likes/'], true)) {
            return true;
        }
        return $path === '/club/notifications/read/'
            && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    private function editReply(int $memberId, int $id): void
    {
        try {
            $topic = $this->model->editReply($memberId, $id, $this->postedVersion(), $this->postText('body', '回复'));
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $reply = $this->visibleReply($id);
            $this->requireOwner($reply);
            $version = $this->positiveId($_POST['version'] ?? null);
            $this->showTopic((int) $reply['topic_id'], focus: $id, draft: [
                'replyEdit' => $id,
                'replyBody' => $this->draftText($_POST['body'] ?? null, 1000),
                'stale' => $error->getCode() === 409 || $version !== (int) $reply['version'],
                'version' => $version,
            ], error: $error);
            return;
        }
        $this->redirect($this->replyUrl($topic, $id));
    }

    private function deleteContent(int $memberId, string $type, int $id): void
    {
        try {
            $topic = $this->model->deleteContent($memberId, $type, $id, $this->postedVersion());
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $content = match ($type) {
                'topic' => $this->visibleTopic($id),
                'reply' => $this->visibleReply($id),
                'repost' => $this->visibleRepost($id),
                'repost_reply' => $this->visibleRepostReply($id),
                default => throw new ClubException('内容类型无效。', 422),
            };
            $this->requireOwner($content);
            if ($type === 'repost') {
                $this->showRepost($id, error: $error);
            } elseif ($type === 'repost_reply') {
                $this->showRepost((int) $content['repost_id'], focus: $id, error: $error);
            } else {
                $this->showTopic($type === 'topic' ? $id : (int) $content['topic_id'],
                    focus: $type === 'reply' ? $id : null, error: $error);
            }
            return;
        }
        $this->redirect(match ($type) {
            'topic' => '/club/',
            'reply' => $this->topicUrl($topic) . '#replies',
            'repost' => $this->topicUrl($topic) . '#reposts',
            'repost_reply' => $this->repostDetailUrl($topic) . '#replies',
            default => '/club/',
        });
    }

    private function report(int $memberId): void
    {
        $type = $this->postText('target_type', '举报对象类型');
        if ($type !== 'topic' && $type !== 'reply') {
            throw new ClubException('请选择有效的举报对象。', 422);
        }
        $id = $this->requireId($_POST['target_id'] ?? null, '举报对象');
        $target = $type === 'topic' ? $this->visibleTopic($id) : $this->visibleReply($id);
        $topic = $type === 'topic' ? $id : (int) $target['topic_id'];
        if ((int) $target['author_id'] === $memberId) {
            throw new ClubException('不能举报自己的内容。', 403);
        }

        try {
            $this->model->report($memberId, $type, $id, $this->postText('reason', '举报理由'),
                $this->postText('note', '举报说明', optional: true));
        } catch (ClubException $error) {
            if (!$this->recoverable($error)) {
                throw $error;
            }
            $reason = $_POST['reason'] ?? null;
            $this->showTopic($topic, focus: $type === 'reply' ? $id : null, draft: [
                'reportType' => $type,
                'reportId' => $id,
                'reportReason' => is_string($reason) && isset(ClubModel::REPORT_REASONS[$reason]) ? $reason : '',
                'reportNote' => $this->draftText($_POST['note'] ?? null, 200),
            ], error: $error);
            return;
        }
        // New and duplicate reports intentionally give the same acknowledgment.
        $this->redirect($type === 'topic'
            ? $this->topicUrl($topic) . '?reported=1#club-notice'
            : $this->replyUrl($topic, $id, true));
    }

    private function visibleTopic(int $id): array
    {
        return $this->model->topic($id) ?? throw new ClubException('这个帖子不存在或已不可见。', 404);
    }

    private function visibleReply(int $id): array
    {
        return $this->model->publicReply($id) ?? throw new ClubException('这条回复不存在或已不可见。', 404);
    }

    private function visibleRepost(int $id): array
    {
        return $this->model->publicRepost($id) ?? throw new ClubException('这条转发不存在或已不可见。', 404);
    }

    private function visibleRepostReply(int $id): array
    {
        return $this->model->publicRepostReply($id) ?? throw new ClubException('这条评论不存在或已不可见。', 404);
    }

    private function visibleContent(string $targetType, int $id): array
    {
        return match ($targetType) {
            'topic' => $this->visibleTopic($id),
            'reply' => $this->visibleReply($id),
            'repost' => $this->visibleRepost($id),
            'repost_reply' => $this->visibleRepostReply($id),
            default => throw new ClubException('内容类型无效。', 422),
        };
    }

    private function decorateLike(array $content, string $targetType, string $targetUrl): array
    {
        $id = (int) ($content['id'] ?? 0);
        if ($id < 1) {
            return $content;
        }
        $viewerId = $this->viewer === null ? null : (int) $this->viewer['id'];
        $summary = $this->model->likeSummary($targetType, $id, $viewerId);
        $content['like_count'] = max(0, (int) ($summary['count'] ?? 0));
        $content['liked'] = (bool) ($summary['liked'] ?? false);
        $content['likeUrl'] = $this->writeEnabled && $this->viewer !== null ? '/club/likes/' : '';
        $content['likeLoginUrl'] = $this->viewer === null && $this->writeEnabled
            ? sh_club_login_url($targetUrl)
            : '';
        $content['likeRequestKey'] = $this->viewer !== null && $this->writeEnabled ? bin2hex(random_bytes(16)) : '';
        $content['likeCsrf'] = $this->viewer !== null && $this->writeEnabled
            ? sh_club_csrf((int) $this->viewer['id'])
            : '';
        return $content;
    }

    private function decorateRepost(array $repost): array
    {
        $id = (int) $repost['id'];
        $repost['kind'] = 'repost';
        $repost['url'] = $this->repostDetailUrl($id);
        $repost = $this->decorateLike($repost, 'repost', $repost['url']);
        $repost['editUrl'] = '/club/reposts/' . $id . '/edit/';
        $repost['deleteUrl'] = '/club/reposts/' . $id . '/delete/';
        $repost['reportUrl'] = '';
        return $repost;
    }

    private function decorateRepostReply(array $reply): array
    {
        $id = (int) $reply['id'];
        $repostId = (int) $reply['repost_id'];
        $reply['anchor'] = 'reply-' . $id;
        $reply['url'] = $this->repostDetailUrl($repostId) . '?reply=' . $id . '#reply-' . $id;
        $reply = $this->decorateLike($reply, 'repost_reply', $reply['url']);
        $reply['editUrl'] = '/club/repost-replies/' . $id . '/edit/';
        $reply['deleteUrl'] = '/club/repost-replies/' . $id . '/delete/';
        $reply['reportUrl'] = '';
        return $reply;
    }

    private function ownTopic(int $id): array
    {
        $topic = $this->visibleTopic($id);
        $this->requireOwner($topic);
        return $topic;
    }

    private function requireOwner(array $content): void
    {
        if ((int) $content['author_id'] !== (int) ($this->viewer['id'] ?? 0)) {
            throw new ClubException('只能修改自己的内容。', 403);
        }
    }

    private function positiveId(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $value)) {
            return null;
        }
        $id = (int) $value;
        return (string) $id === $value ? $id : null;
    }

    private function requireId(mixed $value, string $label): int
    {
        return $this->positiveId($value) ?? throw new ClubException($label . '无效，请刷新页面后再试。', 422);
    }

    private function postedVersion(): int
    {
        return $this->requireId($_POST['version'] ?? null, '内容版本');
    }

    private function postText(string $name, string $label, bool $optional = false): string
    {
        $value = $_POST[$name] ?? ($optional ? '' : null);
        if (!is_string($value)) {
            throw new ClubException($label . '格式无效，请重新填写。', 422);
        }
        return $value;
    }

    private function requestKey(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) ? $value : null;
    }

    private function postedRequestKey(): string
    {
        return $this->requestKey($_POST['request_key'] ?? null)
            ?? throw new ClubException('提交编号无效，请重新提交。', 422);
    }

    private function postedBooks(): array
    {
        $ids = $_POST['book_ids'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 3) {
            throw new ClubException('关联作品格式不正确，最多可选三本。', 422);
        }
        return array_map(fn (mixed $id): int => $this->requireId($id, '关联作品'), $ids);
    }

    private function storeTopicImages(mixed $files): array
    {
        if ($files === null) {
            return [];
        }
        if (!is_array($files)) {
            throw new ClubException('图片上传数据无效，请重新选择。', 422);
        }
        $names = $files['name'] ?? null;
        $temps = $files['tmp_name'] ?? null;
        $errors = $files['error'] ?? null;
        $sizes = $files['size'] ?? null;
        if (!is_array($names) || !is_array($temps) || !is_array($errors) || !is_array($sizes)
            || array_keys($names) !== array_keys($temps) || array_keys($names) !== array_keys($errors)
            || array_keys($names) !== array_keys($sizes) || count($names) > 9) {
            throw new ClubException('每条帖子最多上传 9 张图片，请重新选择。', 422);
        }

        $stored = [];
        $totalBytes = 0;
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        try {
            foreach ($names as $index => $_name) {
                $error = $errors[$index] ?? UPLOAD_ERR_NO_FILE;
                if ($error === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($error !== UPLOAD_ERR_OK) {
                    throw new ClubException('图片上传失败，请检查单张 5MB 的大小限制后重试。', 422);
                }
                $tmp = $temps[$index] ?? null;
                $size = $sizes[$index] ?? null;
                if (!is_string($tmp) || !is_uploaded_file($tmp) || !is_int($size) || $size < 1 || $size > 5 * 1024 * 1024) {
                    throw new ClubException('图片无效或超过单张 5MB 限制。', 422);
                }
                $totalBytes += $size;
                if ($totalBytes > 30 * 1024 * 1024) {
                    throw new ClubException('本次图片总大小不能超过 30MB。', 422);
                }
                $image = @getimagesize($tmp);
                $mime = is_array($image) ? (string) ($image['mime'] ?? '') : '';
                if (function_exists('finfo_open')) {
                    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                    if ($finfo !== false) {
                        $detectedMime = @finfo_file($finfo, $tmp);
                        finfo_close($finfo);
                        if (is_string($detectedMime) && $detectedMime !== '') {
                            $mime = $detectedMime;
                        }
                    }
                }
                if (!is_array($image) || !isset($types[$mime]) || ($image['mime'] ?? null) !== $mime
                    || (int) ($image[0] ?? 0) < 1 || (int) ($image[1] ?? 0) < 1
                    || (int) $image[0] > 12000 || (int) $image[1] > 12000
                    || (int) $image[0] * (int) $image[1] > 60000000) {
                    throw new ClubException('仅支持有效的 JPG、PNG、WebP 或 GIF 图片。', 422);
                }

                $month = date('Ym');
                $directory = rtrim(ROOT_PATH, '/') . '/uploads/club/' . $month;
                if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new ClubException('图片存储暂不可用，请稍后重试。', 503);
                }
                $relative = 'uploads/club/' . $month . '/' . bin2hex(random_bytes(16)) . '.' . $types[$mime];
                if (!@move_uploaded_file($tmp, rtrim(ROOT_PATH, '/') . '/' . $relative)) {
                    throw new ClubException('图片保存失败，请稍后重试。', 503);
                }
                @chmod(rtrim(ROOT_PATH, '/') . '/' . $relative, 0644);
                $stored[] = $relative;
            }
            return $stored;
        } catch (\Throwable $error) {
            $this->removeTopicImages($stored);
            throw $error;
        }
    }

    private function removeTopicImages(array $paths): void
    {
        foreach ($paths as $path) {
            if (!is_string($path) || preg_match('~\Auploads/club/[0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z~D', $path) !== 1) {
                continue;
            }
            $absolute = rtrim(ROOT_PATH, '/') . '/' . $path;
            if (is_file($absolute)) {
                @unlink($absolute);
            }
        }
    }

    private function draftBookIds(): array
    {
        $raw = $_POST['book_ids'] ?? [];
        $ids = [];
        if (is_array($raw)) {
            foreach (array_slice($raw, 0, 12) as $id) {
                $book = $this->positiveId($id);
                if ($book !== null && !in_array($book, $ids, true)) {
                    $ids[] = $book;
                    if (count($ids) === 3) {
                        break;
                    }
                }
            }
        }
        return $ids;
    }

    private function draftText(mixed $raw, int $max): string
    {
        // Preserve ordinary validation failures without echoing an unbounded request body.
        return is_string($raw) && strlen($raw) <= $max * 4 + 1024 && mb_check_encoding($raw, 'UTF-8') ? $raw : '';
    }

    private function recoverable(ClubException $error): bool
    {
        return in_array($error->getCode(), [409, 422, 429], true);
    }

    private function legacyText(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function listUrl(?string $type = null, ?array $cursor = null, ?int $bookId = null): string
    {
        $query = [];
        if ($type !== null) {
            $query['type'] = $type;
        }
        if ($cursor !== null) {
            $query['cursor'] = (int) ($cursor['is_pinned'] ?? 0) . '~' . $cursor['created_at'] . '~' . (int) $cursor['id'];
        }
        $path = $bookId === null ? '/club/' : '/club/book/' . $bookId . '/';
        return $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    private function topicUrl(int $id): string
    {
        return '/club/t/' . $id . '/';
    }

    private function topicRepostUrl(int $id): string
    {
        return '/club/t/' . $id . '/reposts/';
    }

    private function repostEditorUrl(int $topicId): string
    {
        if (!$this->writeEnabled) {
            return '';
        }
        if ($this->viewer === null) {
            return sh_club_login_url('/club/t/' . $topicId . '/repost/');
        }
        return '/club/t/' . $topicId . '/repost/';
    }

    private function repostDetailUrl(int $id): string
    {
        return '/club/reposts/' . $id . '/';
    }

    private function repostReplyUrl(int $repostId, ?int $replyId = null): string
    {
        $url = $this->repostDetailUrl($repostId);
        if ($replyId === null) {
            return $url . 'replies/';
        }
        return $url . '?reply=' . $replyId . '#reply-' . $replyId;
    }

    private function replyUrl(int $topic, int $reply, bool $reported = false): string
    {
        return $this->topicUrl($topic) . '?reply=' . $reply . ($reported ? '&reported=1' : '') . '#reply-' . $reply;
    }

    private function headers(): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; frame-src 'self'; "
            . "img-src 'self' https:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    }

    private function redirect(string $location, int $status = 303): void
    {
        $this->headers();
        header('Location: ' . $location, true, $status);
    }

    private function json(array $data, int $status): void
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $this->headers();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo $body;
    }

    private function fail(int $status, string $message, bool $json, ?string $loginPath = null): void
    {
        if (!in_array($status, [400, 401, 403, 404, 405, 409, 422, 429, 503], true)) {
            $status = 500;
            $message = '暂时无法完成请求，请稍后再试。';
        }
        if ($json) {
            $this->json(['error' => $message], $status);
            return;
        }
        $this->render('error', '暂未完成', [
            'status' => $status,
            'message' => $message,
            'loginUrl' => $loginPath === null ? '' : sh_club_login_url($loginPath),
        ], $status);
    }

    private function render(string $view, string $pageTitle, array $data, int $status = 200): void
    {
        $this->headers();
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $viewer = $this->viewer;
        $clubVisible = $this->clubVisible;
        $writeEnabled = $this->writeEnabled;
        $canWrite = $viewer !== null && $writeEnabled;
        $data['notificationCenterUrl'] = $viewer === null
            ? sh_club_login_url('/club/notifications/')
            : '/club/notifications/';
        if (!array_key_exists('notificationUnreadCount', $data)) {
            $data['notificationUnreadCount'] = 0;
            if ($viewer !== null && $this->modelReady && $this->model !== null) {
                try {
                    $data['notificationUnreadCount'] = $this->model->unreadNotificationCount((int) $viewer['id']);
                } catch (\Throwable $error) {
                    error_log('[club] notification count unavailable: ' . $error::class);
                }
            }
        }
        ob_start();
        try {
            require ROOT_PATH . '/template/tpl/html/club/layout.php';
            $page = ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }
        echo $page;
    }
}
