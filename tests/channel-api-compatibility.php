<?php
declare(strict_types=1);

function channelApiCompatCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function channelApiCompatGitHead(string $repoRoot, string $route): string
{
    $pipes = [];
    $process = proc_open(
        ['git', 'show', 'HEAD:' . $route],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $repoRoot
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot read HEAD route source: ' . $route);
    }
    fclose($pipes[0]);
    $source = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($source)) {
        throw new RuntimeException(
            'Cannot load HEAD route source: ' . $route . ' stderr_sha256=' . hash('sha256', (string) $errors)
        );
    }
    return $source;
}

function channelApiCompatWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
        throw new RuntimeException('Cannot write synthetic route fixture.');
    }
}

function channelApiCompatRun(string $fixtureRoot, string $route, array $get, array $post, string $mode): array
{
    $routePath = $fixtureRoot . DIRECTORY_SEPARATOR . $route;
    $bootstrapPath = $fixtureRoot . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $code = 'if (getenv("ADMIN_V2_DSN") !== false || getenv("ADMIN_V2_DB_USER") !== false || getenv("ADMIN_V2_DB_PASSWORD") !== false || getenv("ADMIN_V2_LEGACY_DSN") !== false) { fwrite(STDERR, "unexpected DB environment"); exit(91); }';
    $code .= '$_GET = ' . var_export($get, true) . ';';
    $code .= '$_POST = ' . var_export($post, true) . ';';
    $code .= '$GLOBALS["channelApiCompatMode"] = ' . var_export($mode, true) . ';';
    $code .= '$_SERVER["REMOTE_ADDR"] = "198.51.100.77";';
    $code .= '$_SERVER["HTTP_USER_AGENT"] = "synthetic-compatibility-test";';
    $code .= 'require ' . var_export($bootstrapPath, true) . ';';
    $code .= 'require ' . var_export($routePath, true) . ';';

    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $fixtureRoot,
        ['ADMIN_V2_AUDIT_DSN' => '']
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot launch synthetic route process: ' . $route);
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [
        'exit_code' => $exitCode,
        'stdout' => is_string($output) ? $output : '',
        'stderr' => is_string($errors) ? $errors : '',
    ];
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
            if (!unlink($path)) {
                throw new RuntimeException('Cannot remove a compatibility fixture file.');
            }
        } elseif ($entry->isDir() && !rmdir($path)) {
            throw new RuntimeException('Cannot remove a compatibility fixture directory.');
        }
    }
    if (!rmdir($realRoot)) {
        throw new RuntimeException('Cannot remove the verified compatibility fixture root.');
    }
}

$routes = [
    'api/list.php',
    'api/book.php',
    'api/chapter.php',
    'api/article.php',
    'api/hy/getBookList.php',
    'api/hy/getBookInfo.php',
    'api/hy/getChapterList.php',
    'api/hy/getChapterInfo.php',
];
$repoRoot = dirname(__DIR__);
$headSources = [];
$currentSources = [];
foreach ($routes as $route) {
    $headSources[$route] = channelApiCompatGitHead($repoRoot, $route);
    $current = file_get_contents($repoRoot . DIRECTORY_SEPARATOR . $route);
    channelApiCompatCheck(is_string($current), 'Cannot read current route source: ' . $route);
    $currentSources[$route] = $current;
}

$fakeBootstrap = <<<'PHP'
<?php
declare(strict_types=1);

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', __DIR__);
}
date_default_timezone_set('Asia/Shanghai');

final class ChannelApiCompatDsql
{
    public function __construct(private string $mode)
    {
    }

