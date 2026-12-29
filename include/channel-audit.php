<?php
declare(strict_types=1);

/**
 * Transparent capture for partner APIs. Only envelope metadata and
 * numeric identifiers supplied by the existing response builders are retained.
 */
final class ChannelAudit
{
    private const PREFIX_LIMIT = 128;
    private const ID_LIMIT = 50;
    public const ROUTES = [
        'api/list.php', 'api/book.php', 'api/chapter.php', 'api/article.php',
        'api/hy/getBookList.php', 'api/hy/getBookInfo.php',
        'api/hy/getChapterList.php', 'api/hy/getChapterInfo.php',
        'api/zy/books', 'api/zy/books/:id',
        'api/zy/books/:book_id/chapters', 'api/zy/books/:book_id/chapters/:chapter_id',
    ];
    public const REASONS = [
        'book_unavailable', 'chapter_unavailable', 'authentication_failed', 'invalid_request',
        'empty_catalog', 'empty_chapters', 'not_configured', 'internal_error', 'method_not_allowed',
    ];

    private static bool $active = false;
    private static string $route = '';
    private static string $reason = '';
    private static string $channel = '';
    private static bool $channelResolved = false;
    private static float $startedAt = 0.0;
    private static int $bytes = 0;
    private static string $prefix = '';
    private static ?HashContext $hash = null;
    private static string $hashAlgorithm = 'sha256';
    private static string $bookId = '';
    private static array $returnedIds = [];
    private static int $returnedCount = 0;

    public static function begin(string $route, string $fixedChannel = ''): void
    {
        if (self::$route !== '' || !in_array($route, self::ROUTES, true)) {
            return;
        }
        try {
            self::$route = $route;
            // A fixed endpoint identifies the intended partner, not the caller.
            self::$channel = self::isZy() ? '6' : self::channelClaim($fixedChannel);
            self::$startedAt = microtime(true);
            $key = getenv('CHANNEL_AUDIT_HMAC_KEY');
            if (is_string($key) && $key !== '') {
                self::$hash = hash_init('sha256', HASH_HMAC, $key);
                self::$hashAlgorithm = 'hmac-sha256';
            } else {
                self::$hash = hash_init('sha256');
            }
            self::$active = ob_start([self::class, 'capture'], 8192);
        } catch (Throwable $error) {
            self::logFailure($error);
        }
    }

    /** Called only from the existing authenticated response branch. */
    public static function resolvedChannel($channel): void
    {
        if (self::$active && ($id = self::numericId($channel)) !== '' && strlen($id) <= 3
            && (!self::isZy() || $id === '6')) {
            self::$channel = $id;
            self::$channelResolved = true;
        }
    }

    public static function reason(string $code): void
    {
        if (self::$active && in_array($code, self::REASONS, true)) {
            self::$reason = $code;
        }
    }

    /** Add one item only where the endpoint assembles it for the response. */
    public static function returnedItem($id, $bookId = null): void
    {
        if (!self::$active || (!self::$channelResolved && self::isZy())) {
            return;
        }
        ++self::$returnedCount;
        if (count(self::$returnedIds) < self::ID_LIMIT && ($id = self::numericId($id)) !== '') {
            self::$returnedIds[] = $id;
        }
        if (self::$bookId === '' && $bookId !== null) {
            self::$bookId = self::numericId($bookId);
        }
    }

