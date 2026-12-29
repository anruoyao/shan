<?php
declare(strict_types=1);

require_once __DIR__ . '/channel-audit.php';
require_once __DIR__ . '/channel-distribution.fun.php';
require_once __DIR__ . '/book-description.fun.php';

final class ShZhangyueError extends RuntimeException
{
    public function __construct(int $code, public readonly int $status, public readonly string $reason, string $message)
    {
        parent::__construct($message, $code);
    }
}

/** Resolve only public route patterns, not an inferred script name or an input parameter. */
function sh_zhangyue_route(string $path): ?array
{
    $routes = ['api/zy/books', 'api/zy/books/:id', 'api/zy/books/:book_id/chapters', 'api/zy/books/:book_id/chapters/:chapter_id'];
    $legacy = ['/api/zy/books.php', '/api/zy/book.php', '/api/zy/chapters.php', '/api/zy/chapter.php'];
    $operation = array_search($path, $legacy, true);
    if ($operation !== false) {
        return [$operation, $routes[$operation], true, []];
    }
    foreach (['/books', '/books/([^/]+)', '/books/([^/]+)/chapters', '/books/([^/]+)/chapters/([^/]+)'] as $operation => $pattern) {
        if (preg_match('~\A' . $pattern . '\z~D', $path, $matches) === 1) {
            return [$operation, $routes[$operation], false, array_slice($matches, 1)];
        }
    }
    return null;
}

function sh_zhangyue_config(): array
{
    $read = static fn(string $name): string => (string) getenv('SH_ZHANGYUE_' . $name);
    $free = $read('FREE_CHAPTERS');
    $map = $read('CATEGORY_MAP');
    $clientId = $read('CLIENT_ID');
    $clientSecret = $read('CLIENT_SECRET');
    $dsn = $read('READ_DSN');
    $user = $read('READ_USER');
    $password = $read('READ_PASSWORD');
    $encodedReadConfig = $read('READ_CONFIG_BASE64');
    if ($encodedReadConfig !== '') {
        $decodedReadConfig = base64_decode($encodedReadConfig, true);
        $readConfig = $decodedReadConfig === false ? null : json_decode($decodedReadConfig, true);
        if (is_array($readConfig)) {
            $asString = static fn(mixed $value): string => is_string($value) ? $value : '';
            $dsn = $dsn ?: $asString($readConfig['dsn'] ?? null);
            $user = $user ?: $asString($readConfig['user'] ?? null);
            $password = $password ?: $asString($readConfig['password'] ?? null);
        }
    }
    $credentialFile = $read('CREDENTIALS_FILE');
    if ($credentialFile !== '' && $clientId === '' && $clientSecret === '') {
        $credentialPath = realpath($credentialFile);
        if ($credentialPath !== false && is_file($credentialPath) && is_readable($credentialPath)) {
            try {
                [$clientId, $clientSecret] = (static function (string $path): array {
                    require $path;
                    return [(string) ($client_id_ ?? ''), (string) ($secret_ ?? '')];
                })($credentialPath);
            } catch (Throwable) {
                $clientId = '';
                $clientSecret = '';
            }
        }
    }
    return [
        'enabled' => $read('ENABLED') === '1',
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'dsn' => $dsn,
        'user' => $user,
        'password' => $password,
        'origin' => $read('PUBLIC_ORIGIN') ?: 'https://www.shbook.top',
        'storage_root' => $read('STORAGE_ROOT') ?: dirname(__DIR__),
        'free_chapters' => $free === '' ? 20 : filter_var($free, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9998]]),
        'category_map' => $map === '' ? [] : json_decode($map, true, 12),
    ];
}

/** Use an independently provisioned SELECT-only identity against the primary, not a replica. */
function sh_zhangyue_connect(array $config): PDO
{
    if (!str_starts_with($config['dsn'], 'mysql:') || $config['user'] === '' || $config['password'] === '') {
        throw new ShZhangyueError(1100, 503, 'not_configured', '接口暂不可用');
    }
    $db = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $db->exec('SET SESSION TRANSACTION READ ONLY');
    return $db;
}