    public function one(string $sql, int $kind = 1): array
    {
        $query = strtolower($sql);
        if (str_contains($query, 'count(*)')) {
            return ['count(*)' => $this->mode === 'empty' ? 0 : 2];
        }
        if (str_contains($query, 'select * from ay_content')) {
            return $this->mode === 'empty' ? [] : [
                'id' => 31,
                'status' => 1,
                'title' => 'Synthetic "Book" title',
                'author' => 'Synthetic author',
                'description' => '<p>&ldquo;旧稿&#8221;&nbsp;A &amp; B</p><div>&amp;ldquo;双层&rdquo;<br>&quot;引号&quot;&bsol;&LT;示例&GT;</div>',
                'subtitle' => 1,
                'ico' => 'https://synthetic.invalid/cover.png',
                'scode' => 8,
                'tags' => 'synthetic-tag',
                'update_time' => '2024-03-04 05:06:07',
                'subscode' => 321,
            ];
        }
        if (str_contains($query, 'select status from ay_content')) {
            return ['status' => 1];
        }
        if (str_contains($query, 'select update_time from ay_content')) {
            return ['update_time' => '2024-03-04 05:06:07'];
        }
        if (str_contains($query, 'select title,update_time from ay_content')) {
            return ['title' => 'Synthetic "Book" title', 'update_time' => '2024-03-04 05:06:07'];
        }
        if (str_contains($query, 'ay_content_sort')) {
            return ['name' => 'Synthetic "Category"'];
        }
        if (str_contains($query, 'select xid,xtitle from ay_article')) {
            return ['xid' => 91, 'xtitle' => 'Synthetic "Chapter"'];
        }
        if (str_contains($query, 'select xid from ay_article')) {
            return $this->mode === 'empty' ? [] : ['xid' => 91];
        }
        if (str_contains($query, 'select xtitle,content from ay_article')) {
            return $this->mode === 'empty' ? [] : [
                'xtitle' => 'Synthetic "Chapter"',
                'content' => 'Synthetic chapter body with "quotes".',
            ];
        }
        if (str_contains($query, 'select xtitle from ay_article')) {
            return ['xtitle' => 'Synthetic "Chapter"'];
        }
        return [];
    }

    public function all(string $sql, int $kind = 1): array
    {
        if ($this->mode === 'empty') {
            return [];
        }
        $query = strtolower($sql);
        if (str_contains($query, 'ay_article')) {
            return [['xid' => 91], ['xid' => 92]];
        }
        if (str_contains($query, 'ay_content')) {
            return [['id' => 31], ['id' => 32]];
        }
        return [];
    }
}

$dsql = new ChannelApiCompatDsql((string) ($GLOBALS['channelApiCompatMode'] ?? 'success'));

function gpvar(string $name): string
{
    $value = isset($_POST[$name]) ? $_POST[$name] : ($_GET[$name] ?? '');
    return is_scalar($value) ? (string) $value : '';
}

function ico($path, $size = 1): string
{
    return (string) $path;
}

function sbyouNet_Body($chapterId, $content): string
{
    return (string) $content;
}
PHP;

$fakeBase = <<<'PHP'
<?php
$secret_ = 'synthetic-classic-sign';
$sign_ = 'synthetic-hy-sign';
$qudao = 2;
$uid = 42;
$pcbaseall = 'https://synthetic.invalid/';
$onepagenum = 10;
$free_chapter = 1;
$catarr = [8 => '4,7'];
PHP;

$tempParent = realpath(sys_get_temp_dir());
channelApiCompatCheck(is_string($tempParent), 'Cannot resolve the system temporary directory.');
$tempRoot = $tempParent . DIRECTORY_SEPARATOR . 'channel-api-compat-' . bin2hex(random_bytes(8));
channelApiCompatCheck(!file_exists($tempRoot) && !is_link($tempRoot), 'Compatibility fixture path already exists.');
channelApiCompatCheck(mkdir($tempRoot, 0700), 'Cannot create a private compatibility fixture root.');
$verifiedTempRoot = realpath($tempRoot);
channelApiCompatCheck(is_string($verifiedTempRoot) && $verifiedTempRoot === $tempRoot, 'Compatibility fixture root did not resolve as expected.');

