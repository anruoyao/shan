<?php
declare(strict_types=1);

// A fresh, disposable member_profile_app_test database over a local Unix socket.
// Run: php tests/app-member-profile.php /tmp/shbook-profile-app-mysql.XXXX/mysqld.sock
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(404);
    exit;
}
$socket = realpath(PHP_SAPI === 'cli' ? ($argv[1] ?? '') : (getenv('SHBOOK_PROFILE_APP_SOCKET') ?: '')) ?: '';
if (!preg_match('~\A/tmp/shbook-profile-app-mysql\.[a-zA-Z0-9]+/mysqld\.sock\z~D', $socket) || filetype($socket) !== 'socket') {
    throw new RuntimeException('请指定独立资料测试实例的临时 Unix socket');
}
$dbName = 'member_profile_app_test';
$db = new mysqli('localhost', 'root', '', 'information_schema', 0, $socket);
$db->query("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4");
$db->select_db($dbName);
$db->set_charset('utf8mb4');

function profile_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (PHP_SAPI === 'cli-server') {
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    if (($_GET['r'] ?? '') !== 'user/profile' || !preg_match('~\A/tmp/shbook-profile-app-http\.[A-Za-z0-9]+\z~D', $root)) {
        http_response_code(404);
        exit;
    }
    define('IS_INDEX', true);
    define('ROOT_PATH', $root);
    function ico(string $path, int $absolute): string { return 'https://fixture.test/' . ltrim($path, '/'); }
    $dsql = new class($db) {
        public function __construct(private mysqli $db) {}
        public function query(string $sql, string $role, ?string $schema, bool $throw): mysqli_result
        {
            profile_check($role === 'master' && $schema === null && $throw, 'token must use primary');
            return $this->db->query($sql);
        }
        public function amd(string $sql): void { $this->db->query($sql); }
    };
    require __DIR__ . '/../core/basic/Config.php';
    profile_check(\core\basic\Config::assign($root . '/config/fixture.php'), 'missing fixture config');
    require __DIR__ . '/../api/v1/app/bootstrap.php';
    require __DIR__ . '/../api/v1/app/member_profile.php';
    // App edits must not fall back to an existing Web session.
    $_SESSION = ['pboot_uid' => 2, 'pboot_ucode' => 102];
    app_api_dispatch();
    exit;
}

