<?php
declare(strict_types=1);

// Run only with the explicit isolated-test opt-in. The fixture creates fresh
// uniquely named schemas/accounts on the exact local test container; it never
// loads .env or reuses an application/legacy credential.
const BOOK_DISPLAY_TEST_DSN = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
const BOOK_DISPLAY_ENDPOINT = 'mysql:host=127.0.0.1;port=13306;dbname=';
const BOOK_DISPLAY_ROOT_DSN = 'mysql:host=127.0.0.1;port=13306;charset=utf8mb4';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL CLI-only fixture.\n");
    exit(2);
}
if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || getenv('ADMIN_V2_DSN') !== BOOK_DISPLAY_TEST_DSN) {
    fwrite(STDERR, "FAIL isolation guard: exact localhost:13306 test DSN and explicit opt-in are required.\n");
    exit(2);
}
$rootPassword = getenv('MYSQL_ROOT_PASSWORD');
if (!is_string($rootPassword) || $rootPassword === '') {
    fwrite(STDERR, "FAIL isolated root credential guard.\n");
    exit(2);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');

use Shan\AdminV2\Archive;
use Shan\AdminV2\Audit;
use Shan\AdminV2\BookDisplay;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Rbac;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/Archive.php';
require dirname(__DIR__) . '/src/AuthorNotice.php';
require dirname(__DIR__) . '/src/BookDisplay.php';

final class BookDisplayFixtureFailure extends RuntimeException
{
}

final class BookDisplayFixtureWriter extends PDO
{
    public int $flagUpdates = 0;
    private ?Closure $beforeFlagUpdate = null;

    public function __construct(string $dsn, string $username, string $password)
    {
        parent::__construct($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 4,
        ]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (preg_match('/\A\s*UPDATE\s+ay_content\s+SET\s+(istop|isrecommend|isheadline)\s*=/i', $query) === 1) {
            $this->flagUpdates++;
            if ($this->beforeFlagUpdate !== null) {
                $hook = $this->beforeFlagUpdate;
                $this->beforeFlagUpdate = null;
                $hook($this);
            }
        }
        return parent::prepare($query, $options);
    }

    public function beforeNextFlagUpdate(Closure $hook): void
    {
        $this->beforeFlagUpdate = $hook;
    }
}

function bookDisplayCheck(bool $condition, string $stage): void
{
    if (!$condition) {
        $line = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'] ?? 0;
        throw new BookDisplayFixtureFailure($stage, $line);
    }
}

function bookDisplayExpectHttp(callable $callback, int $status, string $stage): string
{
    try {
        $callback();
    } catch (HttpException $error) {
        bookDisplayCheck($error->status === $status, $stage . ': expected HTTP ' . $status . ', got ' . $error->status);
        return $error->getMessage();
    }
    throw new BookDisplayFixtureFailure($stage . ': expected HTTP ' . $status);
}

function bookDisplayConnect(string $dsn, string $username, string $password): PDO
{
    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
    ]);
}

function bookDisplayApplyMigration(PDO $db, string $path): void
{
    $sql = file_get_contents($path);
    bookDisplayCheck(is_string($sql) && $sql !== '', 'read required fixture migration');
    $statements = preg_split('/;[ \t]*(?:\r?\n|$)/', $sql);
    bookDisplayCheck(is_array($statements), 'split fixture migration');
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $db->exec($statement);
        }
    }
}

function bookDisplayDropTrigger(PDO $root, string $schema, string $trigger): void
{
    $root->exec('DROP TRIGGER IF EXISTS ' . bookDisplayIdentifier($schema) . '.' . bookDisplayIdentifier($trigger));
}

function bookDisplayIdentifier(string $identifier): string
{
    bookDisplayCheck(preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $identifier) === 1, 'safe generated identifier');
    return '`' . $identifier . '`';
}

function bookDisplayAccount(string $username, string $host): string
{
    bookDisplayCheck(preg_match('/\A[a-zA-Z0-9_]{1,32}\z/D', $username) === 1, 'safe generated account');
    bookDisplayCheck($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
        'root peer is localhost or a validated IPv4 address');
    return "'" . $username . "'@'" . $host . "'";
}

