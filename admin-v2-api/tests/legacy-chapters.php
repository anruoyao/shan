<?php
declare(strict_types=1);

use Shan\AdminV2\Audit;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\LegacyReadModel;
use Shan\AdminV2\Rbac;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/LegacyReadModel.php';

function legacyChapterCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function legacyChapterNotFound(callable $callback): string
{
    try {
        $callback();
    } catch (HttpException $error) {
        legacyChapterCheck($error->status === 404, 'Hidden and missing books must both return 404.');
        return $error->getMessage();
    }
    throw new RuntimeException('Expected the book to be hidden with HTTP 404.');
}

function legacyChapterHttpRequest(string $uri, string $token, array $query, array $environment): array
{
    $bootstrap = var_export(dirname(__DIR__) . '/public/index.php', true);
    $code = '$_SERVER["REQUEST_METHOD"] = "GET";'
        . '$_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
        . '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export($token === '' ? '' : 'Bearer ' . $token, true) . ';'
        . '$_SERVER["HTTP_X_REQUEST_ID"] = bin2hex(random_bytes(16));'
        . '$_SERVER["HTTP_USER_AGENT"] = "isolated chapter read test";'
        . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
        . '$_GET = ' . var_export($query, true) . ';'
        . 'require ' . $bootstrap . ';';

    $childEnvironment = [];
    foreach ([
        'ADMIN_V2_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD',
        'ADMIN_V2_LEGACY_DSN', 'ADMIN_V2_LEGACY_DB_USER', 'ADMIN_V2_LEGACY_DB_PASSWORD',
    ] as $name) {
        if (array_key_exists($name, $environment)) {
            $childEnvironment[$name] = $environment[$name];
        }
    }
    foreach (['ADMIN_V2_ARCHIVE_DSN', 'ADMIN_V2_ARCHIVE_DB_USER', 'ADMIN_V2_ARCHIVE_DB_PASSWORD'] as $name) {
        $childEnvironment[$name] = '';
    }

    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $childEnvironment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated chapter route test.');
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($body)) {
        throw new RuntimeException('Isolated chapter HTTP route process failed.');
    }
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Isolated chapter HTTP route returned invalid JSON.');
    }
    return $response;
}

if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    throw new RuntimeException('Refusing database access without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.');
}
$dsn = getenv('ADMIN_V2_DSN') ?: '';
$legacyDsn = getenv('ADMIN_V2_LEGACY_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4'
    || $legacyDsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_v2_legacy_fixture;charset=utf8mb4') {
    throw new RuntimeException('Refusing connections outside the isolated Admin V2 and synthetic legacy fixtures.');
}