/** Return HTTP status and a JSON-compatible payload; the entry point handles transport. */
function sh_zhangyue_response(string $method, string $path, array $get, array $post, array $config, callable $connect): array
{
    $route = sh_zhangyue_route($path);
    if ($route === null) {
        return [404, ['error_code' => 1003, 'error' => '接口不存在']];
    }
    [$operation, , $legacy, $pathIds] = $route;
    try {
        if ($method !== 'GET' && !($legacy && $method === 'POST')) {
            throw new ShZhangyueError(1003, 405, 'method_not_allowed', '不支持的请求方法');
        }
        if (!$config['enabled'] || $config['client_id'] === '' || $config['client_secret'] === ''
            || !is_int($config['free_chapters']) || !is_array($config['category_map'])) {
            throw new ShZhangyueError(1100, 503, 'not_configured', '接口暂不可用');
        }

        $parameters = $legacy && $method === 'POST' ? $post + $get : $get;
        $client = $parameters['client_id'] ?? '';
        $digest = $parameters['sign'] ?? '';
        if ($legacy && $operation > 0) {
            $pathIds = [$parameters['book_id'] ?? null];
            if ($operation === 3) {
                $pathIds[] = $parameters['chapter_id'] ?? null;
            }
        }
        $ids = [];
        foreach ($pathIds as $id) {
            if (!is_string($id) || strlen($id) > 19 || !($number = sh_channel_distribution_positive_int($id))
                || (!$legacy && (string) $number !== $id)) {
                throw new ShZhangyueError(1003, 400, 'invalid_request', '参数错误或缺少');
            }
            $ids[] = $number;
        }

        if ($client === '') {
            throw new ShZhangyueError(1000, 400, 'authentication_failed', 'client_id 为空');
        }
        if (!is_string($client) || strlen($client) > 255 || !hash_equals($config['client_id'], $client)) {
            throw new ShZhangyueError(1001, 401, 'authentication_failed', '无效的 client_id');
        }
        // This is the partner's legacy wire signature, not a password hash. Do not log any input.
        if (!is_string($digest) || preg_match('/\A[0-9a-f]{32}\z/D', $digest) !== 1
            || !hash_equals(md5($client . $config['client_secret'] . implode('', $pathIds)), $digest)) {
            throw new ShZhangyueError(1002, 401, 'authentication_failed', '签名校验失败');
        }
        ChannelAudit::resolvedChannel('6');

        $db = $connect();
        return [200, sh_zhangyue_data($db, $operation, $ids, $legacy, $config)];
    } catch (ShZhangyueError $error) {
        ChannelAudit::reason($error->reason);
        if (!$legacy) {
            return [$error->status, ['error_code' => $error->getCode(), 'error' => $error->getMessage()]];
        }
        // The deployed PHP URLs already used unwrapped success and this separate error envelope.
        [$errno, $message] = match ($error->getCode()) {
            1000, 1001, 1002 => [1002, '签名校验失败'],
            1003 => [1003, '参数错误或缺少'],
            1004, 2003 => [2003, '查无此书'],
            default => [1100, '接口暂不可用'],
        };
        return [$error->status >= 500 || $error->status === 405 ? $error->status : 200, ['data' => '', 'errno' => $errno, 'errmsg' => $message]];
    } catch (Throwable $error) {
        ChannelAudit::reason('internal_error');
        error_log('掌阅分发只读查询失败：' . get_class($error));
        return [503, $legacy ? ['data' => '', 'errno' => 1100, 'errmsg' => '接口暂不可用'] : ['error_code' => 1100, 'error' => '接口暂不可用']];
    }
}

function sh_zhangyue_query(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $query = $db->prepare($sql);
    $query->execute($parameters);
    return $query;
}