    public static function capture(string $chunk, int $phase): string
    {
        if (!self::$active || self::$hash === null) {
            return $chunk;
        }
        try {
            if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0) {
                self::$bytes += strlen($chunk);
                if (strlen(self::$prefix) < self::PREFIX_LIMIT) {
                    self::$prefix .= substr($chunk, 0, self::PREFIX_LIMIT - strlen(self::$prefix));
                }
                hash_update(self::$hash, $chunk);
            }
            // PHP finalizes inner buffers and shutdown output first. Never
            // flush or clean a buffer that belongs to the legacy application.
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                self::$active = false;
                if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
                    throw new RuntimeException('渠道响应捕获提前结束。');
                }
                self::finish(self::$hash);
            }
        } catch (Throwable $error) {
            self::$active = false;
            self::logFailure($error);
        }
        return $chunk;
    }

    private static function finish(HashContext $hash): void
    {
        $summary = self::eventSummary($hash);
        self::$hash = null;
        self::$prefix = '';
        self::append($summary);
    }

    private static function eventSummary(HashContext $hash): array
    {
        $status = (int) (http_response_code() ?: 200);
        $response = self::responseSummary(self::$prefix);
        $success = $status >= 200 && $status < 300 && in_array($response['kind'], ['success', 'empty'], true);
        $hasItems = $success && $response['kind'] === 'success';
        return [
            'channel_id' => self::$channel,
            'channel_verified' => self::$channelResolved,
            'result' => $success ? 'success' : 'failed',
            'book_id' => $hasItems ? self::$bookId : '',
            'item_count' => $success ? ($hasItems ? self::$returnedCount : 0) : null,
            'item_ids' => $hasItems ? self::$returnedIds : [],
            'http_status' => $status,
            'content_type' => self::contentType(),
            'bytes' => self::$bytes,
            'digest' => hash_final($hash),
            'digest_algorithm' => self::$hashAlgorithm,
            'app_code' => $response['code'],
            'response_kind' => $response['kind'],
            'response_shape' => $response['shape'],
            'reason' => self::$reason,
            'duration_ms' => (int) max(0, round((microtime(true) - self::$startedAt) * 1000)),
        ];
    }

    private static function channelClaim(string $fixedChannel): string
    {
        if ($fixedChannel === '1') {
            return $fixedChannel;
        }
        // Match the legacy precedence: a present POST uid wins even when
        // invalid. Do not attribute an early rejection to an ignored GET uid.
        $value = self::numericId($_POST['uid'] ?? $_GET['uid'] ?? null);
        return in_array($value, ['2', '3', '4', '5'], true) ? $value : '';
    }

    private static function numericId($value): string
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[0-9]{1,19}\z/', (string) $value)) {
            return '';
        }
        return ltrim((string) $value, '0');
    }

    private static function contentType(): string
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                // Omit arbitrary header parameters.
                $type = strtolower(trim(explode(';', substr($header, strlen('Content-Type:')), 2)[0]));
                return preg_match('~\A[a-z0-9.+-]{1,60}/[a-z0-9.+-]{1,60}\z~', $type) ? $type : '';
            }
        }
        return '';
    }

    private static function isZy(): bool
    {
        return str_starts_with(self::$route, 'api/zy/');
    }

    private static function responseSummary(string $prefix): array
    {
        if (self::isZy()) {
            return self::zySummary($prefix);
        }
        $isHy = strpos(self::$route, 'api/hy/') === 0;
        $envelope = $isHy ? 'data' : 'content';
        if (preg_match('/\A\s*\{\s*"code"\s*:\s*([0-9]{1,3})\s*,\s*"' . $envelope . '"\s*:\s*(\S.*)/s', $prefix, $match)) {
            $shape = match ($match[2][0]) {
                '[' => 'array',
                '{' => 'object',
                default => str_starts_with($match[2], '""') ? 'empty' : 'scalar',
            };
            $empty = $shape === 'empty' || ($isHy && preg_match('/\A\{\s*"(?:books|volumes)"\s*:\s*\[\s*\]/', $match[2]));
            $kind = $match[1] === ($isHy ? '1' : '200') ? ($empty ? 'empty' : 'success') : 'error';
            return ['code' => $match[1], 'kind' => $kind, 'shape' => $shape];
        }
        return ['code' => '', 'kind' => trim($prefix) === '' ? 'unknown' : 'non_json', 'shape' => 'unknown'];
    }

    private static function zySummary(string $prefix): array
    {
        // Match the endpoint's fixed leading fields only, never arbitrary nested keys.
        if (preg_match('/\A\s*\{\s*"error_code"\s*:\s*([0-9]{4})\s*[,}]/', $prefix, $match)) {
            return ['code' => $match[1], 'kind' => 'error', 'shape' => 'object'];
        }
        if (preg_match('/\A\s*\{\s*"data"\s*:\s*""\s*,\s*"errno"\s*:\s*([0-9]{4})\s*[,}]/', $prefix, $match)) {
            return ['code' => $match[1], 'kind' => 'error', 'shape' => 'empty'];
        }
        $list = in_array(self::$route, ['api/zy/books', 'api/zy/books/:book_id/chapters'], true);
        if ($list && preg_match('/\A\s*\[\s*(\]|\{)/', $prefix, $match)) {
            return ['code' => '', 'kind' => $match[1] === ']' ? 'empty' : 'success', 'shape' => 'array'];
        }
        if (!$list && preg_match('/\A\s*\{\s*"id"\s*:/', $prefix)) {
            return ['code' => '', 'kind' => 'success', 'shape' => 'object'];
        }
        return ['code' => '', 'kind' => trim($prefix) === '' ? 'unknown' : 'non_json', 'shape' => 'unknown'];
    }

    private static function jsonEncode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function append(array $summary): void
    {
        $dsn = getenv('ADMIN_V2_AUDIT_DSN');
        $user = getenv('ADMIN_V2_AUDIT_DB_USER');
        $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '' || !class_exists('PDO')) {
            throw new RuntimeException('渠道审计未配置独立审计连接。');
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ip = filter_var($ip, FILTER_VALIDATE_IP) ? (string) inet_ntop(inet_pton($ip)) : '';
        $verified = $summary['channel_verified'];
        $channelId = $summary['channel_id'];
        $event = [
            'event_id' => bin2hex(random_bytes(16)),
            'occurred_at' => '',
            'actor_type' => $verified ? 'channel' : 'channel_claim',
            'actor_id' => $channelId,
            'actor_label' => $verified ? '渠道#' . $channelId : ($channelId === '' ? '未知渠道' : '未验证渠道#' . $channelId),
            'actor_roles' => self::jsonEncode($verified ? ['channel'] : []),
            'action' => 'channel.api.request',
            'object_type' => 'channel_api',
            'object_id' => self::$route,
            'object_label' => self::$route,
            'author_id' => '', 'author_label' => '', 'book_id' => $summary['book_id'], 'book_label' => '',
            'source' => 'channel_api',
            'result' => $summary['result'],
            'description' => '渠道访问了外部分发接口，已记录响应摘要。',
            'before_json' => null,
            'after_json' => null,
            'detail_json' => self::jsonEncode(array_diff_key($summary, ['result' => true, 'book_id' => true])),
            'ip_address' => $ip,
            'user_agent' => '',
            'request_id' => bin2hex(random_bytes(16)),
        ];

        $db = new PDO($dsn, $user, is_string($password) ? $password : '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 1,
        ]);
        $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $db->beginTransaction();
        try {
            $chain = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
            if (!$chain) {
                throw new RuntimeException('审计链状态行缺失。');
            }
            $event['occurred_at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
            $event['previous_hash'] = (string) $chain['last_hash'];
            $event['event_hash'] = hash('sha256', $event['previous_hash'] . "\n" . self::jsonEncode($event));
            $columns = implode(', ', array_keys($event));
            $placeholders = ':' . implode(', :', array_keys($event));
            $insert = $db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
            $insert->execute($event);
            $head = $db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');
            $head->execute(['id' => (int) $db->lastInsertId(), 'hash' => $event['event_hash']]);
            if ($head->rowCount() !== 1) {
                throw new RuntimeException('审计链状态行未能更新。');
            }
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    private static function logFailure(Throwable $error): void
    {
        error_log('渠道审计失败：' . get_class($error) . ' (' . $error->getCode() . ')');
    }
}