try {
    $fixtureRoots = [
        'head' => $tempRoot . DIRECTORY_SEPARATOR . 'head',
        'current' => $tempRoot . DIRECTORY_SEPARATOR . 'current',
    ];
    foreach ($fixtureRoots as $label => $fixtureRoot) {
        foreach (['api', 'api/hy'] as $directory) {
            $path = $fixtureRoot . DIRECTORY_SEPARATOR . $directory;
            channelApiCompatCheck(mkdir($path, 0700, true), 'Cannot create synthetic API fixture directory.');
            channelApiCompatWrite($path . DIRECTORY_SEPARATOR . 'base.inc.php', $fakeBase);
        }
        channelApiCompatWrite($fixtureRoot . DIRECTORY_SEPARATOR . 'bootstrap.php', $fakeBootstrap);
        foreach ($routes as $route) {
            $source = $label === 'head' ? $headSources[$route] : $currentSources[$route];
            channelApiCompatWrite($fixtureRoot . DIRECTORY_SEPARATOR . $route, $source);
        }
        channelApiCompatCheck(mkdir($fixtureRoot . '/include', 0700), 'Cannot create synthetic include directory.');
        foreach (['channel-audit.php', 'book-description.fun.php'] as $name) {
            $helper = realpath($repoRoot . '/include/' . $name);
            channelApiCompatCheck(is_string($helper) && symlink($helper, $fixtureRoot . '/include/' . $name),
                'Cannot link required read-only helper: ' . $name);
        }
    }

    $specs = [
        'api/list.php' => ['secret' => 'classic', 'params' => [], 'missing' => null],
        'api/book.php' => ['secret' => 'classic', 'params' => ['bookId' => '31'], 'missing' => 'bookId'],
        'api/chapter.php' => ['secret' => 'classic', 'params' => ['bookId' => '31'], 'missing' => 'bookId'],
        'api/article.php' => ['secret' => 'classic', 'params' => ['bookId' => '31', 'chapterId' => '91'], 'missing' => 'chapterId'],
        'api/hy/getBookList.php' => ['secret' => 'hy', 'params' => [], 'missing' => null],
        'api/hy/getBookInfo.php' => ['secret' => 'hy', 'params' => ['bookid' => '31'], 'missing' => 'bookid'],
        'api/hy/getChapterList.php' => ['secret' => 'hy', 'params' => ['bookid' => '31'], 'missing' => 'bookid'],
        'api/hy/getChapterInfo.php' => ['secret' => 'hy', 'params' => ['bookid' => '31', 'chapterid' => '91'], 'missing' => 'chapterid'],
    ];
    $successMarkers = [
        'api/list.php' => '"content": [',
        'api/chapter.php' => '"content": [{"bookId":',
        'api/article.php' => '"content": {"chapterName":',
        'api/hy/getBookList.php' => '"data": {"books":[',
        'api/hy/getChapterList.php' => '"data": {"volumes": [',
        'api/hy/getChapterInfo.php' => '"data": {',
    ];
    $caseCount = 0;
    foreach ($routes as $route) {
        $spec = $specs[$route];
        $signField = 'sign';
        $isHy = $spec['secret'] === 'hy';
        $correctSign = $spec['secret'] === 'hy' ? 'synthetic-hy-sign' : 'synthetic-classic-sign';
        $successCode = $isHy ? 1 : 200;
        $authFailureCode = $isHy ? 500 : 303;
        $missingCode = $spec['missing'] === null ? $authFailureCode : ($isHy ? 500 : 302);
        $valid = [$signField => $correctSign] + $spec['params'];
        $badSign = $valid;
        $badSign[$signField] = 'synthetic-invalid-sign';
        $missing = $valid;
        if ($spec['missing'] === null) {
            unset($missing[$signField]);
            $missingName = 'missing-sign';
        } else {
            unset($missing[$spec['missing']]);
            $missingName = 'missing-' . $spec['missing'];
        }
        $cases = [
            ['name' => 'success', 'mode' => 'success', 'get' => $valid, 'post' => [], 'code' => $successCode],
            ['name' => 'empty', 'mode' => 'empty', 'get' => $valid, 'post' => [], 'code' => $isHy ? 500 : 200],
            ['name' => 'signature-failure', 'mode' => 'success', 'get' => $badSign, 'post' => [], 'code' => $authFailureCode],
            ['name' => $missingName, 'mode' => 'success', 'get' => $missing, 'post' => [], 'code' => $missingCode],
            ['name' => 'post-sign-precedence', 'mode' => 'success', 'get' => $valid, 'post' => ['sign' => 'synthetic-invalid-sign'], 'code' => $authFailureCode],
        ];

        foreach ($cases as $case) {
            $head = channelApiCompatRun($fixtureRoots['head'], $route, $case['get'], $case['post'], $case['mode']);
            $current = channelApiCompatRun($fixtureRoots['current'], $route, $case['get'], $case['post'], $case['mode']);
            if ($head['exit_code'] !== 0 || $current['exit_code'] !== 0) {
                throw new RuntimeException(
                    'Route process failed route=' . $route . ' case=' . $case['name']
                    . ' head_stderr_sha256=' . hash('sha256', $head['stderr'])
                    . ' current_stderr_sha256=' . hash('sha256', $current['stderr'])
                );
            }
            $bookDetails = in_array($route, ['api/book.php', 'api/hy/getBookInfo.php'], true);
            if ($bookDetails && $case['name'] === 'success') {
                // Audit is intentionally offline. A missing isolated audit DSN is the only expected diagnostic.
                channelApiCompatCheck(in_array(trim($current['stderr']), ['', '渠道审计失败：RuntimeException (0)'], true),
                    'Unexpected diagnostic in synthetic route: ' . $route . ' ' . $current['stderr']);
                $actual = json_decode($current['stdout'], true, 16, JSON_THROW_ON_ERROR);
                $intro = '“旧稿”A&B“双层”"引号"\\<示例>';
                $date = '2024-03-04 05:06:07';
                $epoch = (string) (new DateTimeImmutable($date, new DateTimeZone('Asia/Shanghai')))->getTimestamp();
                $update = $isHy ? $epoch . substr($epoch, -3) : $date;
                $expected = $isHy ? [
                    'id'=>31,'name'=>'Synthetic "Book" title','author'=>'Synthetic author','authorId'=>31,
                    'introduce'=>$intro,'group'=>7,'sort'=>4,'tags'=>'synthetic-tag',
                    'icon'=>'https://synthetic.invalid/cover.png','ico_base64'=>'','finish'=>1,'isbn'=>'',
                    'finishTime'=>$update,'updateTime'=>$update,
                ] : [
                    'authorPename'=>'Synthetic author','bookId'=>31,'bookName'=>'Synthetic "Book" title','bookStatus'=>1,
                    'categoryId'=>8,'categoryName'=>'Synthetic "Category"','coverImageUrl'=>'https://synthetic.invalid/cover.png',
                    'coverImageBase64'=>'','introduction'=>$intro,'keyWord'=>'synthetic-tag','lastUpdateChapterName'=>'Synthetic "Chapter"',
                    'lastUpdateChapterDate'=>$update,'wordCount'=>321,
                    'chapterUrl'=>'https://synthetic.invalid/api/chapter.php?bookId=31&uid=42&sign=synthetic-classic-sign',
                ];
                channelApiCompatCheck($actual === ['code'=>$successCode,($isHy?'data':'content')=>$expected,'msg'=>'success'],
                    'Changed field names, field types, timestamps or text content: ' . $route);
                ++$caseCount;
                continue;
            }
            if ($head['stdout'] !== $current['stdout']) {
                throw new RuntimeException(
                    'Response bytes differ route=' . $route . ' case=' . $case['name']
                    . ' head_sha256=' . hash('sha256', $head['stdout'])
                    . ' current_sha256=' . hash('sha256', $current['stdout'])
                );
            }
            $expectedPrefix = '{"code": ' . $case['code'] . ',';
            if (!str_starts_with($head['stdout'], $expectedPrefix)) {
                throw new RuntimeException(
                    'Synthetic case did not reach its expected envelope route=' . $route . ' case=' . $case['name']
                    . ' stdout_sha256=' . hash('sha256', $head['stdout'])
                );
            }
            if ($case['name'] === 'success' && !str_contains($head['stdout'], $successMarkers[$route])) {
                throw new RuntimeException(
                    'Synthetic success fixture did not return an item route=' . $route . ' case=' . $case['name']
                    . ' stdout_sha256=' . hash('sha256', $head['stdout'])
                );
            }
            $emptyMarker = $isHy ? '"data": ""' : '"content": ""';
            if ($case['name'] === 'empty' && !str_contains($head['stdout'], $emptyMarker)) {
                throw new RuntimeException(
                    'Synthetic empty fixture did not return the empty envelope route=' . $route . ' case=' . $case['name']
                    . ' stdout_sha256=' . hash('sha256', $head['stdout'])
                );
            }
            $caseCount++;
        }
    }

    fwrite(STDOUT, 'PASS channel API contracts and synopsis JSON: ' . count($routes) . ' routes, ' . $caseCount . " cases\n");
} finally {
    channelApiCompatRemoveTree($verifiedTempRoot);
}
