<?php
declare(strict_types=1);

function channelApiCompatCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function channelApiCompatWrite(string $path, string $contents): void
{
    channelApiCompatCheck(file_put_contents($path, $contents, LOCK_EX) === strlen($contents),
        'Cannot write synthetic route fixture.');
}

function channelApiCompatExpect(mixed $actual, mixed $expected, string $path): void
{
    if (!is_array($expected)) {
        channelApiCompatCheck($actual === $expected, $path . ': unexpected value or scalar type');
        return;
    }

    if (array_is_list($expected)) {
        channelApiCompatCheck(is_array($actual), $path . ': expected a JSON array');
    } else {
        channelApiCompatCheck($actual instanceof stdClass, $path . ': expected a JSON object');
        $actual = get_object_vars($actual);
    }
    channelApiCompatCheck(count($actual) === count($expected), $path . ': unexpected number of fields or items');
    foreach ($expected as $key => $value) {
        $field = $path . '.' . $key;
        channelApiCompatCheck(array_key_exists($key, $actual), $field . ': missing');
        channelApiCompatExpect($actual[$key], $value, $field);
    }
}

function channelApiCompatRun(string $root, string $route, string $case, array $get, array $post, string $mode): mixed
{
    $label = $route . ' / ' . $case;
    $code = <<<'PHP'
foreach (['ADMIN_V2_DSN', 'ADMIN_V2_LEGACY_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD', 'ADMIN_V2_AUDIT_DSN',
    'ADMIN_V2_AUDIT_DB_USER', 'ADMIN_V2_AUDIT_DB_PASSWORD', 'CHANNEL_AUDIT_HMAC_KEY'] as $name) {
    if (getenv($name) !== false) {
        fwrite(STDERR, 'Unexpected credential environment in compatibility fixture.');
        exit(91);
    }
}
PHP;
    $code .= '$_GET = ' . var_export($get, true) . ';';
    $code .= '$_POST = ' . var_export($post, true) . ';';
    $code .= '$fixtureMode = ' . var_export($mode, true) . ';';
    $code .= '$_SERVER["REMOTE_ADDR"] = "198.51.100.77";';
    $code .= 'require ' . var_export($root . '/bootstrap.php', true) . ';';
    $code .= 'try { require ' . var_export($root . '/' . $route, true) . '; }';
    $code .= 'catch (ChannelApiCompatQueryException $error) { fwrite(STDERR, "Fixture query: " . $error->getMessage() . "\n"); exit(92); }';

    // Only the copied entrypoint/helpers and generated fixture files are readable; do not inherit PHP ini or DB env.
    $process = proc_open(
        [PHP_BINARY, '-n', '-d', 'open_basedir=' . $root, '-d', 'allow_url_fopen=0',
            '-d', 'display_errors=stderr', '-d', 'zend.exception_ignore_args=1', '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        ['CHANNEL_API_COMPAT_FIXTURE' => '1']
    );
    channelApiCompatCheck(is_resource($process), $label . ': cannot launch synthetic route');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    channelApiCompatCheck(is_string($output) && is_string($errors), $label . ': cannot read route process output');
    $diagnostics = array_values(array_filter(explode("\n", trim($errors)),
        static fn (string $line): bool => !in_array($line, ['', '渠道审计失败：RuntimeException (0)'], true)));
    if ($exitCode === 92 && count($diagnostics) === 1 && str_starts_with($diagnostics[0], 'Fixture query: ')) {
        throw new RuntimeException($label . ': ' . $diagnostics[0]);
    }
    channelApiCompatCheck($exitCode === 0 && !$diagnostics,
        $label . ': unexpected process exit or diagnostic; exit=' . $exitCode . ' stderr_sha256=' . hash('sha256', $errors));
    try {
        return json_decode($output, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException($label . ': invalid JSON response', 0, $error);
    }
}

function channelApiCompatRemoveTree(string $root): void
{
    $realRoot = realpath($root);
    $realTemp = realpath(sys_get_temp_dir());
    if ($realRoot === false) {
        return;
    }
    if ($realTemp === false || $realRoot !== $root
        || !str_starts_with($realRoot, $realTemp . DIRECTORY_SEPARATOR)
        || !str_starts_with(basename($realRoot), 'channel-api-compat-')) {
        throw new RuntimeException('Refusing to remove an unverified compatibility fixture directory.');
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($realRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isLink() || $entry->isFile()) {
            channelApiCompatCheck(unlink($path), 'Cannot remove a compatibility fixture file.');
        } elseif ($entry->isDir()) {
            channelApiCompatCheck(rmdir($path), 'Cannot remove a compatibility fixture directory.');
        }
    }
    channelApiCompatCheck(rmdir($realRoot), 'Cannot remove the verified compatibility fixture root.');
}

$fixtureBootstrap = <<<'PHP'
<?php
declare(strict_types=1);

define('ROOT_PATH', __DIR__);
date_default_timezone_set('Asia/Shanghai');

final class ChannelApiCompatQueryException extends RuntimeException
{
}

final class ChannelApiCompatDsql
{
    private ?int $authorizedBook = null;
    private int $channel = 0;

    public function __construct(private array $tables, private string $mode)
    {
    }

    public function setChannel(int $channel): void
    {
        $this->channel = $channel;
    }

    public function one(string $sql, int $kind = 1): array
    {
        return $this->select($sql, $kind, true)[0] ?? [];
    }

    public function all(string $sql, int $kind = 1): array
    {
        return $this->select($sql, $kind, false);
    }

    /** Recognize only the read-only query subset used by these routes, then apply its actual predicates. */
    private function select(string $sql, int $kind, bool $one): array
    {
        if ($this->mode === 'no-query') {
            throw new ChannelApiCompatQueryException('rejected requests must not query the book or chapter tables');
        }
        $sql = strtolower(trim(preg_replace('/\s+/', ' ', $sql) ?? ''));
        if ($kind !== 1) {
            throw new ChannelApiCompatQueryException('expected a read-only row query');
        }
        if (str_contains($sql, ' from ay_content b left join ay_article a')) {
            return $this->selectAuthorizedChapters($sql, $one);
        }
        $pattern = '~\Aselect (?<columns>[*a-z_,]+) from (?<table>ay_content|ay_content_sort)'
            . '(?: force index\([a-z0-9_]+\))? where (?<where>[a-z0-9_= ]+?)'
            . '(?: order by (?<order>id|update_time) (?<direction>asc|desc))?'
            . '(?: limit (?<start>[0-9]+)(?:,(?<count>[0-9]+))?)?\z~';
        if (!preg_match($pattern, $sql, $parts, PREG_UNMATCHED_AS_NULL)) {
            throw new ChannelApiCompatQueryException('unexpected SQL or chapter query without a parent authorization join');
        }
        $filters = [];
        foreach (explode(' and ', $parts['where']) as $clause) {
            if (!preg_match('/\A(id|status|sq_[12]|scode)=([0-9]+)\z/', $clause, $predicate)
                || array_key_exists($predicate[1], $filters)) {
                throw new ChannelApiCompatQueryException('unexpected SQL predicate');
            }
            $filters[$predicate[1]] = (int) $predicate[2];
        }

        $table = $parts['table'];
        if ($table === 'ay_content' && (($filters['status'] ?? null) !== 1
            || ($filters['sq_' . $this->channel] ?? null) !== 1 || isset($filters['id']) !== $one)) {
            throw new ChannelApiCompatQueryException('book query must scope public books to the authenticated channel');
        }
        $columns = explode(',', $parts['columns']);
        $rows = array_values(array_filter($this->tables[$table], static function (array $row) use ($filters): bool {
            foreach ($filters as $column => $value) {
                if (($row[$column] ?? null) !== $value) {
                    return false;
                }
            }
            return true;
        }));
        if ($table === 'ay_content' && $this->mode === 'empty-catalog') {
            $rows = [];
        }
        if ($parts['order'] !== null) {
            $column = $parts['order'];
            $direction = $parts['direction'] === 'asc' ? 1 : -1;
            usort($rows, static fn (array $a, array $b): int => $direction * ($a[$column] <=> $b[$column]));
        }
        if ($parts['start'] !== null) {
            $offset = $parts['count'] === null ? 0 : (int) $parts['start'];
            $rows = array_slice($rows, $offset, (int) ($parts['count'] ?? $parts['start']));
        }
        if ($table === 'ay_content' && $one) {
            $this->authorizedBook = $rows[0]['id'] ?? null;
            if ($this->mode === 'revoke-after-book-check' && $this->authorizedBook !== null) {
                // Return the result of the first read, but revoke the grant in the live fixture before the next read.
                foreach ($this->tables['ay_content'] as $key => $book) {
                    if ($book['id'] === $this->authorizedBook) {
                        $this->tables['ay_content'][$key]['sq_' . $this->channel] = 0;
                        break;
                    }
                }
            }
        }
        return $columns === ['*'] ? $rows : array_map(
            static fn (array $row): array => array_intersect_key($row, array_flip($columns)),
            $rows
        );
    }

    /** A fresh parent grant in the same SELECT is required for every chapter read. */
    private function selectAuthorizedChapters(string $sql, bool $one): array
    {
        $pattern = '~\Aselect (?<columns>a\.xid(?:,\s*a\.xtitle)?|a\.xtitle,\s*a\.content|a\.\*,\s*'
            . '\(select p\.xid from ay_article p where p\.id\s*=\s*a\.id and p\.status\s*=\s*1 '
            . 'order by p\.xid asc limit (?<offset>[0-9]+),\s*1\) as first_paid_xid)'
            . ' from ay_content b left join ay_article a(?: force index\([a-z0-9_]+\))?'
            . ' on a\.id\s*=\s*b\.id and a\.status\s*=\s*1(?: and a\.xid\s*=\s*(?<chapter>[0-9]+))?'
            . ' where b\.id\s*=\s*(?<book>[0-9]+) and b\.status\s*=\s*1 and b\.sq_(?<channel>[12])\s*=\s*1'
            . '(?: order by a\.xid (?<order>asc|desc))?(?<limit> limit 1)?\z~';
        if (!preg_match($pattern, $sql, $parts, PREG_UNMATCHED_AS_NULL)) {
            throw new ChannelApiCompatQueryException('chapter SELECT must scope published chapters and recheck the parent grant');
        }

        $bookId = (int) $parts['book'];
        $chapterId = $parts['chapter'] === null ? null : (int) $parts['chapter'];
        $withPriceThreshold = $parts['offset'] !== null;
        $columns = $withPriceThreshold ? ['*'] : explode(',', str_replace(['a.', ' '], '', $parts['columns']));
        $readsBody = $withPriceThreshold || in_array('content', $columns, true);
        if ($this->authorizedBook !== $bookId || $this->channel !== (int) $parts['channel']
            || ($parts['limit'] !== null) !== $one || ($chapterId !== null) !== $readsBody
            || ($readsBody ? (!$one || $parts['order'] !== null) : $parts['order'] !== ($one ? 'desc' : 'asc'))) {
            throw new ChannelApiCompatQueryException('chapter SELECT does not match the authorized book, channel or read scope');
        }

        $currentGrant = false;
        foreach ($this->tables['ay_content'] as $book) {
            if ($book['id'] === $bookId && $book['status'] === 1 && $book['sq_' . $this->channel] === 1) {
                $currentGrant = true;
                break;
            }
        }
        if (!$currentGrant) {
            return [];
        }

        $published = array_values(array_filter($this->tables['ay_article'],
            static fn (array $row): bool => $row['id'] === $bookId && $row['status'] === 1));
        usort($published, static fn (array $a, array $b): int => $a['xid'] <=> $b['xid']);
        if ($chapterId !== null) {
            $rows = array_values(array_filter($published, static fn (array $row): bool => $row['xid'] === $chapterId));
        } else {
            $rows = $parts['order'] === 'desc' ? array_reverse($published) : $published;
        }
        // The left join retains a NULL chapter tuple when the authorized parent exists but no chapter matches.
        $rows = $rows ?: [['xid' => null, 'xtitle' => null, 'content' => null]];
        if ($withPriceThreshold) {
            $rows[0]['first_paid_xid'] = $rows[0]['xid'] === null ? null : ($published[(int) $parts['offset']]['xid'] ?? null);
            return $rows;
        }
        return array_map(static fn (array $row): array => array_intersect_key($row, array_flip($columns)), $rows);
    }
}

$dsql = new ChannelApiCompatDsql(require __DIR__ . '/tables.php', $fixtureMode);

function gpvar(string $name): string
{
    $value = $_POST[$name] ?? $_GET[$name] ?? '';
    return is_scalar($value) ? (string) $value : '';
}

function ico(string $path, int $size = 1): string
{
    return $path;
}

function sbyouNet_Body(int $chapterId, string $content): string
{
    return $content;
}
PHP;

$fixtureBase = <<<'PHP'
<?php
$secret_ = 'synthetic-classic-sign';
$sign_ = 'synthetic-hy-sign';
$qudao = __DIR__ === ROOT_PATH . '/api/hy' ? 1 : 2;
$dsql->setChannel($qudao);
$uid = 42;
$pcbaseall = 'https://synthetic.invalid/';
$onepagenum = 2;
$free_chapter = 1;
$catarr = [8 => '4,7'];
PHP;

$routes = [
    'api/list.php' => 'catalog',
    'api/book.php' => 'book',
    'api/chapter.php' => 'chapter-list',
    'api/article.php' => 'chapter',
    'api/hy/getBookList.php' => 'catalog',
    'api/hy/getBookInfo.php' => 'book',
    'api/hy/getChapterList.php' => 'chapter-list',
    'api/hy/getChapterInfo.php' => 'chapter',
];
$updateDate = '2024-03-04 05:06:07';
$otherUpdateDate = '2024-03-01 10:11:12';
$bookCreateDate = '2024-02-01 12:00:00';
$chapterPublishDate = '2024-02-03 04:05:06';
$paidChapterCreateDate = '2024-02-04 06:07:08';
$bookTitle = "合成的 \"作品\"\\路\n续行";
$author = "合成 \"作者\"\\笔\n名";
$category = '合成 "分类"';
$tag = '合成\题材';
$coverImage = 'https://synthetic.invalid/cover.png';
$chapterTitle = "首章 \"标题\"\\路\n下行";
$paidChapterTitle = '第二章 "付费"';
$chapterHtml = "<div id=\"bodybox\"><p>合成 \"正文\"\\路\n下行<br>甲 &amp; 乙</p><p>末行</p></div>";
$description = '<p>&ldquo;旧稿&#8221;&nbsp;A &amp; B</p><div>&amp;ldquo;双层&rdquo;<br>&quot;引号&quot;&bsol;&LT;示例&GT;</div>';
$bookDefaults = ['status' => 1, 'sq_1' => 1, 'sq_2' => 1, 'author' => $author, 'description' => $description,
    'subtitle' => 0, 'ico' => $coverImage, 'scode' => 8, 'tags' => $tag, 'subscode' => 321];
$chapterDefaults = ['status' => 1, 'content' => '<p>合成的一行。</p>'];
$tables = [
    'ay_content' => [
        ['id' => 35, 'title' => '合成空目录', 'update_time' => '0000-00-00 00:00:00', 'create_time' => $bookCreateDate] + $bookDefaults,
        ['id' => 31, 'title' => $bookTitle, 'update_time' => $updateDate, 'subtitle' => 1] + $bookDefaults,
        ['id' => 34, 'title' => '合成非公开', 'update_time' => $updateDate, 'status' => 0] + $bookDefaults,
        ['id' => 32, 'title' => '合成第二本', 'update_time' => $otherUpdateDate] + $bookDefaults,
        ['id' => 33, 'title' => '合成撤销授权', 'update_time' => $updateDate, 'sq_1' => 0, 'sq_2' => 0] + $bookDefaults,
    ],
    'ay_content_sort' => [['scode' => 8, 'name' => $category]],
    'ay_article' => [
        ['xid' => 97, 'id' => 31, 'xtitle' => '合成未发布尾章', 'status' => 0] + $chapterDefaults,
        ['xid' => 92, 'id' => 31, 'xtitle' => $paidChapterTitle, 'create_time' => $paidChapterCreateDate,
            'first_published_at' => '0000-00-00 00:00:00'] + $chapterDefaults,
        ['xid' => 89, 'id' => 31, 'xtitle' => '合成未发布首章', 'status' => 0] + $chapterDefaults,
        ['xid' => 93, 'id' => 32, 'xtitle' => '合成他书章'] + $chapterDefaults,
        ['xid' => 91, 'id' => 31, 'xtitle' => $chapterTitle, 'content' => $chapterHtml,
            'first_published_at' => $chapterPublishDate . '.123456'] + $chapterDefaults,
        ['xid' => 94, 'id' => 33, 'xtitle' => '合成未授权书章'] + $chapterDefaults,
        ['xid' => 95, 'id' => 34, 'xtitle' => '合成非公开书章'] + $chapterDefaults,
        ['xid' => 96, 'id' => 35, 'xtitle' => '合成空目录草稿', 'status' => 0] + $chapterDefaults,
    ],
];

$intro = '“旧稿”A&B“双层”"引号"\\<示例>';
$millis = static fn (string $date): int => (new DateTimeImmutable($date, new DateTimeZone('Asia/Shanghai')))->getTimestamp() * 1000;
$classicUrl = static fn (string $target, string $ids): string =>
    'https://synthetic.invalid/api/' . $target . '.php?' . $ids . '&uid=42&sign=synthetic-classic-sign';
$classicBooks = [
    ['bookId' => 31, 'bookName' => $bookTitle, 'bookUrl' => $classicUrl('book', 'bookId=31')],
    ['bookId' => 32, 'bookName' => '合成第二本', 'bookUrl' => $classicUrl('book', 'bookId=32')],
    ['bookId' => 35, 'bookName' => '合成空目录', 'bookUrl' => $classicUrl('book', 'bookId=35')],
];
$classicChapters = [
    ['bookId' => 31, 'chapterId' => 91, 'chapterIndex' => 1, 'chapterName' => $chapterTitle,
        'updateDate' => $updateDate, 'articleUrl' => $classicUrl('article', 'bookId=31&chapterId=91')],
    ['bookId' => 31, 'chapterId' => 92, 'chapterIndex' => 2, 'chapterName' => $paidChapterTitle,
        'updateDate' => $updateDate, 'articleUrl' => $classicUrl('article', 'bookId=31&chapterId=92')],
];
$hyBook = [
    'id' => 31, 'name' => $bookTitle, 'author' => $author, 'authorId' => 31, 'introduce' => $intro,
    'group' => 7, 'sort' => 4, 'tags' => $tag, 'icon' => $coverImage, 'ico_base64' => '',
    'finish' => 1, 'isbn' => '', 'finishTime' => $millis($updateDate), 'updateTime' => $millis($updateDate),
];

// Retain the legacy parsed fields, scalar types, URLs, and messages except for the agreed contract changes:
// HY empty collections now succeed, use integer chapter numbers and true epoch milliseconds, and deliver plain chapter text.
// Classic chapter content keeps its legacy paragraph CRLF conversion, now serialized correctly along with all other text.
$successPayloads = [
    'api/list.php' => $classicBooks,
    'api/book.php' => [
        'authorPename' => $author, 'bookId' => 31, 'bookName' => $bookTitle, 'bookStatus' => 1,
        'categoryId' => 8, 'categoryName' => $category, 'coverImageUrl' => $coverImage, 'coverImageBase64' => '',
        'introduction' => $intro, 'keyWord' => $tag, 'lastUpdateChapterName' => $paidChapterTitle,
        'lastUpdateChapterDate' => $updateDate, 'wordCount' => 321, 'chapterUrl' => $classicUrl('chapter', 'bookId=31'),
    ],
    'api/chapter.php' => [['bookId' => 31, 'chapterList' => $classicChapters]],
    'api/article.php' => [
        'chapterName' => $chapterTitle, 'chapterContent' => "合成 \"正文\"\\路\n下行<br>甲 &amp; 乙\r\n末行\r\n", 'updateDate' => $updateDate,
    ],
    'api/hy/getBookList.php' => ['books' => [['id' => 35], ['id' => 32], ['id' => 31]]],
    'api/hy/getBookInfo.php' => $hyBook,
    'api/hy/getChapterList.php' => ['volumes' => [[
        'volumeId' => 31, 'volumeTitle' => '正文', 'volumeNumber' => 1,
        'chapters' => [['chapterId' => 91, 'chapterNumber' => 1], ['chapterId' => 92, 'chapterNumber' => 2]],
    ]]],
    'api/hy/getChapterInfo.php' => [
        'id' => 91, 'name' => $chapterTitle, 'content' => "合成 \"正文\"\\路\n下行\n甲 & 乙\n末行",
        'publishTime' => $millis($chapterPublishDate) + 123, 'free' => 1,
    ],
];

$repoRoot = dirname(__DIR__);
$tempParent = realpath(sys_get_temp_dir());
channelApiCompatCheck(is_string($tempParent), 'Cannot resolve the system temporary directory.');
$tempRoot = $tempParent . DIRECTORY_SEPARATOR . 'channel-api-compat-' . bin2hex(random_bytes(8));
channelApiCompatCheck(!file_exists($tempRoot) && !is_link($tempRoot), 'Compatibility fixture path already exists.');
channelApiCompatCheck(mkdir($tempRoot, 0700), 'Cannot create a private compatibility fixture root.');
$verifiedTempRoot = realpath($tempRoot);
channelApiCompatCheck(is_string($verifiedTempRoot) && $verifiedTempRoot === $tempRoot, 'Fixture root did not resolve as expected.');

try {
    foreach (['api', 'api/hy', 'include'] as $directory) {
        channelApiCompatCheck(mkdir($tempRoot . '/' . $directory, 0700), 'Cannot create synthetic fixture directory.');
    }
    foreach (['api/base.inc.php', 'api/hy/base.inc.php'] as $base) {
        channelApiCompatWrite($tempRoot . '/' . $base, $fixtureBase);
    }
    channelApiCompatWrite($tempRoot . '/bootstrap.php', $fixtureBootstrap);
    channelApiCompatWrite($tempRoot . '/tables.php', '<?php return ' . var_export($tables, true) . ';');
    $fixtureSources = [...array_keys($routes), 'include/channel-audit.php', 'include/book-description.fun.php',
        'include/channel-distribution.fun.php'];
    foreach ($fixtureSources as $path) {
        channelApiCompatCheck(copy($repoRoot . '/' . $path, $tempRoot . '/' . $path), 'Cannot copy fixture source: ' . $path);
    }

    $caseCount = 0;
    foreach ($routes as $route => $scope) {
        $isHy = str_starts_with($route, 'api/hy/');
        $bookId = $isHy ? 'bookid' : 'bookId';
        $chapterId = $isHy ? 'chapterid' : 'chapterId';
        $sign = $isHy ? 'synthetic-hy-sign' : 'synthetic-classic-sign';
        $envelope = static fn (int $code, array|string $payload, string $msg): array =>
            ['code' => $code, ($isHy ? 'data' : 'content') => $payload, 'msg' => $msg];
        $success = static fn (array $payload): array => $envelope($isHy ? 1 : 200, $payload, 'success');
        $authError = $envelope($isHy ? 500 : 303, '', $isHy ? '身份验证错误' : '签名错误');
        $paramError = $envelope($isHy ? 500 : 302, '', $isHy ? '请求参数错误' : '参数格式错误');
        $unavailable = $envelope($isHy ? 500 : 200, '', $isHy ? '请求数据不存在' : '内容为空');
        $valid = ['sign' => $sign];
        if ($scope !== 'catalog') {
            $valid[$bookId] = '31';
        }
        if ($scope === 'chapter') {
            $valid[$chapterId] = '91';
        }
        $check = static function (string $case, array $expected, array $get, array $post = [], string $mode = 'normal')
            use ($tempRoot, $route, &$caseCount): void {
            $actual = channelApiCompatRun($tempRoot, $route, $case, $get, $post, $mode);
            channelApiCompatExpect($actual, $expected, $route . ' / ' . $case);
            ++$caseCount;
        };

        $expectedSuccess = $success($successPayloads[$route]);
        $check('success', $expectedSuccess, $valid);
        $badSign = ['sign' => 'synthetic-invalid-sign'] + $valid;
        $noSign = array_diff_key($valid, ['sign' => true]);
        $check('invalid-sign', $authError, $badSign, [], 'no-query');
        $check('missing-sign', $authError, $noSign, [], 'no-query');
        $check('POST-sign-takes-precedence', $authError, $valid, ['sign' => $badSign['sign']], 'no-query');
        $check('non-scalar-POST-sign', $authError, $valid, ['sign' => [$sign]], 'no-query');
        $check('valid-POST-overrides-GET-sign', $expectedSuccess, $badSign, ['sign' => $sign]);

        if ($scope === 'catalog') {
            $check('empty-catalog', $isHy ? $success(['books' => []]) : $unavailable, $valid, [], 'empty-catalog');
            if (!$isHy) {
                $check('second-page', $success([$classicBooks[2]]), $valid + ['page' => '2']);
                $check('empty-page', $unavailable, $valid + ['page' => '3']);
            }
            continue;
        }

        $check('missing-book-id', $paramError, array_diff_key($valid, [$bookId => true]), [], 'no-query');
        $check('invalid-book-id', $paramError, [$bookId => '31.5'] + $valid, [], 'no-query');
        $check('out-of-range-book-id', $paramError, [$bookId => str_repeat('9', 24)] + $valid, [], 'no-query');
        $check('non-scalar-POST-book-id', $paramError, $valid, [$bookId => ['31']], 'no-query');
        $check('zero-padded-book-id', $expectedSuccess, [$bookId => '00031'] + $valid);

        // Both denied books really exist and have published chapters. Deny at the book gate, before chapter SQL.
        $revoked = [$bookId => '33'] + ($scope === 'chapter' ? [$chapterId => '94'] : []);
        $hidden = [$bookId => '34'] + ($scope === 'chapter' ? [$chapterId => '95'] : []);
        $check('authorization-revoked', $unavailable, $revoked + $valid);
        $check('non-public-book', $unavailable, $hidden + $valid);
        $check('unknown-book', $unavailable, [$bookId => '300'] + $valid);

        if ($scope === 'book' && $isHy) {
            $serial = ['id' => 35, 'name' => '合成空目录', 'authorId' => 35, 'finish' => 0,
                'finishTime' => 0, 'updateTime' => $millis($bookCreateDate)] + $hyBook;
            $check('serial-book-time-fallback', $success($serial), [$bookId => '35'] + $valid);
        }
        if ($scope === 'chapter-list') {
            $check('authorized-book-with-no-published-chapters', $isHy ? $success(['volumes' => []]) : $unavailable,
                [$bookId => '35'] + $valid);
            if ($isHy) {
                // A revoked grant is not a successful empty volume list.
                $check('authorization-revoked-after-book-check', $unavailable, $valid, [], 'revoke-after-book-check');
            }
        }
        if ($scope === 'chapter') {
            $check('missing-chapter-id', $paramError, array_diff_key($valid, [$chapterId => true]), [], 'no-query');
            $check('invalid-chapter-id', $paramError, [$chapterId => '0'] + $valid, [], 'no-query');
            $check('cross-book-chapter', $unavailable, [$chapterId => '93'] + $valid);
            $check('unpublished-chapter', $unavailable, [$chapterId => '89'] + $valid);
            $check('unknown-chapter', $unavailable, [$chapterId => '999'] + $valid);
            if (!$isHy) {
                $check('authorization-revoked-after-book-check', $unavailable, $valid, [], 'revoke-after-book-check');
            }
            if ($isHy) {
                $check('paid-chapter-time-fallback', $success([
                    'id' => 92, 'name' => $paidChapterTitle, 'content' => '合成的一行。',
                    'publishTime' => $millis($paidChapterCreateDate), 'free' => 0,
                ]), [$chapterId => '92'] + $valid);
                $check('older-chapter-time-fallback', $success([
                    'id' => 93, 'name' => '合成他书章', 'content' => '合成的一行。',
                    'publishTime' => $millis($otherUpdateDate), 'free' => 1,
                ]), [$bookId => '32', $chapterId => '93'] + $valid);
            }
        }
    }

    fwrite(STDOUT, 'PASS channel API parsed contracts: ' . count($routes) . ' routes, ' . $caseCount . " cases\n");
} finally {
    channelApiCompatRemoveTree($verifiedTempRoot);
}
