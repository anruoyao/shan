<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('IS_INDEX', true);
define('ROOT_PATH', dirname(__DIR__));
define('SITE_DIR', '');

const PROFILE_REVIEW_LITERAL = "读完了 <b>晨光</b> &amp; &LT; \"双引号\" '单引号' \\ {括号} 📚";
const PROFILE_POST_TITLE = '讨论 <晨光> &lt; 字面符号';
const PROFILE_POST_BODY = "首行 <b>纯文字</b> &amp;\n次行 📚";

final class PublicProfileResponse extends RuntimeException
{
    public function __construct(int $code, public ?array $data = null)
    {
        parent::__construct('', $code);
    }
}

// No site bootstrap, database connection, authentication or session access.
function app_api_method(): string { return $_SERVER['REQUEST_METHOD'] ?? 'GET'; }
function app_api_ok(array $data): void { throw new PublicProfileResponse(0, $data); }
function app_api_fail(int $code, string $message): void { throw new PublicProfileResponse($code); }
function ico(string $path, int $absolute): string { return $path; }
function pcbase(): string { return 'https://profile.example.test/'; }
function wapbase(string $mode): string { return pcbase() . 'wap/'; }
function session(string $key): int { return 0; }
function pbcode(string $type, $id, ...$args): string { return wapbase('all') . "?pbcode/$type/$id/"; }

require ROOT_PATH . '/api/v1/app/public_profile.php';
require ROOT_PATH . '/api/v1/app/book_reviews.php';

function profileCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class ProfileFixtureResult
{
    public bool $freed = false;

    public function __construct(private array $rows) {}

    public function fetch_all(int $mode): array
    {
        profileCheck($mode === MYSQLI_ASSOC, 'Primary profile queries use associative rows');
        return $this->rows;
    }

    public function free(): void { $this->freed = true; }
}

final class ProfileFixtureDb
{
    public array $primaryQueries = [];
    public array $replicaQueries = [];
    public array $results = [];
    public bool $primaryAvailable = true;

    public function query(string $sql, string $connection, ?string $dbname, bool $throwOnError): ProfileFixtureResult
    {
        profileCheck($connection === 'master' && $dbname === null && $throwOnError, 'Native profile reads the primary connection and fails closed on errors');
        profileCheck($_SESSION === [], 'Guest database access must not start or require a PHP session');
        $this->primaryQueries[] = $sql;
        if (!$this->primaryAvailable) {
            throw new RuntimeException('Fixture primary unavailable');
        }

        if (str_starts_with($sql, 'show columns') || preg_match('/ limit \d+,\d+$/D', $sql)) {
            $rows = $this->readAll($sql);
        } else {
            $row = $this->readOne($sql, true);
            $rows = $row === null ? [] : [$row];
        }
        return $this->results[] = new ProfileFixtureResult($rows);
    }

    public function one(string $sql, int $mode): ?array
    {
        $this->replicaQueries[] = $sql;
        return $this->readOne($sql, false);
    }

    private function readOne(string $sql, bool $primary): ?array
    {
        if (preg_match('/from ay_member where status=1 and ucode=(\d+) limit 1$/D', $sql, $match)) {
            profileCheck(!str_contains($sql, 'register_time') && !str_contains($sql, 'sign,'), 'User profile must not read exact registration or fee-related details');
            profileCheck(str_contains($sql, "trim(nickname) in (trim(username),trim(useremail),trim(usermobile)) then ''"), 'Never project a stored account alias as the display name');
            if ((int) $match[1] === 66002 && !$primary) {
                // The replica has not applied the member's deactivation yet.
                return ['id' => 17, 'ucode' => 66002, 'nickname' => '旧副本会员'];
            }
            return (int) $match[1] === 66001 ? [
                'id' => 16, 'ucode' => 66001, 'gid' => 2, 'nickname' => '', 'headpic' => '/uploads/avatar.png',
                'author_title' => '笔锋', 'author_honor' => '山海荣誉,笔锋', 'author_bio' => '<p>写故事的人</p>',
                'username' => 'private.login', 'usermobile' => '13000000000', 'useremail' => 'private@example.test',
                'register_time' => '2025-01-01 10:00:00', 'score' => 9876,
            ] : null;
        }
        if ($sql === 'select gname from ay_member_group where gcode=2 limit 1') {
            return ['gname' => '读者'];
        }
        return ['total' => count($this->visibleRows($sql))];
    }

    public function all(string $sql, int $mode): array
    {
        $this->replicaQueries[] = $sql;
        return $this->readAll($sql);
    }

    private function readAll(string $sql): array
    {
        if (str_starts_with($sql, 'show columns from ay_member')) {
            return [['Field' => 'author_title'], ['Field' => 'author_honor'], ['Field' => 'author_bio']];
        }
        profileCheck(preg_match('/limit (\d+),(\d+)$/D', $sql, $match) === 1, 'Every profile activity query must be bounded');
        return array_slice($this->visibleRows($sql), (int) $match[1], (int) $match[2]);
    }