$db->query("CREATE TABLE ay_member (
    id INT UNSIGNED PRIMARY KEY, ucode INT UNSIGNED NOT NULL UNIQUE, status TINYINT NOT NULL,
    username VARCHAR(100) NOT NULL, useremail VARCHAR(100) NOT NULL DEFAULT '',
    usermobile VARCHAR(32) NOT NULL DEFAULT '', autologin VARCHAR(50) NOT NULL DEFAULT '',
    nickname VARCHAR(100) CHARACTER SET utf8 NOT NULL DEFAULT '', headpic VARCHAR(200) NOT NULL DEFAULT '',
    gid INT DEFAULT 0, jinbi INT DEFAULT 71, score INT DEFAULT 3, sign INT DEFAULT 0,
    validdate DATE NULL, mka INT DEFAULT 0, mka_date VARCHAR(50) DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8");
$db->query("CREATE TABLE ay_content (id INT PRIMARY KEY, uid MEDIUMINT UNSIGNED, gtype TINYINT UNSIGNED,
    author VARCHAR(30) NOT NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8");
$db->query("INSERT INTO ay_member (id,ucode,status,username,useremail,autologin,nickname,headpic) VALUES
    (1,101,1,'profile_login','owner@fixture.test','','profile_login','uploads/legacy/avatar.png'),
    (2,102,1,'second_login','','','另一位书友',''),
    (3,103,0,'suspended_login','','','停用书友',''),
    (4,104,1,'guest_login','','guest','访客',''),
    (5,105,1,'combined_login','','','最初昵称','')");
$db->query("INSERT INTO ay_content VALUES (11,101,4,'旧笔名'),(12,101,1,'其他署名'),(13,102,4,'其他作者'),
    (14,105,4,'最初昵称'),(15,105,4,'另一个笔名')");
$readWorks = static fn (): array => $db->query('SELECT id, uid, gtype, author FROM ay_content ORDER BY id')->fetch_all(MYSQLI_ASSOC);
$originalWorks = $readWorks();
$db->query('CREATE TABLE ay_app_token (id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT, uid INT, ucode INT,
    token_hash CHAR(64) NOT NULL UNIQUE, device VARCHAR(100), expire_time DATETIME, last_time DATETIME) ENGINE=InnoDB');
$tokens = [];
foreach ([1, 2, 3, 4, 5] as $id) {
    $tokens[$id] = bin2hex(random_bytes(32));
    $stmt = $db->prepare("INSERT INTO ay_app_token (uid,ucode,token_hash,expire_time,last_time)
        VALUES (?,?,?,'2099-01-01','2099-01-01')");
    $uid = $id;
    $ucode = 100 + $id;
    $tokenHash = hash('sha256', $tokens[$id]);
    $stmt->bind_param('iis', $uid, $ucode, $tokenHash);
    $stmt->execute();
}
$db->multi_query(file_get_contents(__DIR__ . '/../upgrade/sql/20261223_member_profile.sql'));
do {
    if ($result = $db->store_result()) {
        $result->free();
    }
} while ($db->more_results() && $db->next_result());

$root = sys_get_temp_dir() . '/shbook-profile-app-http.' . bin2hex(random_bytes(8));
profile_check(mkdir($root, 0700), 'cannot create HTTP fixture');
$process = null;
try {
    mkdir($root . '/config', 0700);
    mkdir($root . '/uploads', 0700);
    $auditInclude = '/include/member/include';
    profile_check(mkdir($root . $auditInclude, 0700, true), 'cannot create fixture audit include directory');
    profile_check(symlink(dirname(__DIR__) . $auditInclude . '/member-auth-audit.fun.php',
        $root . $auditInclude . '/member-auth-audit.fun.php'), 'cannot link App bootstrap audit helper');
    $settings = ['database' => ['type' => 'mysqli', 'prefix' => 'ay_', 'host' => 'localhost', 'port' => 3306,
        'dbname' => $dbName, 'user' => 'root', 'passwd' => '', 'unix_socket' => $socket]];
    file_put_contents($root . '/config/fixture.php', '<?php return ' . var_export($settings, true) . ';');
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    profile_check(is_resource($listener), 'fixture port unavailable');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $env = ['PATH' => '/usr/bin:/bin', 'SHBOOK_PROFILE_APP_SOCKET' => $socket];
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=Off', '-S', $address, '-t', $root, __FILE__],
        [['file', '/dev/null', 'r'], ['file', $root . '/server.log', 'w'], ['file', $root . '/server.log', 'a']], $pipes, __DIR__, $env);
    profile_check(is_resource($process), 'fixture HTTP server did not start');
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        if ($peer = @stream_socket_client('tcp://' . $address, timeout: 0.05)) {
            fclose($peer);
            $ready = true;
            break;
        }
        usleep(25000);
    }
    profile_check($ready, 'fixture HTTP server not responding');
    $request = static function (int $expected, ?string $token = null, array|string|null $body = null,
        array $query = [], ?string $method = null, bool $multipart = false): mixed {
        global $address;
        $url = 'http://' . $address . '/?' . http_build_query(['r' => 'user/profile'] + $query);
        $curl = curl_init($url);
        $headers = $token === null ? [] : ['Authorization: Bearer ' . $token];
        if (is_string($body)) {
            $headers[] = 'Content-Type: application/json';
        } elseif ($multipart) {
            $boundary = 'shbookProfileFixture' . bin2hex(random_bytes(8));
            $parts = [];
            foreach ($body ?? [] as $name => $value) {
                profile_check(is_string($value), 'fixture multipart field must be a string');
                $parts[] = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name
                    . "\"\r\n\r\n" . $value . "\r\n";
            }
            $body = implode('', $parts) . '--' . $boundary . "--\r\n";
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '']);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        if ($method !== null) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        }
        $wire = curl_exec($curl);
        $requestStatus = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        profile_check(is_string($wire) && $requestStatus === 200,
            'fixture HTTP request failed (' . curl_error($curl) . ', status ' . $requestStatus . ')');
        [$header, $raw] = explode("\r\n\r\n", $wire, 2);
        profile_check(str_contains(strtolower($header), 'cache-control: private, no-store'), 'private response must not be cached');
        profile_check(str_contains(strtolower($header), 'vary: authorization, x-token'), 'private route must vary on auth headers');
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        profile_check(($result['code'] ?? null) === $expected, 'expected envelope ' . $expected . ', received ' . ($result['code'] ?? 'invalid') . ': ' . ($result['msg'] ?? ''));
        return $result['data'];
    };

    $request(405, method: 'DELETE');
    $request(401); // There is a fake Web session; the API must ignore it.
    $request(401, query: ['token' => $tokens[1]]);
    $request(401, body: ['token' => $tokens[1], 'nickname' => '未授权']);
    $request(401, $tokens[3]);
    $request(403, $tokens[4]);
    $request(415, $tokens[1], '{"nickname":"非表单"}');
    $request(422, $tokens[1], ['nickname' => '不写入', 'ucode' => '102'], multipart: true);
    $request(422, $tokens[1], ['nickname[]' => '不是字符串'], multipart: true);
    $request(422, $tokens[1], ['nickname' => 'owner@fixture.test'], multipart: true);
    $request(422, $tokens[1], ['nickname' => 'profile_login'], multipart: true);
    $request(422, $tokens[1], ['nickname' => '📚'], multipart: true);
    $request(422, $tokens[1], ['nickname' => "前后\n换行"], multipart: true);
    $legacy = $request(0, $tokens[1], query: ['ucode' => 102]);
    profile_check($legacy === ['ucode' => 101, 'nickname' => '', 'avatar' => 'https://fixture.test/uploads/legacy/avatar.png'],
        'read must be scoped to header identity and must not expose a legacy login name');
    $renamed = $request(0, $tokens[1], ['nickname' => '墨页书友'], multipart: true);
    profile_check($renamed === array_replace($legacy, ['nickname' => '墨页书友']) && $request(0, $tokens[1]) === $renamed,
        'native nickname save is visible immediately, without changing the existing avatar');
    profile_check($readWorks() === $originalWorks, 'App nickname-only save does not rewrite existing book bylines');

    $png = $root . '/sample.png';
    $source = imagecreatetruecolor(256, 320);
    imagefill($source, 0, 0, imagecolorallocate($source, 74, 102, 154));
    profile_check(imagepng($source, $png), 'cannot create synthetic avatar');
    $avatar = new CURLFile($png, 'image/png', 'client-original.png');
    $withAvatar = $request(0, $tokens[2], ['avatar' => $avatar]);
    $both = $request(0, $tokens[5], ['nickname' => '长夜读者', 'avatar' => $avatar]);
    profile_check($withAvatar['nickname'] === '另一位书友' && $both['nickname'] === '长夜读者'
        && $withAvatar['avatar'] !== $both['avatar'], 'avatar-only and combined saves are supported');
    foreach ([$withAvatar, $both] as $profile) {
        $relative = parse_url($profile['avatar'], PHP_URL_PATH);
        profile_check(preg_match('~\A/uploads/media/avatars/[0-9]{4}/[0-9]{2}/[0-9a-f]{2}/[0-9a-f]{32}\.jpg\z~D', $relative) === 1,
            'managed avatar URL is not canonical');
        $image = getimagesize($root . $relative);
        profile_check($image[0] === 384 && $image[1] === 384 && $image[2] === IMAGETYPE_JPEG, 'avatar must be a normalized JPEG');
    }
    profile_check($db->query('SELECT username,useremail,jinbi,score,nickname,headpic FROM ay_member WHERE id=1')->fetch_row()
        === ['profile_login', 'owner@fixture.test', '71', '3', '墨页书友', 'uploads/legacy/avatar.png'],
        'save only updates public profile fields');
    profile_check($readWorks() === $originalWorks, 'App combined save preserves all bylines and ownership, including both pen names of the same author');
    echo "PASS: App 资料主库鉴权、私有响应、字段边界、昵称和头像独立/组合保存、存量作品署名不变\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if (realpath($root) === $root && preg_match('~\A/tmp/shbook-profile-app-http\.[a-f0-9]{16}\z~D', $root)) {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $path) {
            $path->isDir() && !$path->isLink() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($root);
    }
}