function sh_zhangyue_data(PDO $db, int $operation, array $ids, bool $legacy, array $config): array
{
    if ($operation === 0) {
        $books = [];
        $query = sh_zhangyue_query($db, 'SELECT id,title FROM ay_content WHERE status=1 AND sq_6=1 AND mcode=18 ORDER BY id DESC');
        while (($row = $query->fetch()) !== false) {
            $id = (int) $row['id'];
            $books[] = ['id' => $id, 'name' => (string) $row['title']];
            ChannelAudit::returnedItem($id);
        }
        if (!$books) {
            ChannelAudit::reason('empty_catalog');
        }
        return $books;
    }

    $bookId = $ids[0];
    $book = sh_zhangyue_query($db, 'SELECT id,title,author,description,tags,keywords,subtitle,ico,scode,gid,update_time,status,sq_6 FROM ay_content WHERE id=? AND mcode=18 LIMIT 1', [$bookId])->fetch();
    if (!$book || (int) $book['status'] !== 1) {
        throw new ShZhangyueError(2003, 404, 'book_unavailable', '查无此书');
    }
    if ((int) $book['sq_6'] !== 1) {
        throw new ShZhangyueError(1004, 403, 'book_unavailable', '书籍未授权');
    }
    // Verify the parent grant again in chapter reads; never deliver a chapter by xid alone.
    $visibleChapter = ' FROM ay_article a INNER JOIN ay_content b ON b.id=a.id AND b.status=1 AND b.sq_6=1 AND b.mcode=18 WHERE a.id=? AND a.status=1';
    if ($operation === 1) {
        [$categoryId, $category] = sh_zhangyue_category($db, (string) $book['scode'], $config['category_map']);
        $start = $config['free_chapters'] + 1;
        $charge = 0;
        if ((int) $book['gid'] > 0) {
            $offset = $start - 1;
            $charge = sh_zhangyue_query($db, 'SELECT a.xid' . $visibleChapter . " ORDER BY a.xid ASC LIMIT 1 OFFSET $offset", [$bookId])->fetchColumn() ? $start : 0;
        }
        $data = [
            'id' => $bookId,
            'name' => mb_substr((string) $book['title'], 0, 256, 'UTF-8'),
            'author' => mb_substr((string) $book['author'], 0, 256, 'UTF-8'),
            'brief' => mb_substr(sh_book_description_text($book['description'], true), 0, 1024, 'UTF-8'),
            'keywords' => mb_substr((string) ($book['tags'] ?: $book['keywords']), 0, 500, 'UTF-8'),
            'complete_status' => (string) $book['subtitle'] === '1' ? 'Y' : 'N',
            'cover' => sh_zhangyue_cover((string) $book['ico'], $config['origin']),
            'category' => $category,
            'category_id' => $categoryId,
            'start_charge_chapter' => $charge,
        ];
        ChannelAudit::returnedItem($bookId, $bookId);
        return $data;
    }
    $dates = sh_zhangyue_chapter_date_columns($db);
    $dateFields = $dates ? ',a.' . implode(',a.', $dates) : '';
    $chapterDate = static function (array $row) use ($dates, $book): string {
        $candidates = array_map(static fn(string $column): ?string => $row[$column] ?? null, $dates);
        $candidates[] = $book['update_time'];
        return sh_zhangyue_date(...$candidates);
    };
    if ($operation === 2) {
        $chapters = [];
        $query = sh_zhangyue_query($db, 'SELECT a.xid,a.xtitle' . $dateFields . $visibleChapter . ' ORDER BY a.xid ASC', [$bookId]);
        while (($row = $query->fetch()) !== false) {
            $id = (int) $row['xid'];
            $chapters[] = ['id' => $id, 'name' => (string) $row['xtitle'], 'create_time' => $chapterDate($row)];
            ChannelAudit::returnedItem($id, $bookId);
        }
        if (!$chapters) {
            ChannelAudit::reason('empty_chapters');
        }
        return $chapters;
    }
    $chapterId = $ids[1];
    $chapter = sh_zhangyue_query($db, 'SELECT a.xid,a.xtitle,a.content' . $dateFields . $visibleChapter . ' AND a.xid=? LIMIT 1', [$bookId, $chapterId])->fetch();
    if (!$chapter) {
        throw new ShZhangyueError(2003, 404, 'chapter_unavailable', '查无此章节');
    }
    $body = sh_zhangyue_body((string) $chapter['content'], $bookId, $chapterId, $config['storage_root']);
    ChannelAudit::returnedItem($chapterId, $bookId);
    return [
        'id' => $legacy ? (string) $chapterId : $chapterId,
        'title' => (string) $chapter['xtitle'],
        'content' => $legacy ? str_replace("\n", "\r\n", $body) : $body,
        'create_time' => $chapterDate($chapter),
    ];
}

/** Older stores have different optional columns, and a column grant can hide them. */
function sh_zhangyue_chapter_date_columns(PDO $db): array
{
    $columns = $db->query("SHOW COLUMNS FROM ay_article WHERE Field IN ('first_published_at','create_time','created_at','updated_at')")->fetchAll();
    return array_values(array_intersect(['first_published_at', 'create_time', 'created_at', 'updated_at'], array_column($columns, 'Field')));
}

