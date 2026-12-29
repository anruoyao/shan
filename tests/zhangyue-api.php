<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class ZyFailure extends RuntimeException
{
}

function zyCheck(bool $condition, string $case): void
{
    if (!$condition) {
        throw new ZyFailure($case);
    }
}

/** No parent constructor or DSN: all rows and queries stay in memory. */
final class ZyFixture extends PDO
{
    public array $books = [];
    public array $articles = [];
    public array $dateColumns = ['first_published_at'];
    public int $connections = 0;
    public int $articleReads = 0;
    public bool $unexpectedQuery = false;
    public bool $revokeBeforeArticleRead = false;
    public bool $fail = false;

    public function __construct()
    {
        foreach ([31, 32, 33, 34, 35] as $id) {
            $this->books[$id] = [
                'id' => (string) $id, 'title' => '作品' . $id, 'author' => '虚构作者',
                'description' => '第一行 &amp; 第二行', 'tags' => '标签甲,标签乙', 'keywords' => '关键词',
                'subtitle' => '1', 'ico' => '/uploads/fixture.jpg', 'scode' => '8', 'gid' => '1',
                'update_time' => '2025-04-02 03:04:05',
                'mcode' => $id === 35 ? '19' : '18',
                'status' => $id === 33 ? '0' : '1', 'sq_6' => $id === 34 ? '0' : '1',
            ];
        }
        $this->books[32]['ico'] = '';
        $this->books[32]['subtitle'] = '2';
        foreach ([[31, 90], [31, 8], [31, 20], [31, 3], [33, 40], [34, 50], [35, 60]] as [$id, $xid]) {
            $this->articles[] = [
                'id' => (string) $id, 'xid' => (string) $xid, 'xtitle' => '章节' . $xid,
                'content' => "正文{$xid}\r\n第二行\r第三行\n末行",
                'first_published_at' => $xid === 90 ? null : '2024-02-03 04:05:06',
                'status' => $xid === 8 ? '0' : '1',
            ];
        }
    }

    public function connect(): PDO
    {
        ++$this->connections;
        return $this;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->fail) {
            throw new PDOException('fixture-diagnostic SELECT private data');
        }
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)));
        return new ZyStatement($this, $sql);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $show = "showcolumnsfromay_articlewherefieldin('first_published_at','create_time','created_at','updated_at')";
        if (strtolower(preg_replace('/\s+/', '', $query)) !== $show) {
            $this->unexpectedQuery = true;
            throw new LogicException('Unexpected metadata query');
        }
        $rows = array_map(static fn(string $name): array => ['Field' => $name], $this->dateColumns);
        return new ZyStatement($this, $query, $rows);
    }

    public function select(string $sql, array $params): array
    {
        if ($sql === 'select id,title from ay_content where status=1 and sq_6=1 and mcode=18 order by id desc' && !$params) {
            $rows = array_filter($this->books, static fn(array $book): bool =>
                $book['mcode'] === '18' && $book['status'] === '1' && $book['sq_6'] === '1');
            return array_reverse($rows);
        }
        if (preg_match('/^select [a-z0-9_, ]+ from ay_content where id=\? and mcode=18 limit 1$/D', $sql) && count($params) === 1) {
            $book = $this->books[$params[0]] ?? null;
            return $book && $book['mcode'] === '18' ? [$book] : [];
        }
        if ($sql === 'select scode,pcode,name from ay_content_sort where scode=? limit 1' && count($params) === 1) {
            return match ((string) $params[0]) {
                '8' => [['scode' => '8', 'pcode' => '2', 'name' => '子类']],
                '2' => [['scode' => '2', 'pcode' => '0', 'name' => '父类']],
                default => [],
            };
        }
        $visible = ' from ay_article a inner join ay_content b on b.id=a.id and b.status=1 and b.sq_6=1 and b.mcode=18 where a.id=? and a.status=1';
        $dates = implode('', array_map(static fn(string $column): string => ',a.' . $column, $this->dateColumns));
        $list = 'select a.xid,a.xtitle' . $dates . $visible . ' order by a.xid asc';
        $detail = 'select a.xid,a.xtitle,a.content' . $dates . $visible . ' and a.xid=? limit 1';
        $charge = preg_match('/^select a\.xid' . preg_quote($visible, '/') . ' order by a\.xid asc limit 1 offset (\d+)$/D', $sql, $match);
        if (($sql === $list || $charge || $sql === $detail) && count($params) === ($sql === $detail ? 2 : 1)) {
            ++$this->articleReads;
            if ($this->revokeBeforeArticleRead) {
                $this->books[$params[0]]['sq_6'] = '0';
            }
            $book = $this->books[$params[0]];
            if ($book['mcode'] !== '18' || $book['status'] !== '1' || $book['sq_6'] !== '1') {
                return [];
            }
            $rows = array_values(array_filter($this->articles, static fn(array $article): bool =>
                $article['id'] === (string) $params[0] && $article['status'] === '1'
                && (!isset($params[1]) || $article['xid'] === (string) $params[1])));
            usort($rows, static fn(array $a, array $b): int => $a['xid'] <=> $b['xid']);
            return $charge ? array_slice($rows, (int) $match[1], 1) : $rows;
        }
        $this->unexpectedQuery = true;
        throw new LogicException('Unexpected fixture query');
    }
}

