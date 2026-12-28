<?php
declare(strict_types=1);

namespace app\home\model;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

require_once dirname(__DIR__, 3) . '/include/public-profile.fun.php';
require_once dirname(__DIR__, 3) . '/include/editorial-access.php';

/** 书友圈读写规则；调用方先校验可信会话、开关、角色权限和 CSRF。 */
final class ClubModel
{
    public const array REPORT_REASONS = [
        'spam' => '广告',
        'abuse' => '骚扰',
        'inappropriate' => '不当内容',
        'spoiler' => '剧透',
        'other' => '其他',
    ];

    private const array CONTENT_STATUSES = ['visible', 'hidden', 'deleted'];
    private const array REPORT_STATUSES = ['open', 'resolved', 'dismissed'];
    private const array LIKE_STATUSES = ['active', 'removed'];
    private const array NOTIFICATION_TYPES = ['like', 'reply', 'repost', 'repost_reply'];
    private const array NOTIFICATION_CATEGORIES = [
        'likes' => ['like'],
        // The message center presents reposts alongside comments in its comments tab.
        'comments' => ['reply', 'repost', 'repost_reply'],
        'reposts' => ['repost'],
    ];
    private const array RATE_SECONDS = [
        'topic' => 30,
        'reply' => 10,
        'repost' => 30,
        'repost_reply' => 10,
        'like' => 1,
        'report' => 30,
        'books' => 2,
    ];
    private const int UINT32_MAX = 4294967295;
    private const int TOPIC_PAGE_SIZE = 20;
    private const int REPLY_PAGE_SIZE = 30;
    private const int NOTIFICATION_PAGE_SIZE = 20;
    private const int MODERATION_PAGE_SIZE = 20;
    private const string MODERATION_LEVEL = '/admin/ClubModeration/index';

    private const string TOPIC_FIELDS = 't.id,t.author_id,t.type,t.title,t.body,t.status,t.is_pinned,t.is_featured,t.version,'
        . 't.request_key,t.created_at,t.updated_at';
    private const string REPLY_FIELDS = 'r.id,r.topic_id,r.author_id,r.body,r.status,r.version,'
        . 'r.request_key,r.created_at,r.updated_at';
    private const string REPOST_FIELDS = 'p.id,p.author_id,p.source_topic_id,p.body,p.status,p.version,'
        . 'p.request_key,p.created_at,p.updated_at';
    private const string REPOST_REPLY_FIELDS = 'q.id,q.repost_id,q.author_id,q.body,q.status,q.version,'
        . 'q.request_key,q.created_at,q.updated_at';
    private const string REPORT_ROWS = <<<'SQL'
        SELECT q.id,q.reporter_id,q.target_type,q.target_id,q.target_version,q.reason,q.note,q.status,
               q.created_at,q.resolved_at,COALESCE(t.status,r.status) AS target_status,
               COALESCE(t.version,r.version) AS current_version,COALESCE(t.id,r.topic_id) AS topic_id,
               COALESCE(t.title,p.title) AS target_title,COALESCE(t.status,p.status) AS topic_status
        FROM ay_club_report q
        LEFT JOIN ay_club_topic t ON q.target_type='topic' AND t.id=q.target_id
        LEFT JOIN ay_club_reply r ON q.target_type='reply' AND r.id=q.target_id
        LEFT JOIN ay_club_topic p ON p.id=r.topic_id
        SQL;
    private const string REPLY_MODERATION_ROWS = 'SELECT ' . self::REPLY_FIELDS
        . ',t.title AS topic_title,t.status AS topic_status FROM ay_club_reply r'
        . ' LEFT JOIN ay_club_topic t ON t.id=r.topic_id';
    private const string REGISTERED_MEMBER = " AND CAST(autologin AS BINARY) IN ('', '0')";

    public function __construct(private readonly PDO $db)
    {
    }

    private ?Closure $auditObserver = null;
    private array $auditEvents = [];

    public function setAuditObserver(?Closure $observer): void
    {
        $this->auditObserver = $observer;
    }

    public function ready(): bool
    {
        try {
            // Validate the privacy projection's member columns without reading any rows.
            $this->run('SELECT ' . self::publicAuthorFields() . ' FROM ay_club_topic,ay_club_reply,'
                . 'ay_club_topic_book,ay_club_topic_image,ay_club_report,'
                . 'ay_club_moderation_log,ay_club_rate_limit,ay_club_repost,ay_club_repost_reply,'
                . 'ay_club_like,ay_club_like_request,ay_club_notification,ay_member m LIMIT 0');
            return true;
        } catch (ClubException) {
            return false;
        }
    }

    /** Alias used by health checks that distinguish schema readiness from page readiness. */
    public function schemaReady(): bool
    {
        return $this->ready();
    }

    public function member(int $id, int $ucode): ?array
    {
        if ($id < 1 || $ucode < 1) {
            return null;
        }
        $row = $this->one('SELECT id,ucode FROM ay_member WHERE id=? AND ucode=? AND status=1'
            . self::REGISTERED_MEMBER, [$id, (string) $ucode]);
        return $row === null ? null : self::integers($row, ['id', 'ucode']);
    }

    public function adminActive(int $id, int $ucode): bool
    {
        return $id > 0 && $ucode > 0 && $this->one(
            'SELECT id FROM ay_user WHERE id=? AND ucode=? AND status=1',
            [$id, (string) $ucode],
        ) !== null;
    }

    public function adminHasModerationPermission(int $id, int $ucode): bool
    {
        if (\ShanEditorialAccess::isFounder((string)$id, (string)$ucode)) {
            return $this->adminActive($id, $ucode);
        }
        if ($id <= 1 || $ucode < 1 || $ucode === 10001) {
            return false;
        }
        // Match the current admin role relation on the primary, not session levels or a read replica.
        return $this->one(
            'SELECT 1 FROM ay_user u'
            . ' JOIN ay_user_role ur ON ur.ucode=u.ucode JOIN ay_role r ON r.rcode=ur.rcode'
            . ' LEFT JOIN ay_role_level l ON l.rcode=r.rcode'
            . ' WHERE u.id=? AND u.ucode=? AND u.status=1'
            . ' AND ((BINARY ur.rcode=? AND BINARY r.rcode=?) OR (l.level=? AND BINARY l.level=?)) LIMIT 1',
            [$id, (string) $ucode, \ShanEditorialAccess::CHIEF_ROLE, \ShanEditorialAccess::CHIEF_ROLE,
                self::MODERATION_LEVEL, self::MODERATION_LEVEL],
        ) !== null;
    }

    public function topics(?string $type, ?array $cursor, ?int $bookId = null): array
    {
        $sql = 'SELECT ' . self::TOPIC_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_topic t'
            . " LEFT JOIN ay_member m ON m.id=t.author_id AND m.status=1 WHERE t.status='visible'";
        $params = [];
        if ($type !== null) {
            self::assertTopicType($type);
            $sql .= ' AND t.type=?';
            $params[] = $type;
        }
        if ($bookId !== null) {
            self::assertPositive($bookId, '作品编号');
            $sql .= ' AND EXISTS (SELECT 1 FROM ay_club_topic_book bt WHERE bt.topic_id=t.id AND bt.book_id=?)';
            $params[] = $bookId;
        }
        if ($cursor !== null) {
            $date = $cursor['created_at'] ?? null;
            $id = $cursor['id'] ?? null;
            if (!is_int($id) || $id < 1 || !is_string($date) || !self::validCursorDate($date)) {
                throw new ClubException('翻页参数无效。', 422);
            }
            $pinned = $cursor['is_pinned'] ?? 0;
            if (!is_int($pinned) || !in_array($pinned, [0, 1], true)) {
                throw new ClubException('翻页参数无效。', 422);
            }
            $sql .= ' AND (t.is_pinned<? OR (t.is_pinned=? AND (t.created_at<? OR (t.created_at=? AND t.id<?))))';
            array_push($params, $pinned, $pinned, $date, $date, $id);
        }
        $params[] = self::TOPIC_PAGE_SIZE + 1;
        $items = $this->all($sql . ' ORDER BY t.is_pinned DESC,t.created_at DESC,t.id DESC LIMIT ?', $params);
        $next = null;
        if (count($items) > self::TOPIC_PAGE_SIZE) {
            array_pop($items);
            $last = $items[array_key_last($items)];
            $next = [
                'is_pinned' => (int) $last['is_pinned'],
                'created_at' => (string) $last['created_at'],
                'id' => (int) $last['id'],
            ];
        }
        $books = $this->topicBooks(array_map('intval', array_column($items, 'id')));
        $images = $this->topicImages(array_map('intval', array_column($items, 'id')));
        foreach ($items as &$item) {
            $item = self::publicAuthor($item);
            $item['books'] = $books[$item['id']] ?? [];
            $item['images'] = $images[$item['id']] ?? [];
        }
        unset($item);
        return ['items' => $items, 'next' => $next];
    }

    public function topic(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $row = $this->one(
            'SELECT ' . self::TOPIC_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_topic t'
            . " LEFT JOIN ay_member m ON m.id=t.author_id AND m.status=1 WHERE t.id=? AND t.status='visible'",
            [$id],
        );
        if ($row === null) {
            return null;
        }
        $topic = self::publicAuthor($row);
        $topic['books'] = $this->topicBooks([$id])[$id] ?? [];
        $topic['images'] = $this->topicImages([$id])[$id] ?? [];
        return $topic;
    }

    /** Return persisted image paths even when moderation has hidden the topic. */
    public function storedTopicImagePaths(int $topicId): array
    {
        self::assertPositive($topicId, '主题编号');
        return array_map(
            static fn (array $row): string => (string) $row['image_path'],
            $this->all('SELECT image_path FROM ay_club_topic_image WHERE topic_id=? ORDER BY position', [$topicId]),
        );
    }