    private function visibleRows(string $sql): array
    {
        if (str_contains($sql, 'from ay_member_comment')) {
            profileCheck(str_contains($sql, 'a.status=1 and a.uid=16 and c.status=1'), 'Reviews must be approved and from visible books, keyed by internal member ID');
            $rows = [];
            foreach (range(32, 20) as $id) {
                if (($id === 32 && str_contains($sql, 'c.mcode=18'))
                    || ($id === 31 && str_contains($sql, "a.update_user=''"))) {
                    continue;
                }
                $rows[] = [
                    'id' => $id,
                    'comment' => $id === 29 ? app_api_book_review_storage(PROFILE_REVIEW_LITERAL, 360) : '<p>读完了 &amp; 喜欢</p>',
                    'create_time' => '2026-12-20', 'book_id' => 5, 'title' => '晨光', 'ip' => 'private-marker',
                ];
            }
            return $rows;
        }
        if (str_contains($sql, 'from ay_member_xidcmt')) {
            $scope = "p.uid=66001 and p.idx>0 and p.idx < 2147483648 and p.update_time >= '1000-01-01' and a.status=1 and b.status=1";
            profileCheck(str_contains($sql, $scope), 'Paragraph comments must exclude deleted/legacy-deleted entries and private chapters or books, keyed by public code');
            return [[
                'xid' => 75, 'idx' => 2, 'comment' => '期待下一章', 'update_time' => '2026-12-21',
                'xtitle' => '第一章', 'book_id' => 5, 'title' => '晨光', 'content' => 'private-marker',
            ]];
        }
        if (str_contains($sql, 'from ay_content c')) {
            profileCheck(str_contains($sql, 'c.status=1 and c.uid=66001'), 'Works must include only the member’s public books');
            return array_map(static fn (int $id): array => [
                'id' => $id, 'title' => '晨光 ' . $id, 'description' => '小说简介', 'ico' => '/uploads/book.png',
                'subscode' => 31000, 'subtitle' => 1, 'category' => '奇幻', 'fee' => 'private-marker',
            ], range(17, 5));
        }
        throw new RuntimeException('Unexpected query: ' . $sql);
    }
}

function profileRequest(array $query, string $method, int $expected): ?array
{
    $_GET = $query;
    $_SERVER['REQUEST_METHOD'] = $method;
    try {
        sh_app_user_public_profile();
    } catch (PublicProfileResponse $response) {
        profileCheck($response->getCode() === $expected, 'Unexpected response code ' . $response->getCode());
        return $response->data;
    }
    throw new RuntimeException('No profile response');
}

$dsql = new ProfileFixtureDb();
profileRequest(['ucode' => '66001'], 'POST', 405);
foreach ([null, '0', '-1', '1e4', '66001.0', '99999999999999999999', [66001]] as $invalid) {
    profileRequest(['ucode' => $invalid], 'GET', 400);
}
profileRequest(['ucode' => '66001', 'posts_page' => [1]], 'GET', 400);
profileCheck($dsql->primaryQueries === [] && $dsql->replicaQueries === [], 'Invalid requests must not query the database');
profileRequest(['ucode' => '66002'], 'GET', 404);

$first = profileRequest(['ucode' => '66001'], 'GET', 0);
profileCheck(array_keys($first) === ['ucode', 'nickname', 'avatar', 'badges', 'author', 'works', 'posts', 'reviews', 'paragraphs'], 'Identity payload is explicitly whitelisted');
profileCheck($first['nickname'] === '书友' && $first['ucode'] === 66001 && $first['avatar'] === '/uploads/avatar.png', 'Anonymous identity uses public code, display fallback and public avatar');
profileCheck($first['badges'] === ['读者', '笔锋', '山海荣誉'] && $first['author'] === ['bio' => '写故事的人', 'title' => '笔锋'], 'Only rendered group, honor, title and bio are exposed');
profileCheck(count($first['works']['items']) === 12 && $first['works']['total'] === 13 && $first['works']['hasMore'], 'Works expose the first public page');
profileCheck($first['reviews']['total'] === 11 && array_column($first['reviews']['items'], 'id') === range(30, 21), 'App counts and lists only reviews that can open the native detail');
profileCheck($first['reviews']['items'][0]['text'] === '读完了 & 喜欢', 'Legacy review markup is reduced to plain text');
profileCheck($first['reviews']['items'][1]['text'] === PROFILE_REVIEW_LITERAL, 'App review text round-trips through the actual write encoder and public profile JSON');
profileCheck($first['paragraphs']['items'][0]['paragraph'] === 2 && $first['paragraphs']['items'][0]['chapter_id'] === 75, 'Paragraph navigation identifiers remain public');
$json = json_encode($first, JSON_THROW_ON_ERROR);
foreach (['private', '13000000000', '2025-01-01', 'register_time', 'username', 'usermobile', 'useremail'] as $unexpected) {
    profileCheck(!str_contains($json, $unexpected), 'Unexpected private value ' . $unexpected);
}

