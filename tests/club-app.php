<?php
declare(strict_types=1);

use app\home\controller\ClubController;
use core\basic\Config;

// Fresh disposable loopback MySQL 8.4 only: use tests/fixtures/club.sql, both
// club migrations, and sql/20261203_app_api.sql. No real site boot or credentials.
// CLUB_TEST_MYSQL_PORT=… CLUB_TEST_MYSQL_PASSWORD=… php tests/club-app.php
if (PHP_SAPI === 'cli-server') {
    $root = (string) getenv('CLUB_APP_FIXTURE_ROOT');
    if ($root === '' || $root !== realpath($_SERVER['DOCUMENT_ROOT'] ?? '')
        || !str_starts_with(basename($root), 'shbook-club-app-fixture-')) {
        http_response_code(404);
        return;
    }
    $repo = dirname(__DIR__);
    define('IS_INDEX', true);
    define('ROOT_PATH', $root);
    function pcbase(string $mode = ''): string
    {
        return 'http://127.0.0.1:' . (int) $_SERVER['SERVER_PORT'] . '/';
    }
    function wapbase(string $mode = ''): string
    {
        return pcbase();
    }
    require $repo . '/core/basic/Config.php';
    require $repo . '/apps/home/model/ClubException.php';
    require $repo . '/apps/home/model/ClubModel.php';
    if (!Config::assign($root . '/config/club.php')) {
        throw new RuntimeException('Missing isolated club configuration.');
    }
    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/club/media/')) {
        require $repo . '/apps/home/controller/ClubController.php';
        (new ClubController())->index();
        return;
    }
    // Exercise the App token code and its real queries; only the legacy database
    // adapter and canonical origin are supplied by the isolated router.
    $dsql = new class {
        public function query(string $sql, string $connection, ?string $dbname, bool $throw): mysqli_result
        {
            if ($connection !== 'master' || !$throw) {
                throw new LogicException('Native club writes must authorize on the primary');
            }
            $db = new mysqli('127.0.0.1', 'shbook_club_test', getenv('CLUB_TEST_MYSQL_PASSWORD'),
                'shbook_club_fixture', (int) getenv('CLUB_TEST_MYSQL_PORT'));
            $db->set_charset('utf8mb4');
            return $db->query($sql);
        }

        public function one(string $sql, int $mode): ?array
        {
            $port = (int) getenv('CLUB_TEST_MYSQL_PORT');
            $db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=shbook_club_fixture;charset=utf8mb4",
                'shbook_club_test', getenv('CLUB_TEST_MYSQL_PASSWORD'), [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            return $db->query($sql)->fetch() ?: null;
        }
    };
    require $repo . '/api/v1/app/bootstrap.php';
    require $repo . '/api/v1/app/club.php';
    if (str_starts_with(app_api_route(), 'redpacket/')) {
        require $repo . '/apps/home/model/RedPacketException.php';
        require $repo . '/apps/home/model/RedPacketModel.php';
        require $repo . '/apps/home/model/RedPacketFeed.php';
        require $repo . '/api/v1/app/redpacket.php';
    }
    require $repo . '/api/v1/app/messages.php';
    app_api_dispatch();
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/club-interactions.php';

function clubAppSettings(string $root, string $mode = 'public', bool $writeEnabled = true): void
{
    $config = [
        'club_mode' => $mode, 'club_write_enabled' => $writeEnabled, 'club_pilot_member_ids' => [5021],
        'database' => [
            'prefix' => 'ay_', 'type' => 'pdo_mysql', 'host' => '127.0.0.1',
            'port' => (int) getenv('CLUB_TEST_MYSQL_PORT'), 'dbname' => 'shbook_club_fixture',
            'user' => 'shbook_club_test', 'passwd' => getenv('CLUB_TEST_MYSQL_PASSWORD'),
        ],
    ];
    file_put_contents($root . '/config/club.php', '<?php return ' . var_export($config, true) . ';');
}

/** @return array{int,string,string} HTTP status, response headers, and body */
function clubAppHttp(string $url, array|string|null $body = null, array $headers = [], ?string $method = null): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '']);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    if ($method !== null) {
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
    }
    $response = curl_exec($curl);
    if (!is_string($response)) {
        throw new RuntimeException('Fixture request failed: ' . curl_error($curl));
    }
    $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), substr($response, 0, $headerSize), substr($response, $headerSize)];
}