function sh_zhangyue_category(PDO $db, string $code, array $map): array
{
    if (isset($map[$code])) {
        $pair = $map[$code];
        if (!is_array($pair) || !is_string($pair['id'] ?? null) || !is_string($pair['name'] ?? null)
            || !ctype_digit($pair['id']) || $pair['name'] === '') {
            throw new ShZhangyueError(1100, 503, 'not_configured', '接口暂不可用');
        }
        return [$pair['id'], mb_substr($pair['name'], 0, 256, 'UTF-8')];
    }
    $names = [];
    $seen = [];
    for ($cursor = $code; $cursor !== '' && $cursor !== '0' && !isset($seen[$cursor]) && count($seen) < 16;) {
        $seen[$cursor] = true;
        $category = sh_zhangyue_query($db, 'SELECT scode,pcode,name FROM ay_content_sort WHERE scode=? LIMIT 1', [$cursor])->fetch();
        if (!$category) {
            break;
        }
        $names[] = (string) $category['name'];
        $cursor = (string) $category['pcode'];
    }
    return [$code ?: '0', mb_substr(implode('->', array_reverse($names)), 0, 256, 'UTF-8')];
}

function sh_zhangyue_cover(string $image, string $origin): string
{
    $image = trim($image);
    if (strlen($origin) > 230 || !preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?/?\z~iD', $origin)) {
        throw new ShZhangyueError(1100, 503, 'not_configured', '接口暂不可用');
    }
    $origin = rtrim($origin, '/');
    if (preg_match('~\Ahttps?://~i', $image) && filter_var($image, FILTER_VALIDATE_URL)) {
        $cover = $image;
    } elseif ($image !== '' && !str_starts_with($image, '//') && !preg_match('~[:\\x00-\\x20\\\\]~', $image)) {
        $cover = $origin . '/' . ltrim($image, '/');
    } else {
        $cover = '';
    }
    return $cover !== '' && mb_strlen($cover, 'UTF-8') <= 256 ? $cover : $origin . '/uploads/empty.jpg';
}

function sh_zhangyue_date(?string ...$dates): string
{
    foreach ($dates as $date) {
        if (!preg_match('/\A([1-9][0-9]{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.\d{1,6})?\z/D', (string) $date, $matches)) {
            continue;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $matches[1], new DateTimeZone('Asia/Shanghai'));
        if ($parsed !== false && $parsed->format('Y-m-d H:i:s') === $matches[1]) {
            return $matches[1];
        }
    }
    return '1970-01-01 00:00:00';
}

/** Read inline prose and this chapter's legacy local storage without invoking the crawler or writing a cache. */
function sh_zhangyue_body(string $value, int $bookId, int $chapterId, string $storageRoot): string
{
    $reference = trim($value);
    $path = '';
    $unavailable = static fn(): ShZhangyueError => new ShZhangyueError(1100, 503, 'chapter_unavailable', '章节正文暂不可用');
    if (preg_match('~\A[0-9]{4}(?:/[0-9]{1,2}){1,3}/([a-f0-9]{32})\z~iD', $reference, $m)) {
        if (strtolower($m[1]) !== md5((string) $chapterId)) {
            throw $unavailable();
        }
        $path = '/dynamic/htmltxt/' . $reference . '.txt';
    } elseif (preg_match('/\A\{697\}([0-9]+),([0-9]+)\z/D', $reference, $m)) {
        if ($m[1] !== (string) $bookId || $m[2] !== (string) $chapterId) {
            throw $unavailable();
        }
        $path = '/files/article/txt/' . intdiv($bookId, 1000) . '/' . $bookId . '/' . $chapterId . '.txt';
    } elseif (preg_match('~\A(?:https?:)?//\S+\z~iD', $reference)) {
        throw $unavailable();
    }
    if ($path !== '') {
        $root = realpath($storageRoot);
        $resolved = $root !== false ? realpath($root . $path) : false;
        if ($resolved === false || !str_starts_with($resolved, rtrim($root, '/') . '/') || !is_file($resolved) || !is_readable($resolved)) {
            throw $unavailable();
        }
        $value = file_get_contents($resolved, false, null, 0, 8 * 1024 * 1024 + 1);
        if ($value === false || strlen($value) > 8 * 1024 * 1024) {
            throw $unavailable();
        }
    }
    if (!mb_check_encoding($value, 'UTF-8')) {
        $encoding = mb_detect_encoding($value, ['GB18030', 'GBK', 'GB2312'], true);
        if (!$encoding) {
            throw $unavailable();
        }
        $value = mb_convert_encoding($value, 'UTF-8', $encoding);
    }
    $value = str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;
    $body = sh_channel_distribution_plain_text($value);
    if ($body === '') {
        throw $unavailable();
    }
    return $body;
}
