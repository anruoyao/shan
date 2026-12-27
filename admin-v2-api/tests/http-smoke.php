<?php
declare(strict_types=1);

// With the isolated test credentials already in the environment:
// ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php admin-v2-api/tests/http-smoke.php
// Does not load .env. Synthetic audit events remain in the test schema.
const HTTP_SMOKE_DSN = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
const HTTP_SMOKE_API = '/api/v2/admin';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || getenv('ADMIN_V2_DSN') !== HTTP_SMOKE_DSN) {
    fwrite(STDERR, "FAIL isolation guard: the exact localhost:13306 test DSN and test opt-in are required.\n");
    exit(2);
}

// Neither the parent nor the PHP server should emit request or exception data.
ini_set('display_errors', '0');
ini_set('log_errors', '0');

final class HttpSmokeFailure extends RuntimeException
{
}

function httpSmokeCheck(bool $ok, string $stage, ?int $status = null): void
{
    if (!$ok) {
        throw new HttpSmokeFailure($stage . ($status === null ? '' : " (HTTP $status)"));
    }
}

function httpSmokeConnect(string $user, string $password): PDO
{
    return new PDO(HTTP_SMOKE_DSN, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

function httpSmokeLookup(PDO $db, string $sql, string $value): int
{
    $statement = $db->prepare($sql);
    $statement->execute([$value]);
    return (int) $statement->fetchColumn();
}

function httpSmokeSeedActor(PDO $db, string $name, string $password): int
{
    $superRoleId = (int) $db->query("SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1")->fetchColumn();
    httpSmokeCheck($superRoleId > 0, 'seeded super-admin role');
    $db->beginTransaction();
    try {
        $db->prepare(
            'INSERT INTO ay_v2_users (username, display_name, password_hash, active, created_at, updated_at)
             VALUES (?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$name, 'HTTP smoke actor', password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int) $db->lastInsertId();
        httpSmokeCheck($id > 0, 'synthetic actor insert');
        $db->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))')
            ->execute([$id, $superRoleId]);
        $db->commit();
        return $id;
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

function httpSmokeCleanup(PDO $db, string $actorName, string $targetName, string $roleCode): void
{
    // Use the preflighted exact names, not response IDs: an HTTP write could
    // commit even if the response was lost. Preserve the append-only audit chain.
    $db->beginTransaction();
    try {
        foreach ([
            'DELETE t FROM ay_v2_tokens t JOIN ay_v2_users u ON u.id = t.user_id WHERE u.username IN (?, ?)',
            'DELETE ur FROM ay_v2_user_roles ur JOIN ay_v2_users u ON u.id = ur.user_id WHERE u.username IN (?, ?)',
            'DELETE FROM ay_v2_users WHERE username IN (?, ?)',
        ] as $sql) {
            $db->prepare($sql)->execute([$actorName, $targetName]);
        }
        $db->prepare("DELETE FROM ay_v2_login_attempts WHERE ip_address = '127.0.0.1' AND username_hash IN (?, ?)")
            ->execute([hash('sha256', $actorName), hash('sha256', $targetName)]);
        foreach ([
            'DELETE p FROM ay_v2_role_permissions p JOIN ay_v2_roles r ON r.id = p.role_id WHERE r.code = ?',
            'DELETE s FROM ay_v2_role_scopes s JOIN ay_v2_roles r ON r.id = s.role_id WHERE r.code = ?',
            'DELETE FROM ay_v2_roles WHERE code = ?',
        ] as $sql) {
            $db->prepare($sql)->execute([$roleCode]);
        }
        $db->commit();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

function httpSmokeAddress(): string
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    httpSmokeCheck(is_resource($socket), 'reserve loopback port');
    try {
        $address = stream_socket_get_name($socket, false);
        httpSmokeCheck(is_string($address) && preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/D', $address) === 1, 'loopback address');
        return $address;
    } finally {
        fclose($socket);
    }
}

/** @param resource $server @param resource $serverLog */
function httpSmokeWaitForServer($server, $serverLog, string $origin): void
{
    stream_set_blocking($serverLog, false);
    $deadline = microtime(true) + 5;
    $output = '';
    do {
        httpSmokeCheck(proc_get_status($server)['running'], 'PHP server exited during startup');
        $output .= (string) stream_get_contents($serverLog, 8192);
        // A connect probe alone could hit an unrelated process that got the port
        // after we released it. Require the owned child's successful bind banner.
        if (str_contains($output, 'Development Server (' . $origin . ') started')) {
            return;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);
    throw new HttpSmokeFailure('PHP server startup timeout');
}

/** @param resource $server */
function httpSmokeStopServer($server): void
{
    if (proc_get_status($server)['running']) {
        proc_terminate($server);
        $deadline = microtime(true) + 1;
        do {
            if (!proc_get_status($server)['running']) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        if (proc_get_status($server)['running']) {
            proc_terminate($server, 9);
        }
    }
    proc_close($server); // Wait for this process only; never signal a PID found by port.
}

function httpSmokeLogin(Closure $request, string $stage, string $userName, string $password): string
{
    $session = $request($stage, 'POST', '/auth/login', 200, null, ['userName' => $userName, 'password' => $password]);
    $token = $session['token'] ?? null;
    httpSmokeCheck(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
        && is_string($session['expiresAt'] ?? null), $stage . ' response', 200);
    return $token;
}

/** @param resource $server @param resource $serverLog */
function httpSmokeClient($server, $serverLog, string $origin): Closure
{
    return static function (
        string $stage,
        string $method,
        string $path,
        int $expectedStatus,
        ?string $token = null,
        ?array $payload = null
    ) use ($server, $serverLog, $origin): ?array {
        httpSmokeCheck(proc_get_status($server)['running'], $stage . ' server exited');
        $requestId = bin2hex(random_bytes(16));
        $headers = [
            'Accept: application/json', 'Connection: close', 'Origin: ' . $origin,
            'User-Agent: Shan-Admin-V2-HTTP-Smoke', 'X-Request-ID: ' . $requestId,
        ];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $options = ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5.0];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $options['header'] = $headers;
        $context = stream_context_create(['http' => $options]);
        $body = file_get_contents($origin . HTTP_SMOKE_API . $path, false, $context, 0, 1_048_577);
        stream_get_contents($serverLog, 65536); // Drain private logs; never print them.
        $lines = $http_response_header ?? [];
        preg_match('/\AHTTP\/1\.[01] ([1-5][0-9]{2})(?: |\z)/D', $lines[0] ?? '', $statusMatch);
        $status = isset($statusMatch[1]) ? (int) $statusMatch[1] : null;
        httpSmokeCheck($status === $expectedStatus, $stage . ' status', $status);
        httpSmokeCheck(is_string($body) && strlen($body) <= 1_048_576, $stage . ' body read', $status);

        $actualHeaders = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $actualHeaders[strtolower($name)] = trim($value);
            }
        }
        $contentType = explode(';', strtolower($actualHeaders['content-type'] ?? ''))[0];
        $cache = array_map('trim', explode(',', strtolower($actualHeaders['cache-control'] ?? '')));
        httpSmokeCheck($contentType === 'application/json' && in_array('no-store', $cache, true)
            && in_array('private', $cache, true)
            && ($actualHeaders['x-content-type-options'] ?? '') === 'nosniff'
            && ($actualHeaders['x-frame-options'] ?? '') === 'DENY'
            && ($actualHeaders['referrer-policy'] ?? '') === 'no-referrer'
            && ($actualHeaders['x-request-id'] ?? '') === $requestId
            && ($actualHeaders['access-control-allow-origin'] ?? '') === $origin
            && strtolower($actualHeaders['vary'] ?? '') === 'origin', $stage . ' headers', $status);

        $json = json_decode($body, true, 32);
        httpSmokeCheck(is_array($json) && ($json['code'] ?? null) === $status && is_string($json['msg'] ?? null)
            && array_key_exists('data', $json) && ($status < 400 ? is_array($json['data']) : $json['data'] === null),
            $stage . ' JSON envelope', $status);
        return $json['data'];
    };
}

function httpSmokeCheckAccount(array $account, string $username, int $id, string $password, string $stage): void
{
    $publicFields = ['id', 'username', 'display_name', 'email', 'legacy_member_ucode', 'active', 'created_at', 'updated_at', 'roles'];
    httpSmokeCheck($id > 0 && (int) ($account['id'] ?? 0) === $id && ($account['username'] ?? null) === $username
        && !array_diff(array_keys($account), $publicFields)
        && !str_contains(json_encode($account, JSON_THROW_ON_ERROR), $password), $stage);
}

function httpSmokeRun(
    Closure $request,
    PDO $db,
    int $actorId,
    string $actorName,
    string $actorPassword,
    string $targetName,
    string $targetPassword,
    string $roleCode
): void {
    foreach (['/me', '/channel-audit', '/archives'] as $path) {
        $request('unauthenticated ' . $path, 'GET', $path, 401);
    }
    $token = httpSmokeLogin($request, 'actor JSON login', $actorName, $actorPassword);
    $me = $request('actor profile', 'GET', '/me', 200, $token);
    httpSmokeCheck($me['userId'] === $actorId && $me['userName'] === $actorName
        && in_array('super_admin', $me['roles'] ?? [], true), 'actor profile data', 200);
    $menus = $request('actor menus', 'GET', '/menus', 200, $token);
    $protectedMenus = ['/admin/accounts', '/admin/roles', '/admin/channel-audit', '/admin/archives'];
    httpSmokeCheck(!array_diff($protectedMenus, array_column($menus, 'path')), 'actor menu permissions', 200);

    $role = $request('create role', 'POST', '/roles', 200, $token, [
        'code' => $roleCode, 'name' => 'HTTP smoke role', 'dataScope' => 'self', 'permissions' => ['dashboard.read'],
    ]);
    $roleId = httpSmokeLookup($db, 'SELECT id FROM ay_v2_roles WHERE code = ?', $roleCode);
    httpSmokeCheck($roleId > 0 && (int) ($role['id'] ?? 0) === $roleId && ($role['code'] ?? null) === $roleCode, 'created role identity', 200);
    $roleUpdate = $request('update role', 'PUT', "/roles/$roleId", 200, $token, ['description' => 'HTTP smoke updated']);
    httpSmokeCheck(($roleUpdate['description'] ?? null) === 'HTTP smoke updated'
        && ($roleUpdate['permissions'] ?? null) === ['dashboard.read'], 'updated role data', 200);

    $account = $request('create account', 'POST', '/accounts', 201, $token, [
        'userName' => $targetName, 'displayName' => 'HTTP smoke target',
        'password' => $targetPassword, 'legacyMemberUcode' => null, 'roleIds' => [$roleId],
    ]);
    $id = httpSmokeLookup($db, 'SELECT id FROM ay_v2_users WHERE username = ?', $targetName);
    httpSmokeCheckAccount($account, $targetName, $id, $targetPassword, 'created account identity and redaction');
    $page = $request('account list', 'GET', '/accounts?current=1&size=10&keyword=' . rawurlencode($targetName), 200, $token);
    httpSmokeCheck(($page['total'] ?? null) === 1 && ($page['current'] ?? null) === 1 && ($page['size'] ?? null) === 10
        && is_array($page['records'][0] ?? null) && count($page['records']) === 1, 'account list data', 200);
    httpSmokeCheckAccount($page['records'][0], $targetName, $id, $targetPassword, 'listed account identity and redaction');
    $updated = $request('update account', 'PUT', "/accounts/$id", 200, $token, ['displayName' => 'HTTP smoke updated']);
    httpSmokeCheckAccount($updated, $targetName, $id, $targetPassword, 'updated account identity and redaction');
    httpSmokeCheck(($updated['display_name'] ?? null) === 'HTTP smoke updated'
        && array_column($updated['roles'] ?? [], 'id') === [$roleId], 'updated account data', 200);
    $effective = $request('effective permissions', 'GET', "/accounts/$id/permissions", 200, $token);
    httpSmokeCheck(($effective['userId'] ?? null) === $id && ($effective['active'] ?? null) === true
        && ($effective['permissions'] ?? null) === ['dashboard.read']
        && array_column($effective['roles'] ?? [], 'code') === [$roleCode], 'effective permissions data', 200);

    $targetToken = httpSmokeLogin($request, 'target JSON login', $targetName, $targetPassword);
    $target = $request('target profile', 'GET', '/me', 200, $targetToken);
    httpSmokeCheck(($target['userId'] ?? null) === $id, 'target token identity', 200);
    $targetMenus = $request('target menus', 'GET', '/menus', 200, $targetToken);
    httpSmokeCheck(array_column($targetMenus, 'path') === ['/admin/dashboard'], 'target menu permissions', 200);
    foreach (['/accounts', '/channel-audit', '/archives'] as $path) {
        $request('target forbidden ' . $path, 'GET', $path, 403, $targetToken);
    }
    $revoked = $request('revoke target tokens', 'POST', "/accounts/$id/tokens/revoke", 200, $token);
    httpSmokeCheck(($revoked['userId'] ?? null) === $id && ($revoked['revokedCount'] ?? null) === 1, 'revocation result', 200);
    $request('revoked target token', 'GET', '/me', 401, $targetToken);

    $channels = $request('channel audit', 'GET', '/channel-audit?current=1&size=1&ip=192.0.2.249', 200, $token);
    httpSmokeCheck(is_array($channels['records'] ?? null) && is_int($channels['total'] ?? null)
        && ($channels['summary']['total'] ?? null) === $channels['total']
        && ($channels['size'] ?? null) === 1, 'channel audit page data', 200);
    $archives = $request('archives metadata', 'GET', '/archives', 200, $token);
    httpSmokeCheck(array_is_list($archives) && count($archives) <= 100, 'archives metadata list', 200);
    $request('audit delete is unavailable', 'DELETE', '/audit', 404, $token);
    $request('audit clear is unavailable', 'POST', '/audit/clear', 404, $token);

    $logout = $request('actor logout', 'POST', '/auth/logout', 200, $token);
    httpSmokeCheck(($logout['loggedOut'] ?? null) === true, 'actor logout data', 200);
    $request('logged out actor token', 'GET', '/me', 401, $token);
}

$appUser = getenv('ADMIN_V2_DB_USER') ?: '';
$appPassword = getenv('ADMIN_V2_DB_PASSWORD') ?: '';
$rootPassword = getenv('MYSQL_ROOT_PASSWORD') ?: '';
if (preg_match('/\Ashan_[a-z0-9_]{1,25}\z/D', $appUser) !== 1
    || in_array($appUser, ['shan_v2_archivist', 'shan_legacy_audit'], true)
    || $appPassword === '' || $rootPassword === '' || $appPassword === $rootPassword) {
    fwrite(STDERR, "FAIL isolated credential guard.\n");
    exit(2);
}

$stage = 'database connections';
$failures = [];
$cleanupNeeded = false;
$server = null;
$pipes = [];
try {
    $db = httpSmokeConnect($appUser, $appPassword);
    $cleanup = httpSmokeConnect('root', $rootPassword); // Never inherited by the HTTP child.
    $suffix = bin2hex(random_bytes(12));
    $actorName = 'http_smoke_actor_' . $suffix;
    $targetName = 'http_smoke_target_' . $suffix;
    $roleCode = 'http_smoke_role_' . $suffix;
    $stage = 'fixture ownership check';
    httpSmokeCheck(httpSmokeLookup($db, 'SELECT id FROM ay_v2_users WHERE username = ?', $actorName) === 0
        && httpSmokeLookup($db, 'SELECT id FROM ay_v2_users WHERE username = ?', $targetName) === 0
        && httpSmokeLookup($db, 'SELECT id FROM ay_v2_roles WHERE code = ?', $roleCode) === 0, $stage);
    $cleanupNeeded = true;
    $stage = 'seed synthetic actor';
    $actorPassword = bin2hex(random_bytes(24));
    $targetPassword = bin2hex(random_bytes(24));
    $actorId = httpSmokeSeedActor($db, $actorName, $actorPassword);

    $stage = 'start loopback PHP server';
    $address = httpSmokeAddress();
    $origin = 'http://' . $address;
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $server = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'error_log=' . $nullDevice,
            '-S', $address, '-t', 'public', 'tests/fixtures/previous-api.php'],
        [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        [
            'ADMIN_V2_DSN' => HTTP_SMOKE_DSN, 'ADMIN_V2_DB_USER' => $appUser, 'ADMIN_V2_DB_PASSWORD' => $appPassword,
            'ADMIN_V2_TOKEN_TTL' => '900', 'ADMIN_V2_ALLOWED_ORIGINS' => $origin,
            'ADMIN_V2_LEGACY_DSN' => '', 'ADMIN_V2_LEGACY_DB_USER' => '', 'ADMIN_V2_LEGACY_DB_PASSWORD' => '',
            'ADMIN_V2_ARCHIVE_DSN' => '', 'ADMIN_V2_ARCHIVE_DB_USER' => '', 'ADMIN_V2_ARCHIVE_DB_PASSWORD' => '',
            'ADMIN_V2_ARCHIVE_DIR' => '',
        ]
    );
    httpSmokeCheck(is_resource($server), $stage);
    httpSmokeWaitForServer($server, $pipes[2], $origin);
    $stage = 'HTTP checks';
    httpSmokeRun(httpSmokeClient($server, $pipes[2], $origin), $db, $actorId, $actorName, $actorPassword,
        $targetName, $targetPassword, $roleCode);
} catch (HttpSmokeFailure $error) {
    $failures[] = $error->getMessage();
} catch (Throwable) {
    $failures[] = $stage;
} finally {
    if (is_resource($server)) {
        try {
            if (isset($pipes[2]) && is_resource($pipes[2])) {
                fclose($pipes[2]);
            }
            httpSmokeStopServer($server);
        } catch (Throwable) {
            $failures[] = 'stop loopback PHP server';
        }
    }
    if ($cleanupNeeded) {
        try {
            httpSmokeCleanup($cleanup, $actorName, $targetName, $roleCode);
        } catch (Throwable) {
            $failures[] = 'clean up synthetic fixtures';
        }
    }
}

if ($failures) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . "\n");
    }
    exit(1);
}
echo "PASS Admin V2 loopback HTTP smoke: auth, accounts, roles, audit guards and headers.\n";