final class ZyStatement extends PDOStatement
{
    public function __construct(private ZyFixture $db, private string $sql, private array $rows = [])
    {
    }

    public function execute(?array $params = null): bool
    {
        $rows = $this->db->select($this->sql, $params ?? []);
        $columns = explode(',', substr($this->sql, 7, strpos($this->sql, ' from ') - 7));
        $this->rows = array_map(static function (array $row) use ($columns): array {
            $projected = [];
            foreach ($columns as $column) {
                $column = str_replace('a.', '', trim($column));
                $projected[$column] = $row[$column];
            }
            return $projected;
        }, $rows);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return array_shift($this->rows) ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return array_values($this->fetch() ?: [])[$column] ?? false;
    }
}

final class ZyClient
{
    public array $config;
    public int $tested = 0;

    public function __construct(public ZyFixture $db)
    {
        $temp = realpath(sys_get_temp_dir());
        zyCheck($temp !== false, 'Missing fixture directory');
        $this->config = [
            'enabled' => true,
            'client_id' => 'fixture-' . bin2hex(random_bytes(8)),
            'client_secret' => bin2hex(random_bytes(32)),
            'origin' => 'https://fixture.invalid',
            'storage_root' => $temp . '/zy-fixture-' . bin2hex(random_bytes(16)),
            'free_chapters' => 1,
            'category_map' => [],
        ];
    }

    public function sign(string ...$ids): array
    {
        $id = $this->config['client_id'];
        return ['client_id' => $id, 'sign' => md5($id . $this->config['client_secret'] . implode('', $ids))];
    }

    public function request(
        string $path,
        array $query,
        int $status = 200,
        int $code = 0,
        bool $connect = true,
        string $method = 'GET',
        array $overrides = [],
        ?string $message = null
    ): array {
        $case = $method . ' ' . $path . ' (case ' . ++$this->tested . ')';
        $before = $this->db->connections;
        [$actual, $body] = sh_zhangyue_response(
            $method, $path, $method === 'GET' ? $query : [], $method === 'POST' ? $query : [],
            $overrides + $this->config, [$this->db, 'connect']
        );
        zyCheck($this->db->connections === $before + (int) $connect, "$case unexpected database access");
        zyCheck(!$this->db->unexpectedQuery, "$case unexpected SQL");
        zyCheck($actual === $status, "$case HTTP $actual, expected $status");
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        zyCheck(json_decode($json, true, 512, JSON_THROW_ON_ERROR) === $body, "$case JSON round trip");
        if ($code !== 0) {
            $legacy = str_ends_with($path, '.php');
            $message ??= match ($code) {
                1000 => 'client_id 为空',
                1001 => '无效的 client_id',
                1002 => '签名校验失败',
                1003 => $status === 405 ? '不支持的请求方法' : ($status === 404 ? '接口不存在' : '参数错误或缺少'),
                1004 => '书籍未授权',
                1100 => '接口暂不可用',
                2003 => '查无此书',
            };
            $expected = $legacy ? ['data' => '', 'errno' => $code, 'errmsg' => $message]
                : ['error_code' => $code, 'error' => $message];
            zyCheck($body === $expected, "$case expected error $code ($message)");
        }
        return $body;
    }
}