$later = profileRequest(['ucode' => '66001', 'reviews_page' => '2', 'works_page' => '100'], 'GET', 0);
profileCheck($later['works']['page'] === 2 && !$later['works']['hasMore'] && array_column($later['works']['items'], 'id') === [5], 'Works page clamps to the last public page');
profileCheck($later['reviews']['page'] === 2 && !$later['reviews']['hasMore'] && array_column($later['reviews']['items'], 'id') === [20]
    && $later['paragraphs']['page'] === 1, 'Each activity list has independent paging');

$dsql->primaryAvailable = false;
profileRequest(['ucode' => '66001'], 'GET', 503);
$dsql->primaryAvailable = true;
profileCheck($dsql->replicaQueries === [], 'No App profile query may use or fall back to the replica');
foreach ($dsql->results as $result) {
    profileCheck($result->freed, 'The App closes every primary result');
}

$appQueries = count($dsql->primaryQueries);
$_GET = ['page' => '1', 'works_page' => '100'];
$web = sh_reader_profile('user', 66001);
profileCheck(count($dsql->primaryQueries) === $appQueries && $dsql->replicaQueries !== [], 'WAP retains the original read path');
profileCheck($web['page'] === 1 && $web['works_page'] === 2 && str_ends_with($web['url'], '?pbcode/profile/user/66001/'), 'WAP still uses its original query keys and routes');
profileCheck($web['comment_count'] === 13 && array_column($web['comments'], 'id') === range(32, 23), 'WAP retains its legacy review scope');
profileCheck(sh_public_nickname('13000000000') === '书友' && sh_public_nickname('private@example.test') === '书友'
    && sh_public_nickname('<b>山海读者</b>') === '山海读者', 'Legacy direct contact aliases are not emitted');
profileCheck(sh_app_public_profile_image('https://someone:secret@profile.example.test/avatar.png') === ''
    && sh_app_public_profile_image('javascript:sample') === '', 'Avatar and cover URLs do not output credentials or non-HTTP protocols');

$factory = static function (): object {
    return new class {
        public function ready(): bool { return true; }
        public function memberTopics(int $id, int $page): array
        {
            profileCheck($id === 16 && $page === 2, 'Public posts delegate to the existing member feed');
            return ['items' => [[
                'id' => 3, 'title' => PROFILE_POST_TITLE, 'body' => PROFILE_POST_BODY, 'created_at' => '2026-12-22',
                'is_pinned' => '1', 'is_featured' => 1, 'author_id' => 16, 'request_key' => 'private-marker',
                'images' => [['path' => '/uploads/club/202612/' . str_repeat('a', 32) . '.png'], ['path' => 'javascript:sample']],
            ]], 'total' => 11, 'page' => 2];
        }
    };
};
foreach (['off', 'pilot'] as $privateMode) {
    $modelCalls = 0;
    $hidden = sh_reader_profile_topics(16, 2, $privateMode, static function () use (&$modelCalls, $factory) {
        ++$modelCalls;
        return $factory();
    });
    profileCheck($modelCalls === 0 && $hidden === ['items' => [], 'total' => 0, 'page' => 1], 'Never look up or disclose activity for non-public modes');
}
$feed = sh_reader_profile_topics(16, 2, 'public', $factory);
$web['topics'] = $feed['items'];
$web['posts_page'] = $feed['page'];
$web['topic_count'] = $feed['total'];
$post = sh_app_public_profile_payload($web)['posts']['items'][0];
profileCheck(array_keys($post) === ['id', 'title', 'text', 'created_at', 'is_pinned', 'is_featured', 'images'], 'Post whitelist drops internal member/request fields');
profileCheck($post['is_pinned'] && $post['is_featured'] && $post['images'] === ['https://profile.example.test/club/media/202612/' . str_repeat('a', 32) . '.png'], 'Pinned/featured status and only public media URLs are projected');
profileCheck($post['title'] === PROFILE_POST_TITLE && $post['text'] === PROFILE_POST_BODY, 'App does not reinterpret plain club text as HTML');

$_SESSION = [];
$sh_reader_profile = $web;
ob_start();
require ROOT_PATH . '/wap/template/profile.html';
$html = ob_get_clean();
foreach ([PROFILE_REVIEW_LITERAL, PROFILE_POST_TITLE, PROFILE_POST_BODY] as $literal) {
    $escaped = htmlspecialchars($literal, ENT_QUOTES, 'UTF-8');
    profileCheck(str_contains($html, '>' . $escaped . '<'), 'WAP preserves literal text while escaping it as HTML');
}

echo "PASS: App/WAP public profile primary/replica isolation, visibility, privacy, input, media and paging\n";