    public function visibleTopicImagePath(string $imagePath): ?string
    {
        if (preg_match('~\Auploads/club/[0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z~D', $imagePath) !== 1) {
            return null;
        }
        $row = $this->one("SELECT i.image_path FROM ay_club_topic_image i JOIN ay_club_topic t ON t.id=i.topic_id"
            . " WHERE i.image_path=? AND t.status='visible' LIMIT 1", [$imagePath]);
        return $row === null ? null : (string) $row['image_path'];
    }

    /** @return array{items: array, total: int, page: int} */
    public function memberTopics(int $memberId, int $page = 1): array
    {
        self::assertPositive($memberId, '会员编号');
        $total = (int) ($this->one("SELECT COUNT(*) AS total FROM ay_club_topic WHERE author_id=? AND status='visible'", [$memberId])['total'] ?? 0);
        $page = min(max(1, $page), max(1, (int) ceil($total / 10)));
        $offset = ($page - 1) * 10;
        $items = $this->all('SELECT ' . self::TOPIC_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_topic t'
            . " LEFT JOIN ay_member m ON m.id=t.author_id AND m.status=1 WHERE t.author_id=? AND t.status='visible'"
            . ' ORDER BY t.created_at DESC,t.id DESC LIMIT ? OFFSET ?', [$memberId, 10, $offset]);
        $images = $this->topicImages(array_map('intval', array_column($items, 'id')));
        foreach ($items as &$item) {
            $item = self::publicAuthor($item);
            $item['images'] = $images[$item['id']] ?? [];
        }
        unset($item);
        return ['items' => $items, 'total' => $total, 'page' => $page];
    }

    public function publicBookTitle(int $bookId): ?string
    {
        self::assertPositive($bookId, '作品编号');
        $row = $this->one('SELECT title FROM ay_content WHERE id=? AND status=1 LIMIT 1', [$bookId]);
        return $row === null ? null : trim((string) $row['title']);
    }

    public function publicBookTopicCount(int $bookId, ?string $type = 'discussion'): int
    {
        self::assertPositive($bookId, '作品编号');
        if ($type !== null) {
            self::assertTopicType($type);
        }
        $sql = "SELECT COUNT(*) AS total FROM ay_club_topic t WHERE t.status='visible'"
            . ' AND EXISTS (SELECT 1 FROM ay_club_topic_book bt WHERE bt.topic_id=t.id AND bt.book_id=?)';
        $params = [$bookId];
        if ($type !== null) {
            $sql .= ' AND t.type=?';
            $params[] = $type;
        }
        return (int) ($this->one($sql, $params)['total'] ?? 0);
    }

    public function publicReply(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $row = $this->one(self::publicRepliesSql() . ' AND r.id=?', [$id]);
        return $row === null ? null : self::publicAuthor($row);
    }

    public function replies(int $topicId, ?int $after, ?int $focus): array
    {
        self::assertPositive($topicId, '主题编号');
        if (($after !== null && $after < 1) || ($focus !== null && $focus < 1)
            || ($after !== null && $focus !== null)) {
            throw new ClubException('回复定位或翻页参数无效。', 422);
        }
        $sql = self::publicRepliesSql() . ' AND r.topic_id=?';
        $params = [$topicId];
        if ($focus !== null) {
            $sql .= ' AND r.id>=?';
            $params[] = $focus;
        } elseif ($after !== null) {
            $sql .= ' AND r.id>?';
            $params[] = $after;
        }
        $params[] = self::REPLY_PAGE_SIZE + 1;
        $items = $this->all($sql . ' ORDER BY r.id ASC LIMIT ?', $params);
        if ($focus !== null && (int) ($items[0]['id'] ?? 0) !== $focus) {
            throw new ClubException('该回复不存在或不可查看。', 404);
        }
        if ($items === [] && $this->one("SELECT id FROM ay_club_topic WHERE id=? AND status='visible'", [$topicId]) === null) {
            throw self::notFound();
        }
        $next = null;
        if (count($items) > self::REPLY_PAGE_SIZE) {
            array_pop($items);
            $next = (int) $items[array_key_last($items)]['id'];
        }
        return ['items' => array_map(self::publicAuthor(...), $items), 'next' => $next];
    }

    /** Public reposts of a visible topic, ordered by id for stable pagination. */
    public function reposts(int $topicId, ?int $after, ?int $focus): array
    {
        self::assertPositive($topicId, '主题编号');
        if (($after !== null && $after < 1) || ($focus !== null && $focus < 1)
            || ($after !== null && $focus !== null)) {
            throw new ClubException('转发定位或翻页参数无效。', 422);
        }
        $sql = self::publicRepostsSql() . ' AND p.source_topic_id=?';
        $params = [$topicId];
        if ($focus !== null) {
            $sql .= ' AND p.id>=?';
            $params[] = $focus;
        } elseif ($after !== null) {
            $sql .= ' AND p.id>?';
            $params[] = $after;
        }
        $params[] = self::REPLY_PAGE_SIZE + 1;
        $items = $this->all($sql . ' ORDER BY p.id ASC LIMIT ?', $params);
        if ($focus !== null && (int) ($items[0]['id'] ?? 0) !== $focus) {
            throw new ClubException('该转发不存在或不可查看。', 404);
        }
        if ($items === [] && $this->one("SELECT id FROM ay_club_topic WHERE id=? AND status='visible'", [$topicId]) === null) {
            throw self::notFound();
        }
        $next = null;
        if (count($items) > self::REPLY_PAGE_SIZE) {
            array_pop($items);
            $next = (int) $items[array_key_last($items)]['id'];
        }
        return ['items' => array_map(self::publicAuthor(...), $items), 'next' => $next];
    }

    public function publicRepost(int $id): ?array
    {
        self::assertPositive($id, '转发编号');
        $row = $this->one(self::publicRepostsSql() . ' AND p.id=?', [$id]);
        return $row === null ? null : self::publicAuthor($row);
    }

    /** Public replies to a visible repost whose source topic is visible. */
    public function repostReplies(int $repostId, ?int $after, ?int $focus): array
    {
        self::assertPositive($repostId, '转发编号');
        if (($after !== null && $after < 1) || ($focus !== null && $focus < 1)
            || ($after !== null && $focus !== null)) {
            throw new ClubException('转发回复定位或翻页参数无效。', 422);
        }
        $sql = self::publicRepostRepliesSql() . ' AND q.repost_id=?';
        $params = [$repostId];
        if ($focus !== null) {
            $sql .= ' AND q.id>=?';
            $params[] = $focus;
        } elseif ($after !== null) {
            $sql .= ' AND q.id>?';
            $params[] = $after;
        }
        $params[] = self::REPLY_PAGE_SIZE + 1;
        $items = $this->all($sql . ' ORDER BY q.id ASC LIMIT ?', $params);
        if ($focus !== null && (int) ($items[0]['id'] ?? 0) !== $focus) {
            throw new ClubException('该转发回复不存在或不可查看。', 404);
        }
        if ($items === [] && $this->one(self::publicRepostsSql() . ' AND p.id=?', [$repostId]) === null) {
            throw self::notFound();
        }
        $next = null;
        if (count($items) > self::REPLY_PAGE_SIZE) {
            array_pop($items);
            $next = (int) $items[array_key_last($items)]['id'];
        }
        return ['items' => array_map(self::publicAuthor(...), $items), 'next' => $next];
    }

    public function publicRepostReply(int $id): ?array
    {
        self::assertPositive($id, '转发回复编号');
        $row = $this->one(self::publicRepostRepliesSql() . ' AND q.id=?', [$id]);
        return $row === null ? null : self::publicAuthor($row);
    }

    public function booksForSelection(array $bookIds): array
    {
        return $this->selectedBooks(self::bookIds($bookIds), false);
    }