function clubAppRegression(PDO $db, string $root, string $base, bool $packets): void
{
    checkInteraction((int) $db->query("SELECT COUNT(*) FROM ay_member WHERE id IN (5021,5022) AND username LIKE 'lab!_app!_%' ESCAPE '!'")->fetchColumn() === 2,
        'App-only synthetic member fixtures loaded');
    $token = static function (int $id, bool $expired = false) use ($db): string {
        $raw = bin2hex(random_bytes(32));
        $insert = $db->prepare('INSERT INTO ay_app_token (uid,ucode,token_hash,expire_time,last_time) VALUES (?,?,?,?,?)');
        $insert->execute([$id, $id + 94000, hash('sha256', $raw), date('Y-m-d H:i:s', time() + ($expired ? -86400 : 86400)),
            date('Y-m-d H:i:s', time() + 86400)]);
        return $raw;
    };
    $author = $token(5021);
    $actor = $token(5022);
    $call = static function (string $route, array|string|null $data = null, ?string $auth = null, int $code = 0,
        array $query = [], bool $xToken = false, ?string $method = null) use ($base): mixed {
        $headers = $auth === null ? [] : [($xToken ? 'X-Token: ' : 'Authorization: Bearer ') . $auth];
        if ($data !== null && $route !== 'club/create') {
            $headers[] = 'Content-Type: application/json; charset=UTF-8';
            if (is_array($data)) {
                $data = json_encode($data, JSON_THROW_ON_ERROR);
            }
        }
        [$status, $received, $raw] = clubAppHttp($base . '/api/v1/index.php?' . http_build_query(['r' => $route] + $query), $data, $headers, $method);
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if ($status !== 200 || ($result['code'] ?? null) !== $code || !str_contains(strtolower($received), 'cache-control: private, no-store')) {
            throw new RuntimeException($route . ' expected envelope ' . $code . ', got ' . ($result['code'] ?? 'invalid') . ': ' . ($result['msg'] ?? ''));
        }
        return $result['data'];
    };

    if ($packets) {
        require_once __DIR__ . '/app-redpacket.php';
        testAppPackets($db, $root, $call, $author, $actor);
        return;
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jL1sAAAAASUVORK5CYII=', true);
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
    file_put_contents($root . '/fixture.png', $png);
    file_put_contents($root . '/fixture.gif', $gif);
    file_put_contents($root . '/not-image.png', 'not an image');
    $form = ['type' => 'recommendation', 'title' => 'App 夹具 📚', 'body' => "第一行\n第二行",
        'request_key' => interactionKey(), 'book_ids[0]' => '910002', 'book_ids[1]' => '910001',
        'images[0]' => new CURLFile($root . '/fixture.png', 'image/png', 'original.png'),
        'images[1]' => new CURLFile($root . '/fixture.gif', 'image/gif', 'original.gif')];
    $files = static fn (): array => glob($root . '/uploads/club/*/*');

    foreach (['off', 'pilot'] as $mode) {
        clubAppSettings($root, $mode);
        $call('club/create', $form, $author, 404);
        $call('club/delete', ['topic_id' => 1, 'version' => 1], $author, 404);
        $call('club/feed', code: 404);
    }
    clubAppSettings($root, writeEnabled: false);
    $call('club/create', $form, $author, 503);
    $call('club/delete', ['topic_id' => 1, 'version' => 1], $author, 503);
    $call('club/feed');
    clubAppSettings($root);
    checkInteraction(true, 'App is public-only; stop-write leaves reads available');

    $call('club/create', code: 405);
    $call('club/create', $form, code: 401, query: ['token' => $author]);
    $call('club/create', $form + ['token' => $author], code: 401);
    $call('club/create', $form, '0', 401, ['token' => $author], xToken: true);
    $call('club/create', $form, $token(5021, expired: true), 401);
    $call('club/create', $form, $token(5015), 401);
    $call('club/create', $form, $token(5014), 403);
    checkInteraction($files() === [], 'method, token, account and read-only gates precede media storage');

    $call('club/create', array_replace($form, ['images[1]' => new CURLFile($root . '/not-image.png', 'image/png')]), $author, 422);
    checkInteraction($files() === [], 'spoofed image removes already staged siblings');
    $noBooks = $form;
    unset($noBooks['book_ids[0]'], $noBooks['book_ids[1]']);
    $call('club/create', $noBooks, $author, 422);
    checkInteraction($files() === [], 'model rejection removes all staged images');
    $copies = $form;
    for ($i = 2; $i < 10; ++$i) {
        $copies['images[' . $i . ']'] = $form['images[0]'];
    }
    $call('club/create', $copies, $author, 422);
    checkInteraction($files() === [], 'multipart upload rejects more than nine images');

    $topic = $call('club/create', $form, $author, xToken: true)['topic'];
    $topicId = $topic['id'];
    $stored = $files();
    $mediaPath = parse_url($topic['images'][0]['url'], PHP_URL_PATH);
    checkInteraction($topic['author_id'] === 5021 && $topic['body'] === $form['body'] && $topic['liked'] === false
        && $topic['can_delete'] === true && $topic['version'] === 1
        && !isset($topic['request_key']) && array_column($topic['books'], 'id') === [910002, 910001]
        && array_column($topic['images'], 'position') === [1, 2] && count($stored) === 2
        && preg_match('~^/club/media/\d{6}/[a-f0-9]{32}\.png$~D', $mediaPath) === 1
        && clubAppHttp($base . $mediaPath)[2] === $png, 'multipart creates canonical topic, ordered books and readable validated attachments');
    $feed = array_column($call('club/feed')['items'], null, 'id');
    $ownerFeed = array_column($call('club/feed', auth: $author)['items'], null, 'id');
    $otherTopic = $call('club/topic', auth: $actor, query: ['topic_id' => $topicId])['topic'];
    clubAppSettings($root, writeEnabled: false);
    $readOnlyFeed = array_column($call('club/feed', auth: $author)['items'], null, 'id');
    $readOnlyDetail = $call('club/topic', auth: $author, query: ['topic_id' => $topicId])['topic'];
    clubAppSettings($root);
    checkInteraction($topic['nickname'] === '书友' && $topic['ucode'] === 99021
        && ($feed[$topicId]['nickname'] ?? null) === '书友'
        && ($feed[$topicId]['can_delete'] ?? null) === false && ($feed[$topicId]['version'] ?? null) === null
        && ($ownerFeed[$topicId]['can_delete'] ?? null) === true && ($ownerFeed[$topicId]['version'] ?? null) === 1
        && ($readOnlyFeed[$topicId]['can_delete'] ?? null) === false && ($readOnlyFeed[$topicId]['version'] ?? null) === null
        && $readOnlyDetail['can_delete'] === false && $readOnlyDetail['version'] === null
        && $otherTopic['can_delete'] === false && $otherTopic['version'] === null
        && array_intersect(['username', 'useremail', 'usermobile'], array_keys($topic)) === [],
        'owner-only delete metadata also respects the site write gate and hides login names');
    checkInteraction($call('club/create', ['title' => '重试不改标题'] + $form, $author)['topic'] === $topic
        && $files() === $stored && $call('club/topic', auth: $author, query: ['topic_id' => $topicId])['topic'] === $topic,
        'replayed publish preserves original output and deletes only extra uploads');
    $call('club/create', ['request_key' => interactionKey()] + $form, $author, 429);
    checkInteraction($files() === $stored, 'rate-limited publish removes temporary files');
    $discussion = $call('club/create', ['type' => 'discussion', 'title' => '纯文帖子', 'body' => '不带图片或关联书籍',
        'request_key' => interactionKey()], $actor)['topic'];
    checkInteraction($discussion['id'] !== $topicId && $discussion['images'] === [] && $discussion['books'] === []
        && $discussion['nickname'] === '客户端回帖书友', 'a text-only discussion still displays an ordinary nickname');

    $db->exec('UPDATE ay_member SET nickname=username WHERE id=5022');
    $responses = [];
    $responseBody = ['topic_id' => $topicId, 'body' => "合成互动 📕\n保留换行"];
    foreach (['reply', 'repost'] as $type) {
        $draft = $responseBody + ['request_key' => interactionKey()];
        $call('club/' . $type, $draft + ['token' => $actor], code: 401);
        $result = $call('club/' . $type, $draft, $actor)[$type];
        checkInteraction($result['body'] === $draft['body'] && $result['topic_id'] === $topicId
            && $result['author_id'] === 5022 && $result['id'] > 0
            && $result['nickname'] === '书友'
            && $call('club/' . $type, ['body' => '重试不覆盖原文'] + $draft, $actor)[$type] === $result,
            "{$type} returns an idempotent public payload without the login name");
        $call('club/' . $type, ['topic_id' => $discussion['id']] + $draft, $actor, 409);
        $responses[$type] = $draft;
    }
    $call('club/reply', ['body' => '缺少正文内主题号', 'request_key' => interactionKey()], $actor, 422, ['topic_id' => $topicId]);
    $call('club/repost', ['request_key' => 'bad'] + $responseBody, $actor, 422);
    $call('club/like', ['target_type' => 'topic', 'target_id' => $topicId, 'liked' => 'true'], $actor, 422);
    $like = ['target_type' => 'topic', 'target_id' => $topicId, 'liked' => true];
    $likeKeyed = $like + ['request_key' => interactionKey()];
    checkInteraction($call('club/like', $likeKeyed, $actor) === ['liked' => true, 'like_count' => 1]
        && $call('club/like', $like, $actor) === ['liked' => true, 'like_count' => 1]
        && $call('club/topic', auth: $actor, query: ['topic_id' => $topicId])['topic']['liked'], 'desired-state like is idempotent and readable by the acting member');
    $db->exec("DELETE FROM ay_club_rate_limit WHERE member_id=5022 AND action='like'");
    checkInteraction($call('club/like', ['liked' => false] + $like, $actor) === ['liked' => false, 'like_count' => 0]
        && $call('club/like', $likeKeyed, $actor) === ['liked' => false, 'like_count' => 0], 'unlike and a late keyed retry preserve current state');
    $events = $db->query('SELECT type FROM ay_club_notification WHERE actor_id=5022 AND recipient_id=5021 ORDER BY type')->fetchAll(PDO::FETCH_COLUMN);
    sort($events);
    checkInteraction($events === ['like', 'reply', 'repost'], 'transactions send one website notification per interaction across retries');
    $read = $call('club/topic', query: ['topic_id' => $topicId]);
    checkInteraction(array_column($read['replies'], 'nickname') === ['书友']
        && array_column($read['reposts'], 'nickname') === ['书友'], 'topic reads hide copied login names in reply and repost bylines');
    $inbox = $call('messages/inbox', auth: $author)['items'];
    checkInteraction(array_column($inbox, 'actor_nickname') === ['书友', '书友', '书友']
        && array_column($inbox, 'actor_ucode') === [99022, 99022, 99022]
        && !str_contains(json_encode($inbox, JSON_THROW_ON_ERROR), 'lab_app_'), 'App inbox never returns viewer or actor login names');

    $db->exec("DELETE FROM ay_club_rate_limit WHERE member_id=5022 AND action='topic'");
    $deleteForm = array_replace($form, [
        'title' => 'App 原生删除夹具', 'body' => '删除后帖子和附件均不可见', 'request_key' => interactionKey(),
    ]);
    $deleteTopic = $call('club/create', $deleteForm, $actor)['topic'];
    $deleteFiles = $files();
    $deleteMediaPath = parse_url($deleteTopic['images'][0]['url'], PHP_URL_PATH);
    $delete = ['topic_id' => $deleteTopic['id'], 'version' => $deleteTopic['version']];
    $call('club/delete', $delete, method: 'GET', code: 405);
    $call('club/delete', $delete, code: 401);
    $call('club/delete', $delete, code: 401, query: ['token' => $author]);
    $call('club/delete', $delete + ['token' => $author], code: 401);
    $call('club/delete', $delete, $token(5015), 401);
    $call('club/delete', $delete, $token(5014), 403);
    $call('club/delete', $delete, $author, 403);
    $call('club/delete', ['topic_id' => $deleteTopic['id'], 'version' => 2], $actor, 409);
    $call('club/delete', ['topic_id' => (string) $deleteTopic['id'], 'version' => 1], $actor, 422);
    $call('club/delete', '{"topic_id":' . $deleteTopic['id'] . ',"version":1.0}', $actor, 422);
    $call('club/delete', ['topic_id' => $deleteTopic['id']], $actor, 422);
    $call('club/delete', '{}', $actor, 422, ['topic_id' => $deleteTopic['id'], 'version' => 1]);
    $call('club/delete', '[', $actor, 400);
    $call('club/delete', '[]', $actor, 400);
    [$wrongTypeHttpStatus, $wrongTypeHeaders, $wrongTypeRaw] = clubAppHttp($base . '/api/v1/index.php?r=club/delete',
        json_encode($delete, JSON_THROW_ON_ERROR), ['Authorization: Bearer ' . $actor, 'Content-Type: text/plain']);
    $wrongTypeResponse = json_decode($wrongTypeRaw, true, flags: JSON_THROW_ON_ERROR);
    checkInteraction($wrongTypeHttpStatus === 200 && $wrongTypeResponse['code'] === 415
        && str_contains(strtolower($wrongTypeHeaders), 'cache-control: private, no-store'),
        'delete requires JSON and rejects malformed, query-only, and non-object payloads');

    checkInteraction($call('club/delete', $delete, $actor) === ['topic_id' => $deleteTopic['id'], 'deleted' => true]
        && (int) $db->query('SELECT COUNT(*) FROM ay_club_topic WHERE id=' . (int) $deleteTopic['id'] . " AND status='deleted' AND version=2")->fetchColumn() === 1
        && $call('club/topic', query: ['topic_id' => $deleteTopic['id']], code: 404) === null
        && !isset(array_column($call('club/feed')['items'], null, 'id')[$deleteTopic['id']])
        && clubAppHttp($base . $deleteMediaPath)[0] === 404 && $files() === $deleteFiles,
        'owner delete persists a soft-delete/version bump and hides feed, detail, and media');
    $call('club/delete', $delete, $actor, 404);

    $db->prepare("UPDATE ay_club_topic SET status='hidden' WHERE id=?")->execute([$topicId]);
    $call('club/create', $form, $author, 404);
    foreach ($responses as $type => $draft) {
        $call('club/' . $type, $draft, $actor, 404);
    }
    $call('club/like', $likeKeyed, $actor, 404);
    checkInteraction(clubAppHttp($base . $mediaPath)[0] === 404 && $files() === $deleteFiles,
        'moderation still hides the original topic media and rejects interaction replays');
}

$db = interactionFixtureDb();
$root = sys_get_temp_dir() . '/shbook-club-app-fixture-' . interactionKey();
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create fixture root');
}
$server = null;
try {
    mkdir($root . '/include');
    mkdir($root . '/include/member/include', 0700, true);
    mkdir($root . '/config');
    copy(dirname(__DIR__) . '/include/club.fun.php', $root . '/include/club.fun.php');
    symlink(dirname(__DIR__) . '/include/club-audit.php', $root . '/include/club-audit.php');
    symlink(dirname(__DIR__) . '/include/member/include/member-auth-audit.fun.php', $root . '/include/member/include/member-auth-audit.fun.php');
    clubAppSettings($root);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Cannot allocate loopback fixture address');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=6M', '-d', 'post_max_size=40M', '-d', 'max_file_uploads=20',
        '-d', 'opcache.enable_cli=0', '-S', $address, '-t', $root, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['pipe', 'w']], $pipes, $root,
        ['CLUB_APP_FIXTURE_ROOT' => $root, 'CLUB_TEST_MYSQL_PORT' => getenv('CLUB_TEST_MYSQL_PORT'),
            'CLUB_TEST_MYSQL_PASSWORD' => getenv('CLUB_TEST_MYSQL_PASSWORD')]);
    if (!is_resource($server)) {
        throw new RuntimeException('Cannot start PHP fixture Web server');
    }
    stream_set_timeout($pipes[2], 5);
    if (!str_contains((string) fgets($pipes[2]), 'Development Server')) {
        throw new RuntimeException('PHP fixture Web server did not start');
    }
    clubAppRegression($db, $root, 'http://' . $address, ($argv[1] ?? '') === '--redpacket');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        fclose($pipes[2]);
        proc_close($server);
    }
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