function zyCheckConfig(ZyClient $client): void
{
    $credentialFile = tempnam(sys_get_temp_dir(), 'zy-credential-fixture-');
    zyCheck($credentialFile !== false, 'Missing credential fixture file');
    chmod($credentialFile, 0600);
    $credentialSource = <<<'PHP'
<?php
$client_id_ = 'fixture-issued-id';
$secret_ = 'fixture-issued-secret';
PHP;
    zyCheck(file_put_contents($credentialFile, $credentialSource) !== false,
        'Cannot create synthetic issued-credential fixture');
    putenv('SH_ZHANGYUE_ENABLED=1');
    putenv('SH_ZHANGYUE_CREDENTIALS_FILE=' . $credentialFile);
    $credentials = sh_zhangyue_config();
    zyCheck($credentials['client_id'] === 'fixture-issued-id' && $credentials['client_secret'] === 'fixture-issued-secret',
        'The existing channel credential file must be reusable without copying its secret');
    putenv('SH_ZHANGYUE_ENABLED');
    putenv('SH_ZHANGYUE_CREDENTIALS_FILE');
    unlink($credentialFile);

    $readerConfig = ['dsn' => 'mysql:host=fixture;dbname=fixture;charset=utf8mb4', 'user' => 'fixture-reader',
        'password' => "fixture;$ with \\\"quotes\\\" and \\\\slash\nline"];
    $encodedReaderConfig = base64_encode(json_encode($readerConfig, JSON_THROW_ON_ERROR));
    putenv('SH_ZHANGYUE_READ_CONFIG_BASE64=' . $encodedReaderConfig);
    $reader = sh_zhangyue_config();
    zyCheck($reader['dsn'] === $readerConfig['dsn'] && $reader['user'] === $readerConfig['user']
        && $reader['password'] === $readerConfig['password'], 'base64 JSON DB settings preserve Nginx-special characters');
    putenv('SH_ZHANGYUE_READ_CONFIG_BASE64');

    $settings = [
        'SH_ZHANGYUE_ENABLED' => '1',
        'SH_ZHANGYUE_CLIENT_ID' => $client->config['client_id'],
        'SH_ZHANGYUE_CLIENT_SECRET' => $client->config['client_secret'],
    ];
    $books = $client->sign();
    $local = [
        'SH_ZHANGYUE_PUBLIC_ORIGIN' => $client->config['origin'],
        'SH_ZHANGYUE_STORAGE_ROOT' => $client->config['storage_root'],
    ];
    foreach ($settings + $local as $key => $value) {
        zyCheck(getenv($key) === false, 'Unexpected inherited fixture setting');
        putenv("$key=$value");
    }
    foreach ($settings as $key => $value) {
        putenv($key);
        $client->request('/books', $books, 503, 1100, false, overrides: sh_zhangyue_config());
        putenv("$key=$value");
    }
    foreach (['SH_ZHANGYUE_ENABLED' => 'true', 'SH_ZHANGYUE_FREE_CHAPTERS' => '-1', 'SH_ZHANGYUE_CATEGORY_MAP' => '{'] as $key => $invalid) {
        putenv("$key=$invalid");
        $client->request('/books', $books, 503, 1100, false, overrides: sh_zhangyue_config());
        putenv($key);
        if (isset($settings[$key])) {
            putenv("$key=$settings[$key]");
        }
    }
    $client->request('/books', $books, overrides: sh_zhangyue_config());
    foreach (array_keys($settings + $local) as $key) {
        putenv($key);
    }
}

function zyCheckLocalText(ZyClient $client): void
{
    $root = $client->config['storage_root'];
    $dirs = [$root];
    foreach (['files', 'article', 'txt', '0', '31'] as $segment) {
        $dirs[] = end($dirs) . '/' . $segment;
    }
    $file = end($dirs) . '/3.txt';
    $created = [];
    $chapter = $client->sign('31', '3');
    $inline = $client->db->articles[3]['content'];
    try {
        foreach ($dirs as $dir) {
            zyCheck(mkdir($dir, 0700) && realpath($dir) === $dir, 'Cannot create isolated chapter folder');
            $created[] = $dir;
        }
        $prose = "\xEF\xBB\xBF本地正文\r\n第二段";
        zyCheck(file_put_contents($file, $prose) === strlen($prose), 'Cannot write local chapter fixture');
        $client->db->articles[3]['content'] = '{697}31,3';
        $data = $client->request('/books/31/chapters/3', $chapter);
        zyCheck($data['content'] === "本地正文\n第二段", 'local chapter file, BOM and LF');
        $client->db->articles[3]['content'] = '{697}32,3';
        $client->request('/books/31/chapters/3', $chapter, 503, 1100, message: '章节正文暂不可用');
    } finally {
        $client->db->articles[3]['content'] = $inline;
        if (realpath($file) === $file) {
            unlink($file);
        }
        foreach (array_reverse($created) as $dir) {
            zyCheck(realpath($dir) === $dir && rmdir($dir), 'Cannot remove chapter fixture');
        }
    }
}