    public function findBooks(int $memberId, string $keyword): array
    {
        $keyword = self::text($keyword, 30, '搜索关键词');
        $variants = array_unique([$keyword, htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8')]);
        return $this->transaction(function () use ($memberId, $variants): array {
            $this->lockRate($memberId, 'books');
            $this->requireActive($memberId);
            $this->checkRate($memberId, 'books');
            $conditions = [];
            $params = [];
            foreach ($variants as $variant) {
                // 部分旧书名、作者以 HTML 实体存储；均按字面匹配通配符。
                $like = '%' . strtr($variant, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $conditions[] = "title LIKE ? ESCAPE '!' OR author LIKE ? ESCAPE '!'";
                array_push($params, $like, $like);
            }
            $rows = $this->all('SELECT id,title,author,ico,scode FROM ay_content WHERE status=1 AND ('
                . implode(' OR ', $conditions) . ') ORDER BY id DESC LIMIT 10', $params);
            $this->advanceRate($memberId, 'books');
            return array_map(static function (array $row): array {
                $book = self::book((int) $row['id'], $row);
                unset($book['available']);
                return $book;
            }, $rows);
        });
    }

    /** Return the current member's visible shelf entries, newest first. */
    public function shelfBooks(int $ucode): array
    {
        if ($ucode < 1 || $ucode > self::UINT32_MAX) {
            return [];
        }
        $rows = $this->all(
            'SELECT c.id,c.title,c.author,c.ico,c.scode'
            . ' FROM (SELECT id,MAX(create_time) AS shelved_at FROM ay_member_stow WHERE uid=? GROUP BY id) s'
            . ' JOIN ay_content c ON c.id=s.id AND c.status=1'
            . ' ORDER BY s.shelved_at DESC,s.id DESC LIMIT 30',
            [(string) $ucode],
        );
        return array_map(static fn (array $row): array => self::book((int) $row['id'], $row), $rows);
    }

    public function createTopic(
        int $memberId,
        string $type,
        string $title,
        string $body,
        array $bookIds,
        string $requestKey,
        array $imagePaths = [],
    ): int {
        [$title, $body, $bookIds] = self::topicInput($type, $title, $body, $bookIds);
        $imagePaths = self::normalizeTopicImagePaths($imagePaths);
        self::assertRequestKey($requestKey);
        return $this->transaction(function () use ($memberId, $type, $title, $body, $bookIds, $requestKey, $imagePaths): int {
            $this->lockRate($memberId, 'topic');
            $actor = $this->requireActive($memberId);
            // 同一会员和动作由限频行串行化；不对不存在的去重键加间隙锁。
            $previous = $this->one('SELECT id FROM ay_club_topic WHERE author_id=? AND request_key=?', [$memberId, $requestKey]);
            if ($previous !== null) {
                $id = (int) $previous['id'];
                $topic = $this->lockTopic($id);
                self::requireVisible($topic, $topic);
                return $id;
            }
            $this->checkRate($memberId, 'topic');
            $this->validateAvailableBooks($bookIds);
            $this->run("INSERT INTO ay_club_topic (author_id,type,title,body,status,version,request_key,created_at,updated_at)"
                . " VALUES (?,?,?,?,'visible',1,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                [$memberId, $type, $title, $body, $requestKey]);
            $id = $this->insertedId();
            $this->replaceBooks($id, $bookIds, false);
            $this->appendTopicImages($id, $imagePaths);
            $this->advanceRate($memberId, 'topic');
            $this->queueAudit($actor, 'created', 'topic', $id, [], ['status' => 'visible', 'version' => 1], ['topic_id' => $id]);
            return $id;
        });
    }

    public function editTopic(
        int $memberId,
        int $topicId,
        int $version,
        string $type,
        string $title,
        string $body,
        array $bookIds,
        array $imagePaths = [],
    ): void {
        self::assertPositive($topicId, '主题编号');
        self::assertPositive($version, '内容版本');
        [$title, $body, $bookIds] = self::topicInput($type, $title, $body, $bookIds);
        $imagePaths = self::normalizeTopicImagePaths($imagePaths);
        $this->transaction(function () use ($memberId, $topicId, $version, $type, $title, $body, $bookIds, $imagePaths): void {
            $actor = $this->requireActive($memberId);
            $topic = $this->lockTopic($topicId);
            self::requireVisible($topic, $topic);
            self::requireOwner($topic, $memberId, $version);
            $this->validateAvailableBooks($bookIds);
            $this->run('UPDATE ay_club_topic SET type=?,title=?,body=?,version=version+1,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                [$type, $title, $body, $topicId]);
            $this->replaceBooks($topicId, $bookIds, true);
            $this->appendTopicImages($topicId, $imagePaths);
            $before = self::auditSnapshot($topic);
            $this->queueAudit($actor, 'updated', 'topic', $topicId, $before, array_replace($before, ['version' => $version + 1]), ['topic_id' => $topicId]);
        });
    }

    public function createReply(int $memberId, int $topicId, string $body, string $requestKey): int
    {
        self::assertPositive($topicId, '主题编号');
        self::assertRequestKey($requestKey);
        $body = self::text($body, 1000, '回复正文', multiline: true);
        return $this->transaction(function () use ($memberId, $topicId, $body, $requestKey): int {
            $this->lockRate($memberId, 'reply');
            $actor = $this->requireActive($memberId);
            $topic = $this->lockTopic($topicId);
            self::requireVisible($topic, $topic);
            $previous = $this->one('SELECT id,topic_id FROM ay_club_reply WHERE author_id=? AND request_key=?', [$memberId, $requestKey]);
            if ($previous !== null) {
                if ((int) $previous['topic_id'] !== $topicId) {
                    throw new ClubException('该回复表单已提交，请刷新后重试。', 409);
                }
                $reply = $this->lockReply((int) $previous['id'], $topicId);
                self::requireVisible($topic, $reply);
                return (int) $reply['id'];
            }
            $this->checkRate($memberId, 'reply');
            $this->run("INSERT INTO ay_club_reply (topic_id,author_id,body,status,version,request_key,created_at,updated_at)"
                . " VALUES (?,?,?,'visible',1,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                [$topicId, $memberId, $body, $requestKey]);
            $id = $this->insertedId();
            $this->writeNotification(
                $memberId,
                (int) $topic['author_id'],
                'reply',
                'reply',
                $id,
                'topic',
                $topicId,
            );
            $this->advanceRate($memberId, 'reply');
            $this->queueAudit($actor, 'created', 'reply', $id, [], ['status' => 'visible', 'version' => 1], ['topic_id' => $topicId]);
            return $id;
        });
    }

    public function createRepost(int $memberId, int $topicId, string $body, string $requestKey): int
    {
        self::assertPositive($topicId, '主题编号');
        self::assertRequestKey($requestKey);
        $body = self::text($body, 1000, '转发正文', multiline: true);
        return $this->transaction(function () use ($memberId, $topicId, $body, $requestKey): int {
            $this->lockRate($memberId, 'repost');
            $actor = $this->requireActive($memberId);
            $topic = $this->lockTopic($topicId);
            self::requireVisible($topic, $topic);
            $previous = $this->one('SELECT id,source_topic_id FROM ay_club_repost WHERE author_id=? AND request_key=?',
                [$memberId, $requestKey]);
            if ($previous !== null) {
                if ((int) $previous['source_topic_id'] !== $topicId) {
                    throw new ClubException('该转发表单已提交，请刷新后重试。', 409);
                }
                $repost = $this->lockRepost((int) $previous['id'], $topicId);
                self::requireVisible($topic, $repost);
                return (int) $repost['id'];
            }
            $this->checkRate($memberId, 'repost');
            $this->run("INSERT INTO ay_club_repost (author_id,source_topic_id,body,status,version,request_key,created_at,updated_at)"
                . " VALUES (?,?,?,'visible',1,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                [$memberId, $topicId, $body, $requestKey]);
            $id = $this->insertedId();
            $this->writeNotification(
                $memberId,
                (int) $topic['author_id'],
                'repost',
                'repost',
                $id,
                'topic',
                $topicId,
            );
            $this->advanceRate($memberId, 'repost');
            $this->queueAudit($actor, 'created', 'repost', $id, [], ['status' => 'visible', 'version' => 1], ['topic_id' => $topicId]);
            return $id;
        });
    }

    public function createRepostReply(int $memberId, int $repostId, string $body, string $requestKey): int
    {
        self::assertPositive($repostId, '转发编号');
        self::assertRequestKey($requestKey);
        $body = self::text($body, 1000, '转发回复正文', multiline: true);
        return $this->transaction(function () use ($memberId, $repostId, $body, $requestKey): int {
            $this->lockRate($memberId, 'repost_reply');
            $actor = $this->requireActive($memberId);
            [$topic, $repost] = $this->lockTarget('repost', $repostId);
            self::requireVisible($topic, $repost);
            $previous = $this->one('SELECT id,repost_id FROM ay_club_repost_reply WHERE author_id=? AND request_key=?',
                [$memberId, $requestKey]);
            if ($previous !== null) {
                if ((int) $previous['repost_id'] !== $repostId) {
                    throw new ClubException('该回复表单已提交，请刷新后重试。', 409);
                }
                $reply = $this->lockRepostReply((int) $previous['id'], $repostId);
                self::requireVisible($topic, $reply);
                return (int) $reply['id'];
            }
            $this->checkRate($memberId, 'repost_reply');
            $this->run("INSERT INTO ay_club_repost_reply (repost_id,author_id,body,status,version,request_key,created_at,updated_at)"
                . " VALUES (?,?,?,'visible',1,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                [$repostId, $memberId, $body, $requestKey]);
            $id = $this->insertedId();
            $this->writeNotification(
                $memberId,
                (int) $repost['author_id'],
                'repost_reply',
                'repost_reply',
                $id,
                'repost',
                $repostId,
            );
            $this->advanceRate($memberId, 'repost_reply');
            $this->queueAudit($actor, 'created', 'repost_reply', $id, [], ['status' => 'visible', 'version' => 1], ['topic_id' => (int) $topic['id'], 'repost_id' => $repostId]);
            return $id;
        });
    }

    public function editRepost(int $memberId, int $id, int $version, string $body): int
    {
        self::assertPositive($id, '转发编号');
        self::assertPositive($version, '内容版本');
        $body = self::text($body, 1000, '转发正文', multiline: true);
        return $this->transaction(function () use ($memberId, $id, $version, $body): int {
            $actor = $this->requireActive($memberId);
            [$topic, $repost] = $this->lockTarget('repost', $id);
            self::requireVisible($topic, $repost);
            self::requireOwner($repost, $memberId, $version);
            $this->run('UPDATE ay_club_repost SET body=?,version=version+1,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$body, $id]);
            $before = self::auditSnapshot($repost);
            $this->queueAudit($actor, 'updated', 'repost', $id, $before, array_replace($before, ['version' => $version + 1]), ['topic_id' => (int) $topic['id']]);
            return (int) $topic['id'];
        });
    }

    public function editRepostReply(int $memberId, int $id, int $version, string $body): int
    {
        self::assertPositive($id, '转发回复编号');
        self::assertPositive($version, '内容版本');
        $body = self::text($body, 1000, '转发回复正文', multiline: true);
        return $this->transaction(function () use ($memberId, $id, $version, $body): int {
            $actor = $this->requireActive($memberId);
            [$topic, $reply] = $this->lockTarget('repost_reply', $id);
            self::requireVisible($topic, $reply);
            self::requireOwner($reply, $memberId, $version);
            $this->run('UPDATE ay_club_repost_reply SET body=?,version=version+1,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$body, $id]);
            $before = self::auditSnapshot($reply);
            $this->queueAudit($actor, 'updated', 'repost_reply', $id, $before, array_replace($before, ['version' => $version + 1]), ['topic_id' => (int) $topic['id'], 'repost_id' => (int) $reply['repost_id']]);
            return (int) $reply['repost_id'];
        });
    }

    public function editReply(int $memberId, int $replyId, int $version, string $body): int
    {
        self::assertPositive($replyId, '回复编号');
        self::assertPositive($version, '内容版本');
        $body = self::text($body, 1000, '回复正文', multiline: true);
        return $this->transaction(function () use ($memberId, $replyId, $version, $body): int {
            $actor = $this->requireActive($memberId);
            [$topic, $reply] = $this->lockTarget('reply', $replyId);
            self::requireVisible($topic, $reply);
            self::requireOwner($reply, $memberId, $version);
            $this->run('UPDATE ay_club_reply SET body=?,version=version+1,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$body, $replyId]);
            $before = self::auditSnapshot($reply);
            $this->queueAudit($actor, 'updated', 'reply', $replyId, $before, array_replace($before, ['version' => $version + 1]), ['topic_id' => (int) $topic['id']]);
            return (int) $topic['id'];
        });
    }

    public function deleteContent(int $memberId, string $targetType, int $targetId, int $version): int
    {
        $table = self::contentTable($targetType);
        self::assertPositive($targetId, '内容编号');
        self::assertPositive($version, '内容版本');
        return $this->transaction(function () use ($memberId, $targetType, $targetId, $version, $table): int {
            $actor = $this->requireActive($memberId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            self::requireVisible($topic, $target);
            self::requireOwner($target, $memberId, $version);
            $this->setContentStatus($table, $targetId, 'deleted');
            $before = self::auditSnapshot($target);
            $this->queueAudit($actor, 'deleted', $targetType, $targetId, $before, array_replace($before, ['status' => 'deleted', 'version' => $version + 1]), ['topic_id' => (int) $topic['id']]);
            return $targetType === 'repost_reply' ? (int) $target['repost_id'] : (int) $topic['id'];
        });
    }

    /**
     * Set a like to an explicit state. The request key is a durable idempotency key;
     * replaying it returns the current state without toggling again.
     *
     * @return array{target_type:string,target_id:int,liked:bool,count:int}
     */
    public function setLike(
        int $memberId,
        string $targetType,
        int $targetId,
        bool $liked,
        string $requestKey,
    ): array {
        self::contentTable($targetType);
        self::assertPositive($targetId, '点赞对象编号');
        self::assertRequestKey($requestKey);
        return $this->transaction(function () use ($memberId, $targetType, $targetId, $liked, $requestKey): array {
            // Keep the member action row first in the lock order, matching create/reply/report writes.
            $this->lockRate($memberId, 'like');
            $actor = $this->requireActive($memberId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            self::requireVisible($topic, $target);

            $request = $this->one(
                'SELECT target_type,target_id,liked FROM ay_club_like_request WHERE member_id=? AND request_key=? FOR UPDATE',
                [$memberId, $requestKey],
            );
            if ($request !== null) {
                if ($request['target_type'] !== $targetType || (int) $request['target_id'] !== $targetId) {
                    throw new ClubException('该点赞表单已提交，请刷新后重试。', 409);
                }
                $currentLike = $this->one(
                    "SELECT 1 FROM ay_club_like WHERE member_id=? AND target_type=? AND target_id=? AND status='active'",
                    [$memberId, $targetType, $targetId],
                ) !== null;
                return $this->likeResult($targetType, $targetId, $currentLike);
            }

            $like = $this->one(
                'SELECT id,status FROM ay_club_like WHERE member_id=? AND target_type=? AND target_id=? FOR UPDATE',
                [$memberId, $targetType, $targetId],
            );
            $current = $like !== null && $like['status'] === 'active';
            if ($current !== $liked) {
                $this->checkRate($memberId, 'like');
                $this->advanceRate($memberId, 'like');
            }
            if ($like === null) {
                $this->run(
                    "INSERT INTO ay_club_like (member_id,target_type,target_id,status,request_key,created_at,updated_at)
                     VALUES (?,?,?,? ,?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                    [$memberId, $targetType, $targetId, $liked ? 'active' : 'removed', $requestKey],
                );
            } else {
                $this->run(
                    'UPDATE ay_club_like SET status=?,request_key=?,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                    [$liked ? 'active' : 'removed', $requestKey, (int) $like['id']],
                );
            }
            $this->run(
                'INSERT INTO ay_club_like_request (member_id,request_key,target_type,target_id,liked,created_at)'
                . ' VALUES (?,?,?,?,?,CURRENT_TIMESTAMP(6))',
                [$memberId, $requestKey, $targetType, $targetId, $liked ? 1 : 0],
            );
            if ($liked && !$current) {
                $this->notifyForLockedTarget($memberId, 'like', $targetType, $targetId, $topic, $target);
            }
            if ($current !== $liked) {
                $this->queueAudit($actor, 'like_changed', $targetType, $targetId, ['liked' => $current], ['liked' => $liked], ['topic_id' => (int) $topic['id']]);
            }
            return $this->likeResult($targetType, $targetId, $liked);
        });
    }

    /**
     * Toggle the current member's like state with a durable idempotency key.
     *
     * @return array{target_type:string,target_id:int,liked:bool,count:int}
     */
    public function toggleLike(int $memberId, string $targetType, int $targetId, string $requestKey): array
    {
        self::contentTable($targetType);
        self::assertPositive($targetId, '点赞对象编号');
        self::assertRequestKey($requestKey);
        return $this->transaction(function () use ($memberId, $targetType, $targetId, $requestKey): array {
            // Keep the member action row first in the lock order, matching create/reply/report writes.
            $this->lockRate($memberId, 'like');
            $actor = $this->requireActive($memberId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            self::requireVisible($topic, $target);

            $request = $this->one(
                'SELECT target_type,target_id,liked FROM ay_club_like_request WHERE member_id=? AND request_key=? FOR UPDATE',
                [$memberId, $requestKey],
            );
            if ($request !== null) {
                if ($request['target_type'] !== $targetType || (int) $request['target_id'] !== $targetId) {
                    throw new ClubException('该点赞表单已提交，请刷新后重试。', 409);
                }
                $currentLike = $this->one(
                    "SELECT 1 FROM ay_club_like WHERE member_id=? AND target_type=? AND target_id=? AND status='active'",
                    [$memberId, $targetType, $targetId],
                ) !== null;
                return $this->likeResult($targetType, $targetId, $currentLike);
            }

            $like = $this->one(
                'SELECT id,status FROM ay_club_like WHERE member_id=? AND target_type=? AND target_id=? FOR UPDATE',
                [$memberId, $targetType, $targetId],
            );
            $liked = !($like !== null && $like['status'] === 'active');
            $this->checkRate($memberId, 'like');
            $this->advanceRate($memberId, 'like');
            if ($like === null) {
                $this->run(
                    "INSERT INTO ay_club_like (member_id,target_type,target_id,status,request_key,created_at,updated_at)
                     VALUES (?,?,?,'active',?,CURRENT_TIMESTAMP(6),CURRENT_TIMESTAMP(6))",
                    [$memberId, $targetType, $targetId, $requestKey],
                );
            } else {
                $this->run(
                    'UPDATE ay_club_like SET status=?,request_key=?,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                    [$liked ? 'active' : 'removed', $requestKey, (int) $like['id']],
                );
            }
            $this->run(
                'INSERT INTO ay_club_like_request (member_id,request_key,target_type,target_id,liked,created_at)'
                . ' VALUES (?,?,?,?,?,CURRENT_TIMESTAMP(6))',
                [$memberId, $requestKey, $targetType, $targetId, $liked ? 1 : 0],
            );
            if ($liked) {
                $this->notifyForLockedTarget($memberId, 'like', $targetType, $targetId, $topic, $target);
            }
            $this->queueAudit($actor, 'like_changed', $targetType, $targetId, ['liked' => !$liked], ['liked' => $liked], ['topic_id' => (int) $topic['id']]);
            return $this->likeResult($targetType, $targetId, $liked);
        });
    }

    /**
     * Return the visible like count and optional viewer state.
     *
     * @return array{target_type:string,target_id:int,liked:bool,count:int}
     */
    public function likeSummary(string $targetType, int $targetId, ?int $viewerId = null): array
    {
        self::contentTable($targetType);
        self::assertPositive($targetId, '点赞对象编号');
        [$topic, $target] = $this->lockTarget($targetType, $targetId);
        self::requireVisible($topic, $target);
        $liked = false;
        if ($viewerId !== null && $viewerId > 0 && $this->one(
            'SELECT 1 FROM ay_member WHERE id=? AND status=1' . self::REGISTERED_MEMBER,
            [$viewerId],
        ) !== null) {
            $liked = $this->one(
                "SELECT 1 FROM ay_club_like WHERE member_id=? AND target_type=? AND target_id=? AND status='active'",
                [$viewerId, $targetType, $targetId],
            ) !== null;
        }
        $count = (int) ($this->one(
            "SELECT COUNT(*) AS count FROM ay_club_like WHERE target_type=? AND target_id=? AND status='active'",
            [$targetType, $targetId],
        )['count'] ?? 0);
        return ['target_type' => $targetType, 'target_id' => $targetId, 'liked' => $liked, 'count' => $count];
    }

    /**
     * Create a notification for an explicit recipient. Duplicate event keys return
     * the original row ID. Hidden/deleted targets and inactive members are ignored.
     */
    public function createNotification(
        int $actorId,
        int $recipientId,
        string $type,
        string $targetType,
        int $targetId,
        string $referenceType = '',
        int $referenceId = 0,
    ): ?int {
        self::assertNotificationType($type);
        self::contentTable($targetType);
        self::assertPositive($targetId, '通知对象编号');
        if ($referenceType !== '') {
            self::contentTable($referenceType);
            self::assertPositive($referenceId, '通知引用编号');
        } elseif ($referenceId !== 0) {
            throw new ClubException('通知引用编号无效。', 422);
        }
        return $this->transaction(function () use (
            $actorId,
            $recipientId,
            $type,
            $targetType,
            $targetId,
            $referenceType,
            $referenceId,
        ): ?int {
            $this->requireActive($actorId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            if ($topic === null || $target === null || ($topic['status'] ?? null) !== 'visible'
                || ($target['status'] ?? null) !== 'visible') {
                return null;
            }
            if ($actorId === $recipientId) {
                return null;
            }
            return $this->writeNotification(
                $actorId,
                $recipientId,
                $type,
                $targetType,
                $targetId,
                $referenceType,
                $referenceId,
            );
        });
    }

    /**
     * Resolve the canonical recipient for a community action and create its event
     * in one transaction. Content creation methods call the private locked variant
     * below so a successful post cannot commit without its notification write.
     */
    public function notifyForContent(
        int $actorId,
        string $type,
        string $targetType,
        int $targetId,
        string $referenceType = '',
        int $referenceId = 0,
    ): ?int {
        self::assertNotificationType($type);
        self::contentTable($targetType);
        self::assertPositive($targetId, '通知对象编号');
        if ($referenceType !== '') {
            self::contentTable($referenceType);
            self::assertPositive($referenceId, '通知引用编号');
        } elseif ($referenceId !== 0) {
            throw new ClubException('通知引用编号无效。', 422);
        }
        return $this->transaction(function () use (
            $actorId,
            $type,
            $targetType,
            $targetId,
            $referenceType,
            $referenceId,
        ): ?int {
            $this->requireActive($actorId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            self::requireVisible($topic, $target);
            $recipientId = $this->notificationRecipient($type, $topic, $target);
            return $this->writeNotification(
                $actorId,
                $recipientId,
                $type,
                $targetType,
                $targetId,
                $referenceType,
                $referenceId,
            );
        });
    }

    /**
     * @return array{items:list<array<string,mixed>>,next:?array{created_at:string,id:int}}
     */
    public function notifications(int $recipientId, ?array $cursor = null, ?string $category = null): array
    {
        self::assertPositive($recipientId, '收件人编号');
        $this->requireActive($recipientId);
        if ($category === 'follows') {
            return ['items' => [], 'next' => null];
        }
        $types = null;
        if ($category !== null && $category !== 'all') {
            $types = self::NOTIFICATION_CATEGORIES[$category] ?? null;
            if ($types === null) {
                throw new ClubException('消息分类无效。', 422);
            }
        }
        $sql = 'SELECT n.id,n.actor_id,n.recipient_id,n.type,n.target_type,n.target_id,n.reference_type, '
            . 'n.reference_id,n.read_at,n.created_at,' . self::publicAuthorFields() . ' '
            . 'FROM ay_club_notification n LEFT JOIN ay_member m ON m.id=n.actor_id AND m.status=1 '
            . 'WHERE n.recipient_id=? AND ' . self::notificationVisibleSql('n');
        $params = [$recipientId];
        if ($types !== null) {
            $sql .= ' AND n.type IN (' . self::placeholders($types) . ')';
            array_push($params, ...$types);
        }
        if ($cursor !== null) {
            $date = $cursor['created_at'] ?? null;
            $id = $cursor['id'] ?? null;
            if (!is_string($date) || !self::validCursorDate($date) || !is_int($id) || $id < 1) {
                throw new ClubException('消息翻页参数无效。', 422);
            }
            $sql .= ' AND (n.created_at<? OR (n.created_at=? AND n.id<?))';
            array_push($params, $date, $date, $id);
        }
        $params[] = self::NOTIFICATION_PAGE_SIZE + 1;
        $items = $this->all($sql . ' ORDER BY n.created_at DESC,n.id DESC LIMIT ?', $params);
        $next = null;
        if (count($items) > self::NOTIFICATION_PAGE_SIZE) {
            array_pop($items);
            $last = $items[array_key_last($items)];
            $next = ['created_at' => (string) $last['created_at'], 'id' => (int) $last['id']];
        }
        foreach ($items as &$item) {
            $item = self::publicIdentity(self::integers($item, ['id', 'actor_id', 'recipient_id', 'target_id', 'reference_id']));
        }
        unset($item);
        return ['items' => $items, 'next' => $next];
    }

    public function unreadNotificationCount(int $recipientId): int
    {
        self::assertPositive($recipientId, '收件人编号');
        $this->requireActive($recipientId);
        return (int) ($this->one(
            'SELECT COUNT(*) AS count FROM ay_club_notification n WHERE n.recipient_id=? AND n.read_at IS NULL AND '
            . self::notificationVisibleSql('n'),
            [$recipientId],
        )['count'] ?? 0);
    }

    /** Mark all visible unread notifications, or the supplied visible IDs, as read. */
    public function markNotificationsRead(int $recipientId, array $ids = []): int
    {
        self::assertPositive($recipientId, '收件人编号');
        $actor = $this->requireActive($recipientId);
        if (!array_is_list($ids) || count($ids) > 100) {
            throw new ClubException('消息编号无效。', 422);
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1) {
                throw new ClubException('消息编号无效。', 422);
            }
            $normalized[$id] = true;
        }
        $params = [$recipientId];
        $sql = 'UPDATE ay_club_notification AS n SET read_at=COALESCE(read_at,CURRENT_TIMESTAMP(6))'
            . ' WHERE n.recipient_id=? AND n.read_at IS NULL AND ' . self::notificationVisibleSql('n');
        if ($normalized !== []) {
            $values = array_keys($normalized);
            $sql .= ' AND n.id IN (' . self::placeholders($values) . ')';
            array_push($params, ...$values);
        }
        // One receipt for the inbox change, not one per message. An outer
        // transaction belongs to the caller: never commit it or claim its result.
        if (!$this->auditObserver || $this->db->inTransaction()) {
            return $this->run($sql, $params)->rowCount();
        }
        return $this->transaction(function () use ($actor, $sql, $params, $recipientId): int {
            $changed = $this->run($sql, $params)->rowCount();
            if ($changed > 0) {
                $this->queueAudit($actor, 'notifications_read', 'inbox', $recipientId, [], [], ['changed'=>$changed]);
            }
            return $changed;
        });
    }

    public static function repostReportsEnabled(): bool
    {
        return getenv('SH_CLUB_REPOST_REPORTS_ENABLED') === '1';
    }

    public function report(int $memberId, string $targetType, int $targetId, string $reason, string $note): bool
    {
        if (self::repostReportsEnabled()) {
            self::contentTable($targetType);
        } else {
            self::targetTable($targetType);
        }
        self::assertPositive($targetId, '举报对象编号');
        if (!isset(self::REPORT_REASONS[$reason])) {
            throw new ClubException('请选择有效的举报理由。', 422);
        }
        $note = self::text($note, 200, '举报备注', optional: true, multiline: true);
        return $this->transaction(function () use ($memberId, $targetType, $targetId, $reason, $note): bool {
            $this->lockRate($memberId, 'report');
            $actor = $this->requireActive($memberId);
            [$topic, $target] = $this->lockTarget($targetType, $targetId);
            self::requireVisible($topic, $target);
            if ((int) $target['author_id'] === $memberId) {
                throw new ClubException('不能举报自己的内容。', 403);
            }
            if ($this->one('SELECT id FROM ay_club_report WHERE reporter_id=? AND target_type=? AND target_id=?',
                [$memberId, $targetType, $targetId]) !== null) {
                return false;
            }
            $this->checkRate($memberId, 'report');
            $this->run("INSERT INTO ay_club_report (reporter_id,target_type,target_id,target_version,reason,note,status,created_at)"
                . " VALUES (?,?,?,?,?,?,'open',CURRENT_TIMESTAMP(6))",
                [$memberId, $targetType, $targetId, (int) $target['version'], $reason, $note === '' ? null : $note]);
            $this->advanceRate($memberId, 'report');
            $this->queueAudit($actor, 'reported', $targetType, $targetId, [], ['report_status' => 'open'], ['topic_id' => (int) $topic['id']]);
            return true;
        });
    }

    public function moderationList(string $tab, string $status, int $page, ?string $targetType = null, ?int $targetId = null): array
    {
        [$sql, $alias, $statuses] = match ($tab) {
            'reports' => [self::REPORT_ROWS, 'q', self::REPORT_STATUSES],
            'topics' => ['SELECT ' . self::TOPIC_FIELDS . ' FROM ay_club_topic t', 't', self::CONTENT_STATUSES],
            'replies' => [self::REPLY_MODERATION_ROWS, 'r', self::CONTENT_STATUSES],
            'logs' => ['SELECT l.id,l.admin_id,l.target_type,l.target_id,l.report_id,l.action,l.content_status_before,'
                . 'l.content_status_after,l.report_status_before,l.report_status_after,l.flag_before,l.flag_after,l.reason,l.created_at'
                . ' FROM ay_club_moderation_log l', 'l', []],
            default => throw new ClubException('管理列表无效。', 422),
        };
        if ($page < 1 || $page - 1 > intdiv(PHP_INT_MAX, self::MODERATION_PAGE_SIZE)) {
            throw new ClubException('页码无效。', 422);
        }
        $conditions = [];
        $params = [];
        if ($status !== 'all') {
            if (!in_array($status, $statuses, true)) {
                throw new ClubException('状态筛选无效。', 422);
            }
            $conditions[] = "$alias.status=?";
            $params[] = $status;
        }
        $direct = $tab === 'topics' || $tab === 'replies';
        // The old queue only knows how to link topic/reply IDs. Never present a
        // V2-only repost as a reply with the same numeric ID, even after rollback.
        if (!$direct) {
            $conditions[] = "$alias.target_type IN ('topic','reply')";
        }
        if ($targetType !== null) {
            self::targetTable($targetType);
            if ($direct) {
                if ($targetType !== ($tab === 'topics' ? 'topic' : 'reply')) {
                    throw new ClubException('对象类型与管理列表不符。', 422);
                }
            } else {
                $conditions[] = "$alias.target_type=?";
                $params[] = $targetType;
            }
        }
        if ($targetId !== null) {
            self::assertPositive($targetId, '内容编号');
            $conditions[] = $direct ? "$alias.id=?" : "$alias.target_id=?";
            $params[] = $targetId;
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        array_push($params, self::MODERATION_PAGE_SIZE + 1, ($page - 1) * self::MODERATION_PAGE_SIZE);
        $items = $this->all($sql . " ORDER BY $alias.id DESC LIMIT ? OFFSET ?", $params);
        $hasMore = count($items) > self::MODERATION_PAGE_SIZE;
        if ($hasMore) {
            array_pop($items);
        }
        return ['items' => array_map(self::moderationIntegers(...), $items), 'hasMore' => $hasMore];
    }

    public function reportDetails(int $id): ?array
    {
        self::assertPositive($id, '举报编号');
        $row = $this->one(self::REPORT_ROWS . " WHERE q.id=? AND q.target_type IN ('topic','reply')", [$id]);
        return $row === null ? null : self::moderationIntegers($row);
    }

    public function moderationTarget(string $targetType, int $targetId): ?array
    {
        self::assertPositive($targetId, '内容编号');
        $sql = match ($targetType) {
            'topic' => 'SELECT ' . self::TOPIC_FIELDS . ' FROM ay_club_topic t WHERE t.id=?',
            'reply' => self::REPLY_MODERATION_ROWS . ' WHERE r.id=?',
            default => throw new ClubException('内容类型无效。', 422),
        };
        $row = $this->one($sql, [$targetId]);
        return $row === null ? null : self::moderationIntegers($row);
    }

    public function moderate(
        int $adminId,
        string $action,
        string $targetType,
        int $targetId,
        ?int $version,
        ?int $reportId,
        string $reason,
        bool $includeReposts = false,
    ): void {
        // Only V2 moderates reposts. An intake shutdown does not strand pending reports.
        $table = $includeReposts ? self::contentTable($targetType) : self::targetTable($targetType);
        self::assertPositive($targetId, '内容编号');
        $reason = self::text($reason, 200, '处理理由', multiline: true);
        $changesContent = in_array($action, ['hide', 'restore'], true);
        $changesFlag = in_array($action, ['pin', 'unpin', 'feature', 'unfeature'], true);
        if (!$changesContent && !$changesFlag && !in_array($action, ['resolve', 'dismiss'], true)) {
            throw new ClubException('处理动作无效。', 422);
        }
        if (($changesContent || $changesFlag) && ($version === null || $version < 1)) {
            throw new ClubException('请提供有效的内容版本。', 422);
        }
        if ((!$changesContent && !$changesFlag && $reportId === null) || ($reportId !== null && $reportId < 1)
            || ($action === 'restore' && $reportId !== null) || ($changesFlag && ($targetType !== 'topic' || $reportId !== null))) {
            throw new ClubException('该操作的举报编号无效。', 422);
        }

        $this->transaction(function () use ($adminId, $action, $targetType, $targetId, $version, $reportId, $reason, $table, $changesContent, $changesFlag, $includeReposts): void {
            $actor = $this->requireActive($adminId, admin: true);
            // Closing without a visibility change must still work after a parent was removed.
            [$topic, $target] = $this->lockTarget($targetType, $targetId, $includeReposts && !$changesContent && !$changesFlag);
            if ($target === null) {
                throw self::notFound();
            }
            $reportBefore = $reportAfter = null;
            if ($reportId !== null) {
                $report = $this->lockReport($reportId, $targetType, $targetId);
                if ($report === null) {
                    throw new ClubException('举报不存在或与内容不符。', 404);
                }
                if ($report['status'] !== 'open') {
                    throw new ClubException('举报已处理，请刷新后查看。', 409);
                }
                // The V2 inspector supplies the reviewed version even for a decision without a visibility change.
                if ($includeReposts && !$changesContent) {
                    self::requireVersion($target, (int) $version);
                }
                $reportBefore = $report['status'];
                $reportAfter = $action === 'dismiss' ? 'dismissed' : 'resolved';
            }

            $contentBefore = $contentAfter = $target['status'];
            $flagBefore = $flagAfter = null;
            if ($changesContent) {
                self::requireVersion($target, $version);
                $expected = $action === 'hide' ? 'visible' : 'hidden';
                if ($contentBefore !== $expected) {
                    throw new ClubException('当前内容状态不允许此操作，请刷新后查看。', 409);
                }
                if ($action === 'restore' && $targetType !== 'topic' && ($topic['status'] ?? null) !== 'visible') {
                    throw new ClubException('请先恢复所属主题，再恢复这条内容。', 409);
                }
                $contentAfter = $action === 'hide' ? 'hidden' : 'visible';
                $this->setContentStatus($table, $targetId, $contentAfter);
            } elseif ($changesFlag) {
                self::requireVersion($target, $version);
                if ($target['status'] !== 'visible') {
                    throw new ClubException('只有可见帖子可以设置置顶或精华。', 409);
                }
                $field = in_array($action, ['pin', 'unpin'], true) ? 'is_pinned' : 'is_featured';
                $flagBefore = (int) ($target[$field] ?? 0);
                $flagAfter = in_array($action, ['pin', 'feature'], true) ? 1 : 0;
                if ($flagBefore === $flagAfter) {
                    throw new ClubException('帖子标记已更新，请刷新后查看。', 409);
                }
                $this->run("UPDATE ay_club_topic SET $field=?,version=version+1 WHERE id=?", [$flagAfter, $targetId]);
            }
            if ($reportId !== null) {
                $this->run('UPDATE ay_club_report SET status=?,resolved_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$reportAfter, $reportId]);
            }
            $this->run('INSERT INTO ay_club_moderation_log (admin_id,target_type,target_id,report_id,action,'
                . 'content_status_before,content_status_after,report_status_before,report_status_after,flag_before,flag_after,reason,created_at)'
                . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP(6))',
                [$adminId, $targetType, $targetId, $reportId, $action, $contentBefore, $contentAfter, $reportBefore, $reportAfter, $flagBefore, $flagAfter, $reason]);
            $before = self::auditSnapshot($target);
            $after = array_replace($before, ['status' => $contentAfter]);
            if ($changesContent || $changesFlag) {
                $after['version']++;
            }
            if ($changesFlag) {
                $after[$field] = $flagAfter;
            }
            if ($reportBefore !== null) {
                $before['report_status'] = $reportBefore;
                $after['report_status'] = $reportAfter;
            }
            $this->queueAudit($actor, 'moderated', $targetType, $targetId, $before, $after, [
                'topic_id' => (int) ($topic['id'] ?? 0), 'report_id' => $reportId, 'moderation_action' => $action,
                'moderation_log_id' => $this->db->lastInsertId(),
            ], admin: true);
        });
    }

    /** @return array{target_type:string,target_id:int,liked:bool,count:int} */
    private function likeResult(string $targetType, int $targetId, bool $liked): array
    {
        $count = (int) ($this->one(
            "SELECT COUNT(*) AS count FROM ay_club_like WHERE target_type=? AND target_id=? AND status='active'",
            [$targetType, $targetId],
        )['count'] ?? 0);
        return ['target_type' => $targetType, 'target_id' => $targetId, 'liked' => $liked, 'count' => $count];
    }

    private function notifyForLockedTarget(
        int $actorId,
        string $type,
        string $targetType,
        int $targetId,
        ?array $topic,
        ?array $target,
    ): ?int {
        if ($target === null || $topic === null) {
            return null;
        }
        $recipientId = (int) ($target['author_id'] ?? 0);
        if ($recipientId < 1) {
            return null;
        }
        return $this->writeNotification($actorId, $recipientId, $type, $targetType, $targetId);
    }

    private function writeNotification(
        int $actorId,
        int $recipientId,
        string $type,
        string $targetType,
        int $targetId,
        string $referenceType = '',
        int $referenceId = 0,
    ): ?int {
        if ($actorId < 1 || $recipientId < 1 || $actorId === $recipientId) {
            return null;
        }
        if ($this->one(
            'SELECT id FROM ay_member WHERE id=? AND status=1' . self::REGISTERED_MEMBER,
            [$recipientId],
        ) === null) {
            return null;
        }
        $this->run(
            'INSERT INTO ay_club_notification (actor_id,recipient_id,type,target_type,target_id,reference_type,reference_id,created_at)'
            . ' VALUES (?,?,?,?,?,?,?,CURRENT_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id=id',
            [$actorId, $recipientId, $type, $targetType, $targetId, $referenceType, $referenceId],
        );
        $row = $this->one(
            'SELECT id FROM ay_club_notification WHERE actor_id=? AND recipient_id=? AND type=? AND target_type=?'
            . ' AND target_id=? AND reference_type=? AND reference_id=?',
            [$actorId, $recipientId, $type, $targetType, $targetId, $referenceType, $referenceId],
        );
        return $row === null ? null : (int) $row['id'];
    }

    private function notificationRecipient(string $type, array $topic, array $target): int
    {
        return match ($type) {
            'reply', 'repost' => (int) ($topic['author_id'] ?? 0),
            'like' => (int) ($target['author_id'] ?? 0),
            'repost_reply' => (int) ($this->one(
                'SELECT author_id FROM ay_club_repost WHERE id=?',
                [(int) ($target['repost_id'] ?? 0)],
            )['author_id'] ?? 0),
            default => throw new ClubException('通知类型无效。', 422),
        };
    }

    private static function assertNotificationType(string $type): void
    {
        if (!in_array($type, self::NOTIFICATION_TYPES, true)) {
            throw new ClubException('通知类型无效。', 422);
        }
    }

    private static function notificationVisibleSql(string $alias): string
    {
        return "(($alias.target_type='topic' AND EXISTS (SELECT 1 FROM ay_club_topic t"
            . " WHERE t.id=$alias.target_id AND t.status='visible'))"
            . " OR ($alias.target_type='reply' AND EXISTS (SELECT 1 FROM ay_club_reply r"
            . " JOIN ay_club_topic t ON t.id=r.topic_id AND t.status='visible'"
            . " WHERE r.id=$alias.target_id AND r.status='visible'))"
            . " OR ($alias.target_type='repost' AND EXISTS (SELECT 1 FROM ay_club_repost p"
            . " JOIN ay_club_topic t ON t.id=p.source_topic_id AND t.status='visible'"
            . " WHERE p.id=$alias.target_id AND p.status='visible'))"
            . " OR ($alias.target_type='repost_reply' AND EXISTS (SELECT 1 FROM ay_club_repost_reply q"
            . " JOIN ay_club_repost p ON p.id=q.repost_id AND p.status='visible'"
            . " JOIN ay_club_topic t ON t.id=p.source_topic_id AND t.status='visible'"
            . " WHERE q.id=$alias.target_id AND q.status='visible')))";
    }

    private static function publicAuthorFields(): string
    {
        return \sh_public_nickname_sql('m') . ' AS nickname,m.headpic,m.ucode';
    }

    private static function publicRepliesSql(): string
    {
        return 'SELECT ' . self::REPLY_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_reply r'
            . " JOIN ay_club_topic t ON t.id=r.topic_id AND t.status='visible'"
            . " LEFT JOIN ay_member m ON m.id=r.author_id AND m.status=1 WHERE r.status='visible'";
    }

    private static function publicRepostsSql(): string
    {
        return 'SELECT ' . self::REPOST_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_repost p'
            . " JOIN ay_club_topic t ON t.id=p.source_topic_id AND t.status='visible'"
            . " LEFT JOIN ay_member m ON m.id=p.author_id AND m.status=1 WHERE p.status='visible'";
    }

    private static function publicRepostRepliesSql(): string
    {
        return 'SELECT ' . self::REPOST_REPLY_FIELDS . ',' . self::publicAuthorFields() . ' FROM ay_club_repost_reply q'
            . " JOIN ay_club_repost p ON p.id=q.repost_id AND p.status='visible'"
            . " JOIN ay_club_topic t ON t.id=p.source_topic_id AND t.status='visible'"
            . " LEFT JOIN ay_member m ON m.id=q.author_id AND m.status=1 WHERE q.status='visible'";
    }

    private static function publicIdentity(array $row): array
    {
        $row['nickname'] = \sh_public_nickname($row['nickname'] ?? null);
        $row['headpic'] = (string) ($row['headpic'] ?? '');
        $ucode = (int) ($row['ucode'] ?? 0);
        $row['ucode'] = $ucode > 0 ? $ucode : null;
        return $row;
    }

    private static function publicAuthor(array $row): array
    {
        $row = self::integers($row, ['id', 'topic_id', 'source_topic_id', 'repost_id', 'author_id', 'version']);
        foreach (['is_pinned', 'is_featured'] as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = (int) $row[$field];
            }
        }
        return self::publicIdentity($row);
    }

    private function topicBooks(array $topicIds): array
    {
        if ($topicIds === []) {
            return [];
        }
        $rows = $this->all('SELECT b.topic_id,b.book_id AS id,c.id AS public_id,c.title,c.author,c.ico,c.scode'
            . ' FROM ay_club_topic_book b LEFT JOIN ay_content c ON c.id=b.book_id AND c.status=1'
            . ' WHERE b.topic_id IN (' . self::placeholders($topicIds) . ') ORDER BY b.topic_id,b.position', $topicIds);
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['topic_id']][] = self::book((int) $row['id'], $row['public_id'] === null ? null : $row);
        }
        return $grouped;
    }

    private function topicImages(array $topicIds): array
    {
        if ($topicIds === []) {
            return [];
        }
        $rows = $this->all('SELECT topic_id,position,image_path FROM ay_club_topic_image'
            . ' WHERE topic_id IN (' . self::placeholders($topicIds) . ') ORDER BY topic_id,position', $topicIds);
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['topic_id']][] = [
                'position' => (int) $row['position'],
                'path' => (string) $row['image_path'],
            ];
        }
        return $grouped;
    }

    private function appendTopicImages(int $topicId, array $imagePaths): void
    {
        if ($imagePaths === []) {
            return;
        }
        $current = (int) ($this->one('SELECT COUNT(*) AS total FROM ay_club_topic_image WHERE topic_id=?', [$topicId])['total'] ?? 0);
        if ($current + count($imagePaths) > 9) {
            throw new ClubException('每条帖子最多上传 9 张图片。', 422);
        }
        foreach ($imagePaths as $index => $path) {
            $this->run('INSERT INTO ay_club_topic_image (topic_id,position,image_path) VALUES (?,?,?)',
                [$topicId, $current + $index + 1, $path]);
        }
    }

    private static function normalizeTopicImagePaths(array $paths): array
    {
        if (!array_is_list($paths) || count($paths) > 9) {
            throw new ClubException('每条帖子最多上传 9 张图片。', 422);
        }
        $clean = [];
        foreach ($paths as $path) {
            if (!is_string($path) || preg_match('~\Auploads/club/[0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z~D', $path) !== 1) {
                throw new ClubException('图片地址无效，请重新上传。', 422);
            }
            $clean[] = $path;
        }
        return array_values(array_unique($clean));
    }

    private function selectedBooks(array $ids, bool $lock): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->all('SELECT id,title,author,ico,scode FROM ay_content WHERE status=1 AND id IN ('
            . self::placeholders($ids) . ') ORDER BY id' . ($lock ? ' FOR SHARE' : ''), $ids);
        $byId = array_column($rows, null, 'id');
        return array_map(static fn (int $id): array => self::book($id, $byId[$id] ?? null), $ids);
    }

    private static function book(int $id, ?array $row): array
    {
        return [
            'id' => $id,
            'title' => (string) ($row['title'] ?? ''),
            'author' => trim((string) ($row['author'] ?? '')),
            'ico' => (string) ($row['ico'] ?? ''),
            'scode' => (int) ($row['scode'] ?? 0),
            'available' => $row !== null,
        ];
    }

    private function validateAvailableBooks(array $ids): void
    {
        foreach ($this->selectedBooks($ids, true) as $book) {
            if (!$book['available']) {
                throw new ClubException('所选作品（编号 ' . $book['id'] . '）暂不可查看，请移除或更换。', 422);
            }
        }
    }

    private function replaceBooks(int $topicId, array $ids, bool $replace): void
    {
        if ($replace) {
            $this->run('DELETE FROM ay_club_topic_book WHERE topic_id=?', [$topicId]);
        }
        if ($ids !== []) {
            $params = [];
            foreach ($ids as $position => $bookId) {
                array_push($params, $topicId, $bookId, $position + 1);
            }
            $this->run('INSERT INTO ay_club_topic_book (topic_id,book_id,position) VALUES '
                . implode(',', array_fill(0, count($ids), '(?,?,?)')), $params);
        }
    }

    private function requireActive(int $id, bool $admin = false): array
    {
        $table = $admin ? 'ay_user' : 'ay_member';
        $registered = $admin ? '' : self::REGISTERED_MEMBER;
        if ($id < 1 || $id > self::UINT32_MAX
            || ($actor = $this->one("SELECT id,ucode FROM $table WHERE id=? AND status=1$registered FOR SHARE", [$id])) === null) {
            throw new ClubException($admin ? '后台账号已停用或不存在。' : '会员账号已停用或不存在。', 403);
        }
        return self::integers($actor, ['id', 'ucode']);
    }

    private function lockRate(int $memberId, string $action): void
    {
        if ($memberId < 1 || $memberId > self::UINT32_MAX) {
            throw new ClubException('会员身份无效。', 403);
        }
        $this->run('INSERT INTO ay_club_rate_limit (member_id,action,next_allowed_at) VALUES (?,?,CURRENT_TIMESTAMP(6))'
            . ' ON DUPLICATE KEY UPDATE next_allowed_at=next_allowed_at', [$memberId, $action]);
    }

    private function checkRate(int $memberId, string $action): void
    {
        $row = $this->one('SELECT (TIMESTAMPDIFF(MICROSECOND,CURRENT_TIMESTAMP(6),next_allowed_at)+999999) DIV 1000000 AS wait_seconds'
            . ' FROM ay_club_rate_limit WHERE member_id=? AND action=? FOR UPDATE', [$memberId, $action]);
        if ($row === null) {
            throw self::unavailable();
        }
        $seconds = (int) $row['wait_seconds'];
        if ($seconds > 0) {
            throw new ClubException('操作过于频繁，请等待 ' . $seconds . ' 秒后再试。', 429);
        }
    }

    private function advanceRate(int $memberId, string $action): void
    {
        $this->run('UPDATE ay_club_rate_limit SET next_allowed_at=TIMESTAMPADD(SECOND,?,CURRENT_TIMESTAMP(6))'
            . ' WHERE member_id=? AND action=?', [self::RATE_SECONDS[$action], $memberId, $action]);
    }

    private function lockTopic(int $id): ?array
    {
        return $this->one('SELECT id,author_id,status,is_pinned,is_featured,version FROM ay_club_topic WHERE id=? FOR UPDATE', [$id]);
    }

    private function lockReply(int $id, int $topicId): ?array
    {
        return $this->one('SELECT id,topic_id,author_id,status,version FROM ay_club_reply WHERE id=? AND topic_id=? FOR UPDATE',
            [$id, $topicId]);
    }

    private function lockRepost(int $id, int $topicId): ?array
    {
        return $this->one('SELECT id,source_topic_id,author_id,status,version FROM ay_club_repost'
            . ' WHERE id=? AND source_topic_id=? FOR UPDATE', [$id, $topicId]);
    }

    private function lockRepostReply(int $id, int $repostId): ?array
    {
        return $this->one('SELECT id,repost_id,author_id,status,version FROM ay_club_repost_reply'
            . ' WHERE id=? AND repost_id=? FOR UPDATE', [$id, $repostId]);
    }

    /** 回复归属不变，先无锁查父主题 ID，再锁定父主题、回复并重查归属。 */
    private function lockTarget(string $targetType, int $targetId, bool $allowHiddenRepost = false): array
    {
        if ($targetType === 'topic') {
            $topic = $this->lockTopic($targetId);
            return [$topic, $topic];
        }
        if ($targetType === 'repost') {
            $relation = $this->one('SELECT source_topic_id FROM ay_club_repost WHERE id=?', [$targetId]);
            if ($relation === null) {
                return [null, null];
            }
            $topic = $this->lockTopic((int) $relation['source_topic_id']);
            return [$topic, $this->lockRepost($targetId, (int) $relation['source_topic_id'])];
        }
        if ($targetType === 'repost_reply') {
            $relation = $this->one('SELECT repost_id FROM ay_club_repost_reply WHERE id=?', [$targetId]);
            if ($relation === null) {
                return [null, null];
            }
            $repostId = (int) $relation['repost_id'];
            $repostRelation = $this->one('SELECT source_topic_id FROM ay_club_repost WHERE id=?', [$repostId]);
            if ($repostRelation === null) {
                return [null, null];
            }
            $topicId = (int) $repostRelation['source_topic_id'];
            $topic = $this->lockTopic($topicId);
            $repost = $this->lockRepost($repostId, $topicId);
            if ($repost === null || (!$allowHiddenRepost && $repost['status'] !== 'visible')) {
                return [$topic, null];
            }
            return [$topic, $this->lockRepostReply($targetId, $repostId)];
        }
        $relation = $this->one('SELECT topic_id FROM ay_club_reply WHERE id=?', [$targetId]);
        if ($relation === null) {
            return [null, null];
        }
        $topicId = (int) $relation['topic_id'];
        $topic = $this->lockTopic($topicId);
        return [$topic, $this->lockReply($targetId, $topicId)];
    }

    private function lockReport(int $id, string $targetType, int $targetId): ?array
    {
        // 先核对不变的举报归属，避免错误的编号锁住其他主题的举报。
        $relation = $this->one('SELECT target_type,target_id FROM ay_club_report WHERE id=?', [$id]);
        if ($relation === null || $relation['target_type'] !== $targetType || (int) $relation['target_id'] !== $targetId) {
            return null;
        }
        return $this->one('SELECT status FROM ay_club_report WHERE id=? AND target_type=? AND target_id=? FOR UPDATE',
            [$id, $targetType, $targetId]);
    }

    private function setContentStatus(string $table, int $id, string $status): void
    {
        $this->run("UPDATE $table SET status=?,version=version+1,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?", [$status, $id]);
    }

    private static function targetTable(string $type): string
    {
        return match ($type) {
            'topic' => 'ay_club_topic',
            'reply' => 'ay_club_reply',
            default => throw new ClubException('内容类型无效。', 422),
        };
    }

    private static function contentTable(string $type): string
    {
        return match ($type) {
            'topic' => 'ay_club_topic',
            'reply' => 'ay_club_reply',
            'repost' => 'ay_club_repost',
            'repost_reply' => 'ay_club_repost_reply',
            default => throw new ClubException('内容类型无效。', 422),
        };
    }

    private static function requireVisible(?array $topic, ?array $target): void
    {
        if (($topic['status'] ?? null) !== 'visible' || ($target['status'] ?? null) !== 'visible') {
            throw self::notFound();
        }
    }

    private static function requireOwner(array $content, int $memberId, int $version): void
    {
        if ((int) $content['author_id'] !== $memberId) {
            throw new ClubException('只能修改自己的内容。', 403);
        }
        self::requireVersion($content, $version);
    }

    private static function requireVersion(array $target, int $expected): void
    {
        if ((int) $target['version'] !== $expected) {
            throw new ClubException('内容已变更，请刷新后再试。', 409);
        }
    }

    private static function topicInput(string $type, string $title, string $body, array $bookIds): array
    {
        self::assertTopicType($type);
        $bookIds = self::bookIds($bookIds);
        if ($type === 'recommendation' && $bookIds === []) {
            throw new ClubException('推书帖至少需要选择一本作品。', 422);
        }
        return [self::text($title, 80, '标题'), self::text($body, 5000, '主题正文', multiline: true), $bookIds];
    }

    private static function bookIds(array $ids): array
    {
        if (count($ids) > 3 || !array_is_list($ids)) {
            throw new ClubException('请选择至多三本作品。', 422);
        }
        $unique = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/\A[1-9][0-9]{0,9}\z/', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1 || $id > self::UINT32_MAX) {
                throw new ClubException('所选作品编号无效。', 422);
            }
            if (isset($unique[$id])) {
                throw new ClubException('不能重复选择同一本作品。', 422);
            }
            $unique[$id] = true;
        }
        return array_keys($unique);
    }

    private static function assertTopicType(string $type): void
    {
        if (!in_array($type, ['discussion', 'recommendation'], true)) {
            throw new ClubException('主题类型无效。', 422);
        }
    }

    private static function assertRequestKey(string $key): void
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $key) !== 1) {
            throw new ClubException('提交编号无效，请刷新表单。', 422);
        }
    }

    private static function assertPositive(int $value, string $label): void
    {
        if ($value < 1) {
            throw new ClubException($label . '无效。', 422);
        }
    }

    private static function validCursorDate(string $date): bool
    {
        return preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2}) (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{6})?\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function text(string $value, int $limit, string $label, bool $optional = false, bool $multiline = false): string
    {
        $lengthError = $label . ($optional ? '最多' : '须填写 1～') . $limit . ' 字。';
        if (strlen($value) > $limit * 4) {
            throw new ClubException($lengthError, 422);
        }
        $control = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (!mb_check_encoding($value, 'UTF-8') || preg_match($control, $value) === 1) {
            throw new ClubException($label . '包含无效字符。', 422);
        }
        $hasText = preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', $value) === 1;
        if ((!$optional && !$hasText) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new ClubException($lengthError, 422);
        }
        if (!$hasText) {
            return '';
        }
        return $multiline ? $value : preg_replace('/\A[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+\z/u', '', $value) ?? $value;
    }

    private static function integers(array $row, array $fields): array
    {
        foreach ($fields as $field) {
            if (isset($row[$field])) {
                $row[$field] = (int) $row[$field];
            }
        }
        return $row;
    }

    private static function moderationIntegers(array $row): array
    {
        return self::integers($row, ['id', 'admin_id', 'author_id', 'reporter_id', 'target_id', 'topic_id', 'report_id',
            'version', 'target_version', 'current_version', 'is_pinned', 'is_featured', 'flag_before', 'flag_after']);
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function insertedId(): int
    {
        $id = filter_var($this->db->lastInsertId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw self::unavailable();
        }
        return $id;
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function transaction(Closure $operation): mixed
    {
        $started = false;
        $events = [];
        $observer = $this->auditObserver;
        try {
            if ($this->db->inTransaction() || !$this->db->beginTransaction()) {
                throw self::unavailable();
            }
            $started = true;
            $this->auditEvents = [];
            $result = $operation();
            if (!$this->db->commit()) {
                throw self::unavailable();
            }
            $events = $this->auditEvents;
            $this->auditEvents = [];
        } catch (Throwable $error) {
            if ($started) {
                $this->auditEvents = [];
                try {
                    if ($this->db->inTransaction() && !$this->db->rollBack()) {
                        throw self::unavailable();
                    }
                } catch (PDOException) {
                    throw self::unavailable();
                }
            }
            throw $error instanceof PDOException ? self::unavailable() : $error;
        }
        if ($observer !== null) {
            foreach ($events as $event) {
                try {
                    $observer($event);
                } catch (Throwable) {
                    error_log('社团审计回调失败。');
                }
            }
        }
        return $result;
    }

    private function queueAudit(
        array $actor,
        string $action,
        string $targetType,
        int $targetId,
        array $before,
        array $after,
        array $detail,
        bool $admin = false,
    ): void {
        if ($this->auditObserver === null) {
            return;
        }
        if (!$admin) {
            $detail['actor_member_id'] = (int) $actor['id'];
        }
        $this->auditEvents[] = [
            'actor_type' => $admin ? 'legacy_admin' : 'member',
            'actor_id' => (string) ($admin ? $actor['id'] : $actor['ucode']),
            'action' => 'club.content.' . $action,
            'object_type' => $targetType,
            'object_id' => (string) $targetId,
            'before' => $before,
            'after' => $after,
            'detail' => $detail,
        ];
    }

    private static function auditSnapshot(array $row): array
    {
        $safe = ['status' => (string) $row['status'], 'version' => (int) $row['version']];
        foreach (['is_pinned', 'is_featured'] as $field) {
            if (array_key_exists($field, $row)) {
                $safe[$field] = (int) $row[$field];
            }
        }
        return $safe;
    }

    private function one(string $sql, array $params): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }

    private function all(string $sql, array $params): array
    {
        try {
            return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            throw self::unavailable();
        }
    }

    private function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $statement = $this->db->prepare($sql);
            if ($statement === false) {
                throw self::unavailable();
            }
            foreach ($params as $index => $value) {
                $type = match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                };
                if (!$statement->bindValue($index + 1, $value, $type)) {
                    throw self::unavailable();
                }
            }
            if (!$statement->execute()) {
                throw self::unavailable();
            }
            return $statement;
        } catch (PDOException) {
            throw self::unavailable();
        }
    }

    private static function notFound(): ClubException
    {
        return new ClubException('该内容不存在或不可查看。', 404);
    }

    private static function unavailable(): ClubException
    {
        return new ClubException('书友圈暂时不可用，请稍后重试。', 503);
    }
}