$db = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$dbUser = getenv('ADMIN_V2_DB_USER') ?: '';
$dbPassword = getenv('ADMIN_V2_DB_PASSWORD') ?: '';
$legacyUser = getenv('ADMIN_V2_LEGACY_DB_USER') ?: (getenv('ADMIN_V2_DB_USER') ?: '');
$legacyPassword = getenv('ADMIN_V2_LEGACY_DB_PASSWORD') ?: (getenv('ADMIN_V2_DB_PASSWORD') ?: '');
$legacy = new PDO(
    $legacyDsn,
    $legacyUser,
    $legacyPassword,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

$permissionCheck = $db->prepare('SELECT code FROM ay_v2_permissions WHERE code = :code');
$permissionCheck->execute(['code' => 'chapters.read']);
if (!$permissionCheck->fetchColumn()) {
    throw new RuntimeException('Apply the isolated chapters.read permission seed before running this test.');
}

$suffix = bin2hex(random_bytes(5));
$userIds = [];
$roleIds = [];
$tokens = [
    'reader' => bin2hex(random_bytes(32)),
    'outsider' => bin2hex(random_bytes(32)),
    'books_only' => bin2hex(random_bytes(32)),
    'chapters_only' => bin2hex(random_bytes(32)),
];
$db->beginTransaction();
try {
    $insertUser = $db->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, legacy_member_ucode, active, created_at, updated_at)
         VALUES (:username, :display_name, :email, :password_hash, :legacy_member_ucode, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    foreach ([
        'reader' => ['101001', 'Synthetic chapter reader'],
        'outsider' => ['101099', 'Synthetic chapter outsider'],
        'books_only' => ['101001', 'Synthetic books-only reader'],
        'chapters_only' => ['101001', 'Synthetic chapters-only reader'],
    ] as $key => [$ucode, $displayName]) {
        $insertUser->execute([
            'username' => 'chapter_' . $key . '_' . $suffix,
            'display_name' => $displayName,
            'email' => '',
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'legacy_member_ucode' => $ucode,
        ]);
        $userIds[$key] = (int) $db->lastInsertId();
    }

    $insertRole = $db->prepare(
        'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
         VALUES (:code, :name, :description, :scope, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    foreach ([
        'self' => ['self', ['books.read', 'chapters.read']],
        'assigned' => ['assigned', ['books.read', 'chapters.read']],
        'books_only' => ['self', ['books.read']],
        'chapters_only' => ['self', ['chapters.read']],
    ] as $key => [$scope, $permissions]) {
        $insertRole->execute([
            'code' => 'chapter_' . $key . '_' . $suffix,
            'name' => 'Chapter ' . $key . ' test',
            'description' => 'synthetic chapter test',
            'scope' => $scope,
        ]);
        $roleIds[$key] = (int) $db->lastInsertId();
    }

    $insertPermission = $db->prepare(
        'INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at)
         VALUES (:role_id, :permission_code, UTC_TIMESTAMP(6))'
    );
    foreach ($roleIds as $key => $roleId) {
        $permissions = match ($key) {
            'self', 'assigned' => ['books.read', 'chapters.read'],
            'books_only' => ['books.read'],
            'chapters_only' => ['chapters.read'],
        };
        foreach ($permissions as $permission) {
            $insertPermission->execute(['role_id' => $roleId, 'permission_code' => $permission]);
        }
    }

    $insertUserRole = $db->prepare(
        'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
    );
    $insertUserRole->execute(['user_id' => $userIds['reader'], 'role_id' => $roleIds['self']]);
    $insertUserRole->execute(['user_id' => $userIds['reader'], 'role_id' => $roleIds['assigned']]);
    $insertUserRole->execute(['user_id' => $userIds['outsider'], 'role_id' => $roleIds['self']]);
    $insertUserRole->execute(['user_id' => $userIds['books_only'], 'role_id' => $roleIds['books_only']]);
    $insertUserRole->execute(['user_id' => $userIds['chapters_only'], 'role_id' => $roleIds['chapters_only']]);

    $insertScope = $db->prepare(
        'INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at)
         VALUES (:role_id, "books", :book_id, UTC_TIMESTAMP(6))'
    );
    $insertScope->execute(['role_id' => $roleIds['assigned'], 'book_id' => '11002']);

    $insertToken = $db->prepare(
        'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
         VALUES (:user_id, :token_hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR))'
    );
    foreach ($tokens as $key => $token) {
        $insertToken->execute([
            'user_id' => $userIds[$key],
            'token_hash' => hash('sha256', $token),
        ]);
    }
    $db->commit();

    $user = ['id' => $userIds['reader'], 'legacy_member_ucode' => '101001'];
    $outsider = ['id' => $userIds['outsider'], 'legacy_member_ucode' => '101099'];
    $rbac = new Rbac($db, new Audit($db));
    $readModel = new LegacyReadModel($legacy, $rbac);

    $own = $readModel->chapters($user, '11001', 1, 10, '');
    legacyChapterCheck($own['connected'] === true && $own['book']['id'] === '11001', 'Self-scoped parent book should be available.');
    legacyChapterCheck(
        array_column($own['records'], 'id') === ['1100102', '1100101']
            && array_map('intval', array_column($own['records'], 'status')) === [2, 1],
        'Chapter IDs must map from xid as strings and preserve fixture statuses.'
    );
    legacyChapterCheck(
        array_keys($own['records'][0]) === ['id', 'title', 'status'],
        'Chapter rows must not expose body or unrelated legacy columns.'
    );

    $assigned = $readModel->chapters($user, '11002', 1, 10, '测试章节·海');
    legacyChapterCheck(
        $assigned['total'] === 1 && $assigned['records'][0]['id'] === '1100201',
        'Assigned-book scope and literal title search should return the matching synthetic chapter.'
    );

    $hiddenMessage = legacyChapterNotFound(fn() => $readModel->chapters($outsider, '11002', 1, 10, ''));
    $missingMessage = legacyChapterNotFound(fn() => $readModel->chapters($outsider, '99999', 1, 10, ''));
    legacyChapterCheck($hiddenMessage === $missingMessage, 'Unauthorized and unknown parent books must have the same 404 response.');

    $childEnvironment = [
        'ADMIN_V2_DSN' => $dsn,
        'ADMIN_V2_DB_USER' => $dbUser,
        'ADMIN_V2_DB_PASSWORD' => $dbPassword,
        'ADMIN_V2_LEGACY_DSN' => $legacyDsn,
        'ADMIN_V2_LEGACY_DB_USER' => $legacyUser,
        'ADMIN_V2_LEGACY_DB_PASSWORD' => $legacyPassword,
    ];
    $unauthenticated = legacyChapterHttpRequest('/api/v2/admin/books/11001/chapters', '', [], $childEnvironment);
    legacyChapterCheck((int) ($unauthenticated['code'] ?? 0) === 401, 'Chapter route must reject requests without a bearer token.');

    $booksOnly = legacyChapterHttpRequest(
        '/api/v2/admin/books/11001/chapters',
        $tokens['books_only'],
        [],
        $childEnvironment
    );
    legacyChapterCheck((int) ($booksOnly['code'] ?? 0) === 403, 'books.read without chapters.read must be rejected.');

    $chaptersOnly = legacyChapterHttpRequest(
        '/api/v2/admin/books/11001/chapters',
        $tokens['chapters_only'],
        [],
        $childEnvironment
    );
    legacyChapterCheck((int) ($chaptersOnly['code'] ?? 0) === 403, 'chapters.read without books.read must be rejected.');

    $selfPageOne = legacyChapterHttpRequest(
        '/api/v2/admin/books/11001/chapters',
        $tokens['reader'],
        ['current' => 1, 'size' => 1],
        $childEnvironment
    );
    legacyChapterCheck(
        (int) ($selfPageOne['code'] ?? 0) === 200
            && ($selfPageOne['data']['current'] ?? 0) === 1
            && ($selfPageOne['data']['size'] ?? 0) === 1
            && ($selfPageOne['data']['total'] ?? 0) === 2
            && ($selfPageOne['data']['records'][0]['id'] ?? '') === '1100102',
        'Self-scoped HTTP read must paginate with string chapter IDs.'
    );
    legacyChapterCheck(
        array_keys($selfPageOne['data']['records'][0] ?? []) === ['id', 'title', 'status']
            && !array_key_exists('content', $selfPageOne['data']['records'][0] ?? []),
        'HTTP projection must not include chapter body or unrelated fields.'
    );

    $selfPageTwo = legacyChapterHttpRequest(
        '/api/v2/admin/books/11001/chapters',
        $tokens['reader'],
        ['current' => 2, 'size' => 1],
        $childEnvironment
    );
    legacyChapterCheck(
        (int) ($selfPageTwo['code'] ?? 0) === 200
            && ($selfPageTwo['data']['current'] ?? 0) === 2
            && ($selfPageTwo['data']['records'][0]['id'] ?? '') === '1100101',
        'HTTP page two must return the next chapter in deterministic order.'
    );

    $assignedHttp = legacyChapterHttpRequest(
        '/api/v2/admin/books/11002/chapters',
        $tokens['reader'],
        ['current' => 1, 'size' => 10],
        $childEnvironment
    );
    legacyChapterCheck(
        (int) ($assignedHttp['code'] ?? 0) === 200
            && ($assignedHttp['data']['records'][0]['id'] ?? '') === '1100201',
        'HTTP read must honor an explicitly assigned parent-book scope.'
    );

    $searchHttp = legacyChapterHttpRequest(
        '/api/v2/admin/books/11001/chapters',
        $tokens['reader'],
        ['current' => 1, 'size' => 10, 'keyword' => '测试章节·川'],
        $childEnvironment
    );
    legacyChapterCheck(
        (int) ($searchHttp['code'] ?? 0) === 200
            && ($searchHttp['data']['total'] ?? 0) === 1
            && ($searchHttp['data']['records'][0]['id'] ?? '') === '1100102',
        'HTTP search must filter the chapter title and total consistently.'
    );

    $hiddenHttp = legacyChapterHttpRequest(
        '/api/v2/admin/books/11002/chapters',
        $tokens['outsider'],
        [],
        $childEnvironment
    );
    $missingHttp = legacyChapterHttpRequest(
        '/api/v2/admin/books/99999/chapters',
        $tokens['outsider'],
        [],
        $childEnvironment
    );
    legacyChapterCheck(
        (int) ($hiddenHttp['code'] ?? 0) === 404
            && ($hiddenHttp['msg'] ?? '') === ($missingHttp['msg'] ?? '')
            && (int) ($missingHttp['code'] ?? 0) === 404,
        'HTTP responses for an out-of-scope and unknown parent book must be indistinguishable 404s.'
    );

    $offline = (new LegacyReadModel(null, $rbac))->chapters($user, '11001', 1, 10, '');
    legacyChapterCheck(
        $offline['connected'] === false && $offline['records'] === [] && $offline['total'] === 0,
        'Missing legacy connection must return an explicit unavailable empty page.'
    );
    echo "PASS: chapter service and isolated HTTP authorization, scope, projection, search, and pagination\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $cleanup = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $cleanup->beginTransaction();
    try {
        $validUserIds = array_values(array_filter($userIds, static fn(int $id): bool => $id > 0));
        if ($validUserIds) {
            $holders = implode(',', array_fill(0, count($validUserIds), '?'));
            foreach ([['ay_v2_tokens', 'user_id'], ['ay_v2_user_roles', 'user_id']] as [$table, $column]) {
                $statement = $cleanup->prepare("DELETE FROM {$table} WHERE {$column} IN ({$holders})");
                $statement->execute($validUserIds);
            }
            $statement = $cleanup->prepare("DELETE FROM ay_v2_users WHERE id IN ({$holders})");
            $statement->execute($validUserIds);
        }
        $validRoleIds = array_values(array_filter($roleIds, static fn(int $id): bool => $id > 0));
        if ($validRoleIds) {
            $holders = implode(',', array_fill(0, count($validRoleIds), '?'));
            foreach ([['ay_v2_role_permissions', 'role_id'], ['ay_v2_role_scopes', 'role_id']] as [$table, $column]) {
                $statement = $cleanup->prepare("DELETE FROM {$table} WHERE {$column} IN ({$holders})");
                $statement->execute($validRoleIds);
            }
            $statement = $cleanup->prepare("DELETE FROM ay_v2_roles WHERE id IN ({$holders})");
            $statement->execute($validRoleIds);
        }
        $cleanup->commit();
    } catch (Throwable $error) {
        if ($cleanup->inTransaction()) {
            $cleanup->rollBack();
        }
        throw $error;
    }
}