function zyCheckDateColumns(ZyClient $client): void
{
    $db = $client->db;
    $saved = $db->articles;
    $columns = $db->dateColumns;
    $dates = [
        'first_published_at' => '2024-01-01 00:00:00', 'create_time' => '2024-01-02 00:00:00',
        'created_at' => '2024-01-03 00:00:00', 'updated_at' => '2024-01-04 00:00:00',
    ];
    foreach ($db->articles as $index => $article) {
        $db->articles[$index] = $dates + $article;
    }
    $check = static function (string $expected, string $case) use ($client): void {
        $directory = $client->request('/books/31/chapters', $client->sign('31'));
        $chapter = $client->request('/books/31/chapters/3', $client->sign('31', '3'));
        zyCheck($directory[0]['create_time'] === $expected && $chapter['create_time'] === $expected, $case);
    };
    $db->dateColumns = array_keys($dates);
    foreach ($dates as $field => $expected) {
        $check($expected, "chapter date priority: $field");
        $db->articles[3][$field] = null;
    }
    $check('2025-04-02 03:04:05', 'all chapter dates missing');
    $db->articles[3] = $dates + $db->articles[3];
    $db->dateColumns = ['updated_at'];
    $check($dates['updated_at'], 'legacy schema with only updated_at');
    $db->dateColumns = [];
    $check('2025-04-02 03:04:05', 'legacy schema without chapter date columns');
    $db->dateColumns = $columns;
    $db->articles = $saved;
}

function zyCheckDetailLengths(ZyClient $client): void
{
    $book = $client->db->books[31];
    $title = str_repeat('书', 256);
    $author = str_repeat('名', 256);
    $prefix = 'https://fixture.invalid/';
    $cover = $prefix . str_repeat('a', 256 - strlen($prefix));
    $client->db->books[31] = ['title' => $title, 'author' => $author, 'ico' => $cover] + $book;
    $detail = $client->request('/books/31', $client->sign('31'));
    zyCheck($detail['name'] === $title && $detail['author'] === $author && $detail['cover'] === $cover,
        'book detail fields at 256 characters');
    $client->db->books[31] = ['title' => $title . '续', 'author' => $author . '续', 'ico' => $cover . 'a'] + $book;
    $detail = $client->request('/books/31', $client->sign('31'));
    zyCheck($detail['name'] === $title && $detail['author'] === $author && $detail['cover'] === $prefix . 'uploads/empty.jpg',
        'book detail truncates 257-character text but replaces an oversized cover');
    $client->db->books[31]['ico'] = substr($cover, strlen($prefix)) . 'a';
    $detail = $client->request('/books/31', $client->sign('31'));
    zyCheck($detail['cover'] === $prefix . 'uploads/empty.jpg', 'cover length includes configured origin');
    $client->db->books[31] = $book;
}