function bookDisplayCreateLegacy(PDO $root, string $schema, string $engine): void
{
    $identifier = bookDisplayIdentifier($schema);
    bookDisplayCheck(in_array($engine, ['InnoDB', 'MyISAM'], true), 'known fixture engine');
    $root->exec("CREATE DATABASE $identifier CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = bookDisplayConnect(BOOK_DISPLAY_ENDPOINT . $schema . ';charset=utf8mb4', 'root', (string) getenv('MYSQL_ROOT_PASSWORD'));
    if ($engine === 'InnoDB') {
        bookDisplayApplyMigration($db, dirname(__DIR__, 2) . '/upgrade/sql/author_notice.sql');
    }
    $ownerType = $engine === 'InnoDB' ? 'VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin' : 'BIGINT UNSIGNED';
    $db->exec("CREATE TABLE ay_content (
        id BIGINT UNSIGNED NOT NULL,
        uid $ownerType NOT NULL,
        mcode TINYINT UNSIGNED NOT NULL DEFAULT 18,
        istop TINYINT UNSIGNED NOT NULL DEFAULT 0,
        isrecommend CHAR(1) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '0',
        isheadline TINYINT UNSIGNED NOT NULL DEFAULT 0,
        title VARCHAR(100) NOT NULL,
        author VARCHAR(100) NOT NULL,
        status TINYINT UNSIGNED NOT NULL,
        cover VARCHAR(255) NOT NULL,
        update_time DATETIME NOT NULL,
        sq_1 VARCHAR(80) NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=$engine DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $insert = $db->prepare('INSERT INTO ay_content
        (id, uid, istop, isrecommend, isheadline, title, author, status, cover, update_time, sq_1)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $rows = $engine === 'InnoDB'
        ? [
            ['11001', '701001', 0, '0', 0, 'Synthetic book one', 'Fixture author one', 2, '/cover/one.jpg', '2025-02-03 04:05:06', 'private-one'],
            ['11002', '701002', 0, '0', 0, 'Synthetic book two', 'Fixture author two', 3, '/cover/two.jpg', '2025-03-04 05:06:07', 'private-two'],
            ['11003', '701003', 0, '0', 0, 'Synthetic book three', 'Fixture author three', 1, '/cover/three.jpg', '2025-04-05 06:07:08', 'private-three'],
            ['11004', '701004', 0, '0', 2, 'Synthetic invalid flag', 'Fixture author four', 4, '/cover/four.jpg', '2025-05-06 07:08:09', 'private-four'],
            ['11005', '701005', 0, '0', 0, 'Synthetic book five', 'Fixture author five', 1, '/cover/five.jpg', '2025-06-07 08:09:10', 'private-five'],
        ]
        : [
            ['21001', '701001', 0, '0', 0, 'Synthetic MyISAM book', 'Fixture MyISAM author', 2, '/cover/myisam.jpg', '2025-07-08 09:10:11', 'private-myisam'],
        ];
    foreach ($rows as $row) {
        $insert->execute($row);
    }
}

function bookDisplaySeedRole(PDO $db, string $suffix, string $key, string $scope, string $permission, array $books = []): int
{
    $insert = $db->prepare('INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
        VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
    $insert->execute(['bd_' . $key . '_' . $suffix, 'Synthetic book-display ' . $key,
        'Isolated book-display fixture role.', $scope]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at)
        VALUES (?, ?, UTC_TIMESTAMP(6))')->execute([$id, $permission]);
    if ($scope === 'assigned') {
        $scopeInsert = $db->prepare("INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at)
            VALUES (?, 'books', ?, UTC_TIMESTAMP(6))");
        foreach ($books as $book) {
            $scopeInsert->execute([$id, $book]);
        }
    }
    return $id;
}

function bookDisplaySeedActor(PDO $db, string $suffix, string $key, string $owner, array $roles, bool $active = true, bool $revoked = false): array
{
    $username = 'bd_' . $key . '_' . $suffix;
    $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    $insert = $db->prepare('INSERT INTO ay_v2_users
        (username, display_name, password_hash, legacy_member_ucode, active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
    $insert->execute([$username, 'Synthetic ' . $key, $hash, $owner, $active ? 1 : 0]);
    $id = (int) $db->lastInsertId();
    $assign = $db->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))');
    foreach ($roles as $roleId) {
        $assign->execute([$id, $roleId]);
    }
    $token = bin2hex(random_bytes(32));
    $tokenInsert = $db->prepare('INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at, revoked_at)
        VALUES (?, ?, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR), ?)');
    $tokenInsert->execute([$id, hash('sha256', $token), $revoked ? gmdate('Y-m-d H:i:s') : null]);
    return ['id' => $id, 'display_name' => 'Synthetic ' . $key, 'legacy_member_ucode' => $owner,
        'roles' => [], 'token' => $token, 'username' => $username];
}

function bookDisplayService(PDO $db, PDO $writer): BookDisplay
{
    $audit = new Audit($db);
    return new BookDisplay($db, new Rbac($db, $audit), $audit, $writer);
}

function bookDisplaySnapshot(PDO $db): array
{
    return $db->query('SELECT * FROM ay_content ORDER BY id')->fetchAll();
}

function bookDisplayHttpRequest($server, string $origin, string $method, string $path, string $token, ?array $payload, int $expectedStatus): array
{
    bookDisplayCheck(is_array($server) && is_resource($server[0]) && proc_get_status($server[0])['running'],
        'owned HTTP fixture server is running');
    $headers = ['Accept: application/json', 'Connection: close', 'Authorization: Bearer ' . $token];
    $content = '';
    if ($payload !== null) {
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Content-Length: ' . strlen($content);
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $content,
        'timeout' => 5,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    $body = file_get_contents($origin . $path, false, $context);
    bookDisplayCheck(is_string($body), 'HTTP request returned a body');
    $status = null;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+ ([0-9]{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];
            break;
        }
    }
    bookDisplayCheck($status === $expectedStatus, 'HTTP status expected ' . $expectedStatus . ', got ' . (string) $status);
    $response = json_decode($body, true);
    bookDisplayCheck(is_array($response) && ($response['code'] ?? null) === $expectedStatus
        && is_string($response['msg'] ?? null) && array_key_exists('data', $response), 'HTTP JSON envelope');
    return $response;
}

function bookDisplayStartServer(array $environment, string &$origin): mixed
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    bookDisplayCheck(is_resource($socket), 'reserve loopback HTTP port');
    try {
        $address = stream_socket_get_name($socket, false);
        bookDisplayCheck(is_string($address) && preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/D', $address) === 1,
            'reserved HTTP address is loopback');
        $origin = 'http://' . $address;
    } finally {
        fclose($socket);
    }
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', substr($origin, strlen('http://')),
            '-t', dirname(__DIR__) . '/public', __DIR__ . '/fixtures/previous-api.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    bookDisplayCheck(is_resource($process), 'start owned PHP HTTP fixture');
    fclose($pipes[0]);
    stream_set_blocking($pipes[2], false);
    $deadline = microtime(true) + 5;
    $log = '';
    while (microtime(true) < $deadline) {
        bookDisplayCheck(proc_get_status($process)['running'], 'HTTP fixture exited during startup');
        $log .= (string) stream_get_contents($pipes[2]);
        if (str_contains($log, 'Development Server (' . $origin . ') started')) {
            return [$process, $pipes];
        }
        usleep(20_000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new BookDisplayFixtureFailure('HTTP fixture startup timeout');
}

function bookDisplayStopServer(mixed $server): void
{
    if (!is_array($server) || !isset($server[0], $server[1])) {
        return;
    }
    [$process, $pipes] = $server;
    if (is_resource($process) && proc_get_status($process)['running']) {
        proc_terminate($process);
    }
    if (isset($pipes[1]) && is_resource($pipes[1])) {
        fclose($pipes[1]);
    }
    if (isset($pipes[2]) && is_resource($pipes[2])) {
        fclose($pipes[2]);
    }
    if (is_resource($process)) {
        proc_close($process);
    }
}

$root = null;
$server = null;
$createdAccounts = [];
$createdTriggers = [];
$failures = [];
$stage = 'isolated connections';
try {
    $suffix = bin2hex(random_bytes(10));
    $v2Schema = 'shan_admin_v2_test_book_v2_' . $suffix;
    $legacySchema = 'shan_admin_v2_test_book_legacy_innodb_' . $suffix;
    $myisamSchema = 'shan_admin_v2_test_book_legacy_myisam_' . $suffix;
    $host = null;
    $root = bookDisplayConnect(BOOK_DISPLAY_ROOT_DSN, 'root', $rootPassword);
    $host = $root->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    bookDisplayCheck(is_string($host) && ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false),
        'isolated root peer host');

    $v2User = 'bdv2_' . $suffix;
    $readUser = 'bdrd_' . $suffix;
    $writeUser = 'bdwr_' . $suffix;
    $myisamUser = 'bdmy_' . $suffix;
    $v2Password = bin2hex(random_bytes(24));
    $readPassword = bin2hex(random_bytes(24));
    $writePassword = bin2hex(random_bytes(24));
    $myisamPassword = bin2hex(random_bytes(24));
    foreach ([$v2Password, $readPassword, $writePassword, $myisamPassword] as $password) {
        bookDisplayCheck($password !== $rootPassword, 'fixture app credentials differ from root credential');
    }

    $stage = 'fresh V2 schema and migrations';
    $root->exec('CREATE DATABASE ' . bookDisplayIdentifier($v2Schema) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $v2Root = bookDisplayConnect(BOOK_DISPLAY_ENDPOINT . $v2Schema . ';charset=utf8mb4', 'root', $rootPassword);
    bookDisplayApplyMigration($v2Root, dirname(__DIR__) . '/database/001_admin_v2.sql');
    bookDisplayApplyMigration($v2Root, dirname(__DIR__) . '/database/012_legacy_identity.sql');
    bookDisplayApplyMigration($v2Root, dirname(__DIR__) . '/database/010_book_display.sql');
    bookDisplayApplyMigration($v2Root, dirname(__DIR__) . '/database/010_book_display.sql');
    $head = $v2Root->query('SELECT id, last_hash FROM ay_v2_audit_chain WHERE id=1')->fetch();
    bookDisplayCheck(is_array($head) && (int) $head['id'] === 1
        && $head['last_hash'] === str_repeat('0', 64), 'fresh audit chain head and idempotent display migration');

    $stage = 'fresh legacy InnoDB and MyISAM schemas';
    foreach ([$legacySchema => 'InnoDB', $myisamSchema => 'MyISAM'] as $schema => $engine) {
        bookDisplayCreateLegacy($root, $schema, $engine);
    }

    $stage = 'unique least-scope synthetic SQL accounts';
    $v2Account = bookDisplayAccount($v2User, $host);
    $readAccount = bookDisplayAccount($readUser, $host);
    $writeAccount = bookDisplayAccount($writeUser, $host);
    $myisamAccount = bookDisplayAccount($myisamUser, $host);
    foreach ([[$v2User, $v2Password], [$readUser, $readPassword], [$writeUser, $writePassword], [$myisamUser, $myisamPassword]] as [$user, $password]) {
        $account = bookDisplayAccount($user, $host);
        $root->exec("CREATE USER $account IDENTIFIED BY '$password'");
        $createdAccounts[] = $account;
    }
    foreach (['ay_v2_users', 'ay_v2_roles', 'ay_v2_user_roles', 'ay_v2_role_permissions',
        'ay_v2_role_scopes', 'ay_v2_permissions', 'ay_v2_admin_links'] as $table) {
        $root->exec('GRANT SELECT ON ' . bookDisplayIdentifier($v2Schema) . '.' . bookDisplayIdentifier($table) . " TO $v2Account");
    }
    $root->exec('GRANT SELECT, UPDATE ON ' . bookDisplayIdentifier($v2Schema) . '.ay_v2_tokens TO ' . $v2Account);
    $root->exec('GRANT SELECT, UPDATE ON ' . bookDisplayIdentifier($v2Schema) . '.ay_v2_audit_chain TO ' . $v2Account);
    $root->exec('GRANT SELECT, INSERT ON ' . bookDisplayIdentifier($v2Schema) . '.ay_v2_audit_events TO ' . $v2Account);
    $root->exec('GRANT SELECT, INSERT, UPDATE ON ' . bookDisplayIdentifier($v2Schema) . '.ay_v2_book_display_operations TO ' . $v2Account);
    $root->exec('GRANT SELECT ON ' . bookDisplayIdentifier($legacySchema) . '.ay_content TO ' . $readAccount);
    $root->exec('GRANT SELECT (id, uid, mcode, title, istop, isrecommend, isheadline) ON '
        . bookDisplayIdentifier($legacySchema) . ".ay_content TO $writeAccount");
    $root->exec('GRANT UPDATE (istop, isrecommend, isheadline) ON '
        . bookDisplayIdentifier($legacySchema) . ".ay_content TO $writeAccount");
    $root->exec('GRANT INSERT ON ' . bookDisplayIdentifier($legacySchema) . ".ay_author_notice TO $writeAccount");
    $root->exec('GRANT SELECT (id, uid, mcode, istop, isrecommend, isheadline) ON '
        . bookDisplayIdentifier($myisamSchema) . ".ay_content TO $myisamAccount");
    $root->exec('GRANT UPDATE (istop, isrecommend, isheadline) ON '
        . bookDisplayIdentifier($myisamSchema) . ".ay_content TO $myisamAccount");

    $v2Dsn = BOOK_DISPLAY_ENDPOINT . $v2Schema . ';charset=utf8mb4';
    $legacyDsn = BOOK_DISPLAY_ENDPOINT . $legacySchema . ';charset=utf8mb4';
    $myisamDsn = BOOK_DISPLAY_ENDPOINT . $myisamSchema . ';charset=utf8mb4';
    $db = bookDisplayConnect($v2Dsn, $v2User, $v2Password);
    $fixture = bookDisplayConnect($legacyDsn, 'root', $rootPassword);
    $myisamFixture = bookDisplayConnect($myisamDsn, 'root', $rootPassword);
    $writer = new BookDisplayFixtureWriter($legacyDsn, $writeUser, $writePassword);
    $myisamWriter = bookDisplayConnect($myisamDsn, $myisamUser, $myisamPassword);
    $reader = bookDisplayConnect($legacyDsn, $readUser, $readPassword);
    bookDisplayCheck((string) $reader->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_content'")->fetchColumn() === 'InnoDB',
        'read-only identity targets synthetic InnoDB schema');

    $stage = 'seed V2 actors and independent permissions';
    $permission = $db->prepare('SELECT COUNT(*) FROM ay_v2_permissions WHERE code IN (?, ?)');
    $permission->execute(['books.read', 'books.display.manage']);
    bookDisplayCheck((int) $permission->fetchColumn() === 2, 'fresh V2 display migration contains both permissions');
    $superGrant = $db->query("SELECT COUNT(*) FROM ay_v2_role_permissions rp
        JOIN ay_v2_roles r ON r.id=rp.role_id WHERE r.code='super_admin' AND rp.permission_code='books.display.manage'")->fetchColumn();
    bookDisplayCheck((int) $superGrant === 1, 'display migration seeds one built-in super-admin grant');
    $roles = [
        'self_read' => bookDisplaySeedRole($v2Root, $suffix, 'self_read', 'self', 'books.read'),
        'self_manage' => bookDisplaySeedRole($v2Root, $suffix, 'self_manage', 'self', 'books.display.manage'),
        'assigned_read' => bookDisplaySeedRole($v2Root, $suffix, 'assigned_read', 'assigned', 'books.read', ['11001', '11002', '11004', '11005']),
        'assigned_manage' => bookDisplaySeedRole($v2Root, $suffix, 'assigned_manage', 'assigned', 'books.display.manage', ['11001', '11002', '11004', '11005']),
        'disjoint_read' => bookDisplaySeedRole($v2Root, $suffix, 'disjoint_read', 'assigned', 'books.read', ['11003']),
        'disjoint_manage' => bookDisplaySeedRole($v2Root, $suffix, 'disjoint_manage', 'assigned', 'books.display.manage', ['11005']),
        'read_only' => bookDisplaySeedRole($v2Root, $suffix, 'read_only', 'assigned', 'books.read', ['11001']),
    ];
    $actors = [
        'self' => bookDisplaySeedActor($v2Root, $suffix, 'self', '701001', [$roles['self_read'], $roles['self_manage']]),
        'assigned' => bookDisplaySeedActor($v2Root, $suffix, 'assigned', '709991', [$roles['assigned_read'], $roles['assigned_manage']]),
        'disjoint' => bookDisplaySeedActor($v2Root, $suffix, 'disjoint', '709992', [$roles['disjoint_read'], $roles['disjoint_manage']]),
        'reader' => bookDisplaySeedActor($v2Root, $suffix, 'reader', '709993', [$roles['read_only']]),
        'inactive' => bookDisplaySeedActor($v2Root, $suffix, 'inactive', '701001', [$roles['self_read'], $roles['self_manage']], false),
        'revoked' => bookDisplaySeedActor($v2Root, $suffix, 'revoked', '701001', [$roles['self_read'], $roles['self_manage']], true, true),
    ];

    $stage = 'direct settings and all display flag writes';
    $service = bookDisplayService($db, $writer);
    $initial = $service->settings($actors['self'], '11001');
    bookDisplayCheck($initial === ['bookId' => '11001', 'ownerId' => '701001',
        'flags' => ['pinned' => 0, 'recommended' => 0, 'headline' => 0]], 'self-owner settings DTO and initial flags');
    bookDisplayCheck($service->settings($actors['assigned'], '11004')['flags']['headline'] === null,
        'invalid legacy binary flag is represented as null');
    $startSnapshot = bookDisplaySnapshot($fixture);
    $notices = $fixture->prepare('SELECT id, author_uid, kind, book_id, book_title, sender_name, body FROM ay_author_notice WHERE event_key=?');
    foreach (['pinned' => '置顶', 'recommended' => '推荐', 'headline' => '头条'] as $flag => $label) {
        $operationId = bin2hex(random_bytes(16));
        $result = $service->change($actors['self'], '11001', [
            'operationId' => $operationId, 'ownerId' => '701001', 'flag' => $flag, 'expected' => 0, 'value' => 1,
        ]);
        bookDisplayCheck($result['state'] === 'applied' && $result['operationId'] === $operationId
            && $result['bookId'] === '11001' && $result['ownerId'] === '701001' && $result['flag'] === $flag
            && $result['expected'] === 0 && $result['value'] === 1 && $result['observedValue'] === 1
            && is_string($result['message']) && is_string($result['updatedAt']), $flag . ' applied operation DTO');
        $beforeReplay = $writer->flagUpdates;
        $replay = $service->change($actors['self'], '11001', [
            'operationId' => $operationId, 'ownerId' => '701001', 'flag' => $flag, 'expected' => 0, 'value' => 1,
        ]);
        bookDisplayCheck($replay['state'] === 'applied' && $writer->flagUpdates === $beforeReplay,
            $flag . ' replay does not issue a second legacy CAS');
        $notices->execute(['v2:' . $operationId]);
        $rows = $notices->fetchAll();
        bookDisplayCheck(count($rows) === 1 && (int) $rows[0]['author_uid'] === 701001 && $rows[0]['kind'] === 'placement'
            && (int) $rows[0]['book_id'] === 11001 && $rows[0]['book_title'] === 'Synthetic book one'
            && $rows[0]['sender_name'] === $actors['self']['username'] && $rows[0]['body'] === '已开启「' . $label . '」。',
            $flag . ' creates one notice for the book owner, including after replay');
        $delivery = $db->prepare("SELECT detail_json FROM ay_v2_audit_events WHERE action='author.notice.placement'
            AND object_type='author_notice' AND object_id=? AND author_id='701001' AND book_id='11001' AND result='success'");
        $delivery->execute([(string) $rows[0]['id']]);
        $details = $delivery->fetchAll(PDO::FETCH_COLUMN);
        bookDisplayCheck(count($details) === 1 && json_decode($details[0], true) === ['operationId' => $operationId],
            $flag . ' replay never duplicates delivery audit');
        if ($flag === 'pinned') {
            bookDisplayExpectHttp(fn() => $service->change($actors['self'], '11001', [
                'operationId' => $operationId, 'ownerId' => '701001', 'flag' => 'recommended', 'expected' => 0, 'value' => 1,
            ]), 409, 'operation ID mismatch');
        }
    }
    $endRows = bookDisplaySnapshot($fixture);
    bookDisplayCheck(count($startSnapshot) === count($endRows), 'legacy row count remains unchanged');
    foreach ($startSnapshot as $index => $beforeRow) {
        if ((string) $beforeRow['id'] === '11001') {
            foreach (['id', 'uid', 'status', 'cover', 'update_time', 'sq_1', 'title', 'author'] as $column) {
                bookDisplayCheck($beforeRow[$column] === $endRows[$index][$column], 'unrelated field unchanged: ' . $column);
            }
            bookDisplayCheck((string) $endRows[$index]['istop'] === '1'
                && (string) $endRows[$index]['isrecommend'] === '1' && (string) $endRows[$index]['isheadline'] === '1',
                'all three independent flags changed');
        } else {
            bookDisplayCheck($beforeRow === $endRows[$index], 'other legacy books remain unchanged');
        }
    }

    $stage = 'authorization and stale state behavior';
    bookDisplayExpectHttp(fn() => $service->settings($actors['disjoint'], '11003'), 404, 'independent assigned scopes intersect');
    $hiddenMessage = bookDisplayExpectHttp(fn() => $service->settings($actors['self'], '11003'), 404, 'out-of-scope book is hidden');
    $missingMessage = bookDisplayExpectHttp(fn() => $service->settings($actors['self'], '11999'), 404, 'missing book is hidden');
    bookDisplayCheck($hiddenMessage === $missingMessage, 'out-of-scope and missing books share the same 404 message');
    bookDisplayExpectHttp(fn() => $service->change($actors['reader'], '11001', [
        'operationId' => bin2hex(random_bytes(16)), 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 1, 'value' => 0,
    ]), 403, 'missing manage permission');
    bookDisplayExpectHttp(fn() => $service->change($actors['self'], '11001', [
        'operationId' => bin2hex(random_bytes(16)), 'ownerId' => '701001', 'flag' => 'bogus', 'expected' => 1, 'value' => 0,
    ]), 422, 'malformed flag rejected');
    bookDisplayExpectHttp(fn() => $service->change($actors['self'], '11001', [
        'operationId' => bin2hex(random_bytes(16)), 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => '1', 'value' => 0,
    ]), 422, 'string flag values rejected');
    $staleId = bin2hex(random_bytes(16));
    bookDisplayExpectHttp(fn() => $service->change($actors['self'], '11001', [
        'operationId' => $staleId, 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 0, 'value' => 1,
    ]), 409, 'stale expected value rejected before intent');
    $staleCount = $db->prepare('SELECT COUNT(*) FROM ay_v2_book_display_operations WHERE operation_id = ?');
    $staleCount->execute([$staleId]);
    bookDisplayCheck((int) $staleCount->fetchColumn() === 0, 'stale change creates no operation intent');

    $stage = 'owner change before and between service phases';
    $fixture->exec("UPDATE ay_content SET uid=701009 WHERE id=11002");
    bookDisplayExpectHttp(fn() => $service->change($actors['assigned'], '11002', [
        'operationId' => bin2hex(random_bytes(16)), 'ownerId' => '701002', 'flag' => 'pinned', 'expected' => 0, 'value' => 1,
    ]), 409, 'stale owner rejected before intent');
    $fixture->exec("UPDATE ay_content SET uid=701002 WHERE id=11002");
    $raceId = bin2hex(random_bytes(16));
    $writer->beforeNextFlagUpdate(static function (PDO $writer) use ($fixture): void {
        $fixture->exec('UPDATE ay_content SET uid=701010 WHERE id=11002');
    });
    $race = $service->change($actors['assigned'], '11002', [
        'operationId' => $raceId, 'ownerId' => '701002', 'flag' => 'pinned', 'expected' => 0, 'value' => 1,
    ]);
    bookDisplayCheck($race['state'] === 'conflict' && $race['ownerId'] === '701002' && $race['observedValue'] === null,
        'owner race between intent and CAS is recorded as conflict without disclosing new owner');
    $fixture->exec("UPDATE ay_content SET uid=701002 WHERE id=11002");
    $raceBook = $fixture->query('SELECT istop FROM ay_content WHERE id=11002')->fetchColumn();
    bookDisplayCheck((string) $raceBook === '0', 'owner-race fixture did not mutate display flags');
    $raceHistory = $service->inspect($actors['assigned'], '11002', $raceId);
    bookDisplayCheck($raceHistory['state'] === 'conflict' && $raceHistory['ownerId'] === '701002'
        && $raceHistory['observedValue'] === null, 'historical owner remains stable after ownership changes');

    $stage = 'flag race and audit recovery semantics';
    $flagRaceId = bin2hex(random_bytes(16));
    $writer->beforeNextFlagUpdate(static function (PDO $writer): void {
        $writer->exec("UPDATE ay_content SET istop=1 WHERE id=11005");
    });
    $flagRace = $service->change($actors['assigned'], '11005', [
        'operationId' => $flagRaceId, 'ownerId' => '701005', 'flag' => 'pinned', 'expected' => 0, 'value' => 1,
    ]);
    bookDisplayCheck($flagRace['state'] === 'conflict' && $flagRace['observedValue'] === 1,
        'flag-only race is detected while current scope still permits the book');
    $fixture->exec('UPDATE ay_content SET istop=0 WHERE id=11005');

    $intentTrigger = 'bd_intent_' . $suffix;
    $root->exec("CREATE TRIGGER " . bookDisplayIdentifier($v2Schema) . '.' . bookDisplayIdentifier($intentTrigger) . " BEFORE INSERT ON "
        . bookDisplayIdentifier($v2Schema) . ".ay_v2_audit_events FOR EACH ROW
        BEGIN IF NEW.action = 'book.display_change.requested' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic intent failure'; END IF; END");
    $createdTriggers[] = [$v2Schema, $intentTrigger];
    $intentId = bin2hex(random_bytes(16));
    $intentFailed = false;
    try {
        $service->change($actors['self'], '11001', [
            'operationId' => $intentId, 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 1, 'value' => 0,
        ]);
    } catch (Throwable) {
        $intentFailed = true;
    }
    bookDisplayCheck($intentFailed, 'intent audit failure propagates before legacy write');
    bookDisplayDropTrigger($root, $v2Schema, $intentTrigger);
    bookDisplayCheck((string) $fixture->query('SELECT istop FROM ay_content WHERE id=11001')->fetchColumn() === '1',
        'failed intent leaves legacy flag unchanged');
    $staleCount->execute([$intentId]);
    bookDisplayCheck((int) $staleCount->fetchColumn() === 0, 'failed intent rolls back operation row');
    bookDisplayCheck((int) $fixture->query('SELECT COUNT(*) FROM ay_author_notice')->fetchColumn() === 3,
        'rejected, stale, conflicting and failed intent operations never send notices');
    bookDisplayCheck((int) $db->query("SELECT COUNT(*) FROM ay_v2_audit_events WHERE action='author.notice.placement'")->fetchColumn() === 3,
        'conflicts and failures cannot create delivery audit events');

    $stage = 'notice failure rolls back the display CAS';
    $noticeTrigger = 'bd_notice_' . $suffix;
    $root->exec('CREATE TRIGGER ' . bookDisplayIdentifier($legacySchema) . '.' . bookDisplayIdentifier($noticeTrigger)
        . ' BEFORE INSERT ON ' . bookDisplayIdentifier($legacySchema) . ".ay_author_notice FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic notice failure'");
    $createdTriggers[] = [$legacySchema, $noticeTrigger];
    $failedNoticeId = bin2hex(random_bytes(16));
    bookDisplayExpectHttp(fn() => $service->change($actors['self'], '11001', [
        'operationId' => $failedNoticeId, 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 1, 'value' => 0,
    ]), 503, 'notice insert failure');
    bookDisplayDropTrigger($root, $legacySchema, $noticeTrigger);
    bookDisplayCheck(!$writer->inTransaction() && (int) $fixture->query('SELECT istop FROM ay_content WHERE id=11001')->fetchColumn() === 1
        && (int) $fixture->query('SELECT COUNT(*) FROM ay_author_notice')->fetchColumn() === 3,
        'notice failure rolls back the flag and releases the transaction');
    $beforeReconcile = $writer->flagUpdates;
    bookDisplayCheck($service->reconcile($actors['self'], '11001', $failedNoticeId)['state'] === 'uncertain'
        && $writer->flagUpdates === $beforeReconcile, 'failed notification cannot cause CAS replay');

    $stage = 'outcome audit recovery';
    $outcomeTrigger = 'bd_outcome_' . $suffix;
    $root->exec("CREATE TRIGGER " . bookDisplayIdentifier($v2Schema) . '.' . bookDisplayIdentifier($outcomeTrigger) . " BEFORE INSERT ON "
        . bookDisplayIdentifier($v2Schema) . ".ay_v2_audit_events FOR EACH ROW
        BEGIN IF NEW.action = 'book.top_changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic outcome failure'; END IF; END");
    $createdTriggers[] = [$v2Schema, $outcomeTrigger];
    $pendingId = bin2hex(random_bytes(16));
    $updateCount = $writer->flagUpdates;
    $pending = $service->change($actors['self'], '11001', [
        'operationId' => $pendingId, 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 1, 'value' => 0,
    ]);
    bookDisplayCheck($pending['state'] === 'pending' && $pending['observedValue'] === null,
        'outcome audit failure preserves a pending operation DTO');
    bookDisplayCheck((string) $fixture->query('SELECT istop FROM ay_content WHERE id=11001')->fetchColumn() === '0',
        'legacy CAS may commit before a failed outcome audit');
    bookDisplayDropTrigger($root, $v2Schema, $outcomeTrigger);
    $beforeReconcile = $writer->flagUpdates;
    $reconciled = $service->reconcile($actors['self'], '11001', $pendingId);
    bookDisplayCheck($reconciled['state'] === 'reconciled' && $reconciled['observedValue'] === 0
        && $writer->flagUpdates === $beforeReconcile && $beforeReconcile === $updateCount + 1,
        'reconcile observes committed CAS without issuing another UPDATE');
    $notices->execute(['v2:' . $pendingId]);
    bookDisplayCheck(array_column($notices->fetchAll(), 'body') === ['已撤销「置顶」。'],
        'one notice commits with the flag despite a pending V2 audit; reconciliation never reissues it');
    bookDisplayCheck($service->inspect($actors['self'], '11001', $pendingId) === $reconciled,
        'operation inspection returns the stored reconciled DTO');
    bookDisplayExpectHttp(fn() => $service->inspect($actors['assigned'], '11001', $pendingId), 404,
        'other actor cannot inspect operation metadata');

    $stage = 'MyISAM rejection and audit hash/privacy';
    $myisamService = bookDisplayService($db, $myisamWriter);
    bookDisplayExpectHttp(fn() => $myisamService->settings($actors['self'], '21001'), 503,
        'MyISAM legacy schema is incompatible');
    bookDisplayCheck((string) $myisamFixture->query('SELECT istop FROM ay_content WHERE id=21001')->fetchColumn() === '0',
        'MyISAM fixture remains unchanged');
    $archive = new Archive($db);
    $validEvent = new ReflectionMethod(Archive::class, 'validEvent');
    $validEvent->setAccessible(true);
    $privateMarker = 'book-display-secret-' . $suffix;
    (new Audit($db))->append([
        'actor_type' => 'admin', 'actor_id' => (string) $actors['self']['id'], 'actor_label' => 'Synthetic self',
        'actor_roles' => [], 'action' => 'book.display_fixture.privacy', 'object_type' => 'book',
        'object_id' => '11001', 'book_id' => '11001', 'source' => 'admin_v2', 'result' => 'success',
        'description' => 'Synthetic audit privacy validation.',
        'detail' => ['password' => $privateMarker, 'token' => $privateMarker, 'apiSecret' => $privateMarker],
    ]);
    $events = $db->query("SELECT * FROM ay_v2_audit_events WHERE action LIKE 'book.%' ORDER BY id")->fetchAll();
    bookDisplayCheck(count($events) > 0, 'display operations append audit events');
    foreach ($events as $event) {
        bookDisplayCheck($validEvent->invoke($archive, $event) === true, 'stored display event passes Archive::validEvent');
        bookDisplayCheck(!str_contains(json_encode($event, JSON_THROW_ON_ERROR), $privateMarker),
            'audit payload does not contain the synthetic private marker');
    }
    $privacyEvent = $db->query("SELECT * FROM ay_v2_audit_events WHERE action='book.display_fixture.privacy'")->fetch();
    bookDisplayCheck(is_array($privacyEvent) && $validEvent->invoke($archive, $privacyEvent) === true
        && str_contains((string) $privacyEvent['detail_json'], '[已脱敏]'),
        'Archive validates the redacted audit event and private values stay redacted');
    bookDisplayCheck(!str_contains((string) ($privacyEvent['detail_json'] ?? ''), $privateMarker),
        'redacted audit detail excludes its source secret');

    $stage = 'loopback HTTP route wiring';
    $httpEnvironment = [
        'ADMIN_V2_DSN' => $v2Dsn,
        'ADMIN_V2_DB_USER' => $v2User,
        'ADMIN_V2_DB_PASSWORD' => $v2Password,
        'ADMIN_V2_LEGACY_DSN' => $legacyDsn,
        'ADMIN_V2_LEGACY_DB_USER' => $readUser,
        'ADMIN_V2_LEGACY_DB_PASSWORD' => $readPassword,
        'ADMIN_V2_LEGACY_BOOK_WRITE_DSN' => $legacyDsn,
        'ADMIN_V2_LEGACY_BOOK_WRITE_DB_USER' => $writeUser,
        'ADMIN_V2_LEGACY_BOOK_WRITE_DB_PASSWORD' => $writePassword,
        'ADMIN_V2_ARCHIVE_DSN' => '',
        'ADMIN_V2_ARCHIVE_DB_USER' => '',
        'ADMIN_V2_ARCHIVE_DB_PASSWORD' => '',
    ];
    $origin = '';
    $server = bookDisplayStartServer($httpEnvironment, $origin);
    $assignedList = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books',
        $actors['assigned']['token'], null, 200)['data'];
    $disjointList = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books',
        $actors['disjoint']['token'], null, 200)['data'];
    $readOnlyList = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books',
        $actors['reader']['token'], null, 200)['data'];
    bookDisplayCheck(($assignedList['displayWriteConfigured'] ?? null) === true
        && count($assignedList['records']) === 4
        && array_unique(array_column($assignedList['records'], 'displayManageable')) === [true],
        'Display settings are advertised only to an authorized list row.');
    bookDisplayCheck(count($disjointList['records']) === 1 && $disjointList['records'][0]['id'] === '11003'
        && $disjointList['records'][0]['displayManageable'] === false
        && $readOnlyList['displayWriteConfigured'] === false && $readOnlyList['records'][0]['displayManageable'] === false,
        'List display actions reflect both scopes and hide capability from a read-only role.');
    $httpOutcomeTrigger = 'bd_http_outcome_' . $suffix;
    $root->exec("CREATE TRIGGER " . bookDisplayIdentifier($v2Schema) . '.' . bookDisplayIdentifier($httpOutcomeTrigger) . " BEFORE INSERT ON "
        . bookDisplayIdentifier($v2Schema) . ".ay_v2_audit_events FOR EACH ROW
        BEGIN IF NEW.action = 'book.top_changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic HTTP outcome failure'; END IF; END");
    $createdTriggers[] = [$v2Schema, $httpOutcomeTrigger];
    $httpSettings = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11001/display',
        $actors['self']['token'], null, 200);
    bookDisplayCheck(($httpSettings['data']['bookId'] ?? null) === '11001'
        && ($httpSettings['data']['ownerId'] ?? null) === '701001'
        && ($httpSettings['data']['flags'] ?? null) === ['pinned' => 0, 'recommended' => 1, 'headline' => 1],
        'GET display settings route DTO');
    $httpOperation = bin2hex(random_bytes(16));
    $httpChange = bookDisplayHttpRequest($server, $origin, 'PUT', '/api/v2/admin/books/11001/display',
        $actors['self']['token'], ['operationId' => $httpOperation, 'ownerId' => '701001', 'flag' => 'pinned', 'expected' => 0, 'value' => 1], 202);
    bookDisplayCheck(($httpChange['data']['state'] ?? null) === 'pending'
        && ($httpChange['data']['operationId'] ?? null) === $httpOperation, 'PUT display route applies the CAS');
    $httpInspect = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11001/display-operations/' . $httpOperation,
        $actors['self']['token'], null, 200);
    bookDisplayCheck(($httpInspect['data']['operationId'] ?? null) === $httpOperation
        && ($httpInspect['data']['state'] ?? null) === 'pending', 'GET display-operation route exposes pending intent');
    bookDisplayDropTrigger($root, $v2Schema, $httpOutcomeTrigger);
    $httpReconcile = bookDisplayHttpRequest($server, $origin, 'POST', '/api/v2/admin/books/11001/display-operations/' . $httpOperation . '/reconcile',
        $actors['self']['token'], [], 200);
    bookDisplayCheck(($httpReconcile['data']['state'] ?? null) === 'reconciled'
        && ($httpReconcile['data']['observedValue'] ?? null) === 1, 'POST reconcile route observes without repeating CAS');
    $httpAppliedId = bin2hex(random_bytes(16));
    $httpApplied = bookDisplayHttpRequest($server, $origin, 'PUT', '/api/v2/admin/books/11001/display',
        $actors['self']['token'], ['operationId' => $httpAppliedId, 'ownerId' => '701001', 'flag' => 'recommended', 'expected' => 1, 'value' => 0], 200);
    bookDisplayCheck(($httpApplied['data']['state'] ?? null) === 'applied'
        && ($httpApplied['data']['operationId'] ?? null) === $httpAppliedId, 'PUT display route returns successful applied DTO');
    $httpTerminal = bookDisplayHttpRequest($server, $origin, 'POST', '/api/v2/admin/books/11001/display-operations/' . $httpAppliedId . '/reconcile',
        $actors['self']['token'], [], 200);
    bookDisplayCheck(($httpTerminal['data']['state'] ?? null) === 'applied', 'terminal reconciliation does not write again');
    $notices->execute(['v2:' . $httpAppliedId]);
    bookDisplayCheck(array_column($notices->fetchAll(), 'body') === ['已撤销「推荐」。'],
        'HTTP removal sends one notice despite terminal reconciliation');
    bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11003/display', $actors['self']['token'], null, 404);
    bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11001/display', $actors['inactive']['token'], null, 401);
    bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11001/display', $actors['revoked']['token'], null, 401);
    $httpDenied = bookDisplayHttpRequest($server, $origin, 'GET', '/api/v2/admin/books/11001/display',
        $actors['reader']['token'], null, 403);
    bookDisplayCheck($httpDenied['data'] === null, 'permission denial keeps standard error envelope');

    fwrite(STDOUT, 'PASS book-display service/audit/HTTP checks; retained schemas: '
        . $v2Schema . ', ' . $legacySchema . ', ' . $myisamSchema . "; synthetic audit history retained.\n");
} catch (Throwable $error) {
    $safe = preg_replace('/[^A-Za-z0-9 _.:()-]/', '?', $stage);
    fwrite(STDERR, 'FAIL ' . (is_string($safe) ? $safe : 'book-display fixture failure')
        . '; type=' . get_class($error) . '; code=' . (string) $error->getCode() . '; line=' . $error->getLine() . "\n");
    $failures[] = $error;
} finally {
    bookDisplayStopServer($server);
    if ($root instanceof PDO) {
        foreach ($createdTriggers as [$schema, $trigger]) {
            try {
                bookDisplayDropTrigger($root, $schema, $trigger);
            } catch (Throwable) {
                fwrite(STDERR, 'WARN could not drop exact synthetic trigger ' . $schema . '.' . $trigger . "\n");
            }
        }
        foreach ($createdAccounts as $account) {
            try {
                $root->exec("DROP USER IF EXISTS $account");
            } catch (Throwable) {
                fwrite(STDERR, "WARN could not drop exact synthetic account.\n");
            }
        }
    }
}
if ($failures !== []) {
    exit(1);
}