function zyRun(): void
{
    date_default_timezone_set('UTC');
    $db = new ZyFixture();
    $client = new ZyClient($db);
    $books = $client->sign();
    $book = $client->sign('31');
    $chapter = $client->sign('31', '3');
    zyCheckConfig($client);
    $routes = [
        '/books' => $books,
        '/books/31' => $book,
        '/books/31/chapters' => $book,
        '/books/31/chapters/3' => $chapter,
    ];
    foreach ($routes as $path => $params) {
        $client->request($path, [], 400, 1000, false);
        $client->request($path, ['client_id' => 'fixture-unknown'] + $params, 401, 1001, false);
        $client->request($path, ['client_id' => $params['client_id']], 401, 1002, false);
        $client->request($path, ['sign' => str_repeat('0', 32)] + $params, 401, 1002, false);
        $uppercase = strtoupper($params['sign']);
        if ($uppercase !== $params['sign']) {
            $client->request($path, ['sign' => $uppercase] + $params, 401, 1002, false);
        }
        $client->request($path, ['sign' => ['invalid']] + $params, 401, 1002, false);
        $client->request($path, $params, 405, 1003, false, 'POST');
        foreach ([['enabled' => false], ['client_id' => ''], ['client_secret' => ''], ['free_chapters' => false], ['category_map' => null]] as $disabled) {
            $client->request($path, $params, 503, 1100, false, 'GET', $disabled);
        }
    }
    $client->request('/books/31/chapters/3/extra', $chapter, 404, 1003, false);
    $client->request('/books', ['client_id' => ['invalid']] + $books, 401, 1001, false);
    $client->request('/books', $book, 401, 1002, false);
    $client->request('/books/31', $books, 401, 1002, false);
    $client->request('/books/31/chapters', $chapter, 401, 1002, false);
    $client->request('/books/31/chapters/3', $client->sign('3', '31'), 401, 1002, false);
    foreach (['0', 'abc', '031', '9223372036854775808', '99999999999999999999999999999999'] as $invalid) {
        $client->request('/books/' . $invalid, $client->sign($invalid), 400, 1003, false);
        $client->request('/books/31/chapters/' . $invalid, $client->sign('31', $invalid), 400, 1003, false);
    }

    $list = $client->request('/books', $books);
    zyCheck($list === [['id' => 32, 'name' => '作品32'], ['id' => 31, 'name' => '作品31']], 'visible books only');
    $details = $client->request('/books/31', $book);
    zyCheck($details === [
        'id' => 31, 'name' => '作品31', 'author' => '虚构作者', 'brief' => '第一行 & 第二行',
        'keywords' => '标签甲,标签乙', 'complete_status' => 'Y', 'cover' => 'https://fixture.invalid/uploads/fixture.jpg',
        'category' => '父类->子类', 'category_id' => '8', 'start_charge_chapter' => 2,
    ], 'book detail fields and one-based charge position');
    zyCheckDetailLengths($client);
    $empty = $client->request('/books/32', $client->sign('32'));
    zyCheck($empty['cover'] === 'https://fixture.invalid/uploads/empty.jpg' && $empty['complete_status'] === 'N'
        && $empty['start_charge_chapter'] === 0, 'missing cover, non-complete state and no published chapters');
    $mapped = $client->request('/books/31', $book, overrides: ['category_map' => ['8' => ['id' => '42', 'name' => '映射分类']]]);
    zyCheck($mapped['category_id'] === '42' && $mapped['category'] === '映射分类', 'category mapping');
    foreach ([[0, 1, 0], [1, 0, 1], [1, 2, 3], [1, 3, 0], [1, 4, 0], [-1, 1, 0]] as [$gid, $free, $expected]) {
        $db->books[31]['gid'] = (string) $gid;
        $price = $client->request('/books/31', $book, overrides: ['free_chapters' => $free]);
        zyCheck($price['start_charge_chapter'] === $expected, 'free chapter count and published charge boundary');
    }
    $db->books[31]['gid'] = '1';
    $directory = $client->request('/books/31/chapters', $book);
    zyCheck($directory === [
        ['id' => 3, 'name' => '章节3', 'create_time' => '2024-02-03 04:05:06'],
        ['id' => 20, 'name' => '章节20', 'create_time' => '2024-02-03 04:05:06'],
        ['id' => 90, 'name' => '章节90', 'create_time' => '2025-04-02 03:04:05'],
    ], 'public chapter order and timestamps');
    $text = $client->request('/books/31/chapters/3', $chapter);
    zyCheck($text === [
        'id' => 3, 'title' => '章节3', 'content' => "正文3\n第二行\n第三行\n末行",
        'create_time' => '2024-02-03 04:05:06',
    ], 'chapter detail and LF');
    $fallback = $client->request('/books/31/chapters/90', $client->sign('31', '90'));
    zyCheck($fallback['create_time'] === $directory[2]['create_time'], 'chapter update time fallback');
    $db->articles[0]['first_published_at'] = '2024-02-31 01:02:03';
    $invalidDate = $client->request('/books/31/chapters/90', $client->sign('31', '90'));
    zyCheck($invalidDate['create_time'] === $directory[2]['create_time'], 'invalid calendar date fallback');
    $db->articles[0]['first_published_at'] = null;
    zyCheck($client->request('/books/32/chapters', $client->sign('32')) === [], 'empty chapter list');
    zyCheckLocalText($client);
    zyCheckDateColumns($client);

    $legacy = [
        '/api/zy/books.php' => [$books, $list],
        '/api/zy/book.php' => [$book + ['book_id' => '31'], $details],
        '/api/zy/chapters.php' => [$book + ['book_id' => '31'], $directory],
        '/api/zy/chapter.php' => [$chapter + ['book_id' => '31', 'chapter_id' => '3'],
            ['id' => '3', 'title' => '章节3', 'content' => "正文3\r\n第二行\r\n第三行\r\n末行"] + $text],
    ];
    foreach ($legacy as $path => [$params, $expected]) {
        foreach (['GET', 'POST'] as $method) {
            zyCheck($client->request($path, $params, method: $method) === $expected, "$path $method compatibility");
        }
        $client->request($path, ['sign' => 'invalid'] + $params, 200, 1002, false);
        $client->request($path, $params, 503, 1100, false, overrides: ['enabled' => false]);
    }
    $client->request('/api/zy/book.php', $book, 200, 1003, false);
    $client->request('/api/zy/chapter.php', $book + ['book_id' => '31'], 200, 1003, false);

    $client->request('/books/31/chapters/8', $client->sign('31', '8'), 404, 2003, message: '查无此章节');
    $client->request('/books/32/chapters/3', $client->sign('32', '3'), 404, 2003, message: '查无此章节');
    $client->request('/api/zy/chapter.php', $client->sign('32', '3') + ['book_id' => '32', 'chapter_id' => '3'], 200, 2003);
    $db->revokeBeforeArticleRead = true;
    $client->request('/books/31/chapters/3', $chapter, 404, 2003, message: '查无此章节');
    $db->revokeBeforeArticleRead = false;
    zyCheck($client->request('/books', $books) === [$list[0]], 'revocation takes effect on next request');
    $reads = $db->articleReads;
    foreach ([31 => 3, 33 => 40, 34 => 50, 35 => 60, 999 => 1] as $id => $xid) {
        $unauthorized = $id === 31 || $id === 34;
        $status = $unauthorized ? 403 : 404;
        $code = $unauthorized ? 1004 : 2003;
        $client->request("/books/$id", $client->sign((string) $id), $status, $code);
        $client->request("/books/$id/chapters", $client->sign((string) $id), $status, $code);
        $client->request("/books/$id/chapters/$xid", $client->sign((string) $id, (string) $xid), $status, $code);
        $client->request('/api/zy/chapter.php', $client->sign((string) $id, (string) $xid)
            + ['book_id' => (string) $id, 'chapter_id' => (string) $xid], 200, 2003);
    }
    zyCheck($db->articleReads === $reads, 'no chapter reads before book authorization');
    $db->books[32]['sq_6'] = '0';
    zyCheck($client->request('/books', $books) === [], 'empty catalog');
    $db->fail = true;
    $client->request('/books', $books, 503, 1100);
    echo 'Zhangyue API: ' . $client->tested . " offline requests passed\n";
}

if (($argv[1] ?? '') === '--fixture') {
    require dirname(__DIR__) . '/include/zhangyue-channel.php';
    try {
        zyRun();
    } catch (ZyFailure $failure) {
        // Only the case descriptions written by this test may reach the parent on failure.
        fwrite(STDOUT, 'Fixture failed: ' . $failure->getMessage() . "\n");
        exit(1);
    }
    exit;
}

// Start without inherited partner/DB settings, and fail if any diagnostics escape.
$process = proc_open(
    [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'zend.exception_ignore_args=1', __FILE__, '--fixture'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, ['ADMIN_V2_AUDIT_DSN' => '']
);
zyCheck(is_resource($process), 'Cannot start isolated fixture');
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]);
$diagnostics = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exit = proc_close($process);
if ($exit !== 0 && preg_match('/\AFixture failed: [^\r\n]+\n\z/D', $output)) {
    fwrite(STDERR, $output);
    exit(1);
}
zyCheck($exit === 0, 'Fixture process failed unexpectedly');
zyCheck($diagnostics === "掌阅分发只读查询失败：PDOException\n", 'Unexpected diagnostic output');
zyCheck(preg_match('/\AZhangyue API: [1-9][0-9]* offline requests passed\n\z/D', $output) === 1, 'Unexpected fixture output');
echo $output;
