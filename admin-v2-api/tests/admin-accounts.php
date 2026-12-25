<?php
declare(strict_types=1);

use Shan\AdminV2\AdminAccounts;
use Shan\AdminV2\Audit;
use Shan\AdminV2\Auth;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Rbac;

final class AdminAccountsBarrierPdo extends PDO
{
    private $barrier;
    private bool $signaled = false;

    public function __construct(string $dsn, ?string $username, ?string $password, array $options, $barrier)
    {
        parent::__construct($dsn, $username, $password, $options);
        $this->barrier = $barrier;
    }

    public function beginTransaction(): bool
    {
        if (!$this->signaled && is_resource($this->barrier)) {
            $this->signaled = true;
            fwrite($this->barrier, "prelock\n");
            fflush($this->barrier);
        }
        return parent::beginTransaction();
    }
}

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/Auth.php';
require dirname(__DIR__) . '/src/AdminAccounts.php';

function adminAccountsCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function adminAccountsExpectStatus(callable $callback, int $status, string $label): void
{
    try {
        $callback();
    } catch (HttpException $error) {
        adminAccountsCheck($error->status === $status, $label . ': expected HTTP ' . $status . ', got ' . $error->status);
        return;
    }
    throw new RuntimeException($label . ': expected an HTTP exception.');
}

function adminAccountsHttpRequest(string $method, string $uri, string $token): array
{
    $bootstrap = var_export(dirname(__DIR__) . '/public/index.php', true);
    $code = '$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';'
        . '$_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
        . '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export('Bearer ' . $token, true) . ';'
        . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
        . 'require ' . $bootstrap . ';';
    $environment = [];
    foreach (['ADMIN_V2_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD', 'ADMIN_V2_TOKEN_TTL'] as $name) {
        $value = getenv($name);
        if (is_string($value)) {
            $environment[$name] = $value;
        }
    }
    // Route tests must never inherit a deployment's legacy/archive connections.
    $environment['ADMIN_V2_LEGACY_DSN'] = '';
    $environment['ADMIN_V2_LEGACY_DB_USER'] = '';
    $environment['ADMIN_V2_LEGACY_DB_PASSWORD'] = '';
    $environment['ADMIN_V2_ARCHIVE_DSN'] = '';
    $environment['ADMIN_V2_ARCHIVE_DB_USER'] = '';
    $environment['ADMIN_V2_ARCHIVE_DB_PASSWORD'] = '';
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated Admin V2 HTTP route test.');
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($body)) {
        throw new RuntimeException('Admin V2 HTTP route process failed: ' . trim((string) $errors));
    }
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Admin V2 HTTP route returned invalid JSON.');
    }
    return $response;
}

if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    throw new RuntimeException('Refusing account writes without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.');
}
$dsn = getenv('ADMIN_V2_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4') {
    throw new RuntimeException('Refusing account writes outside the isolated localhost:13306 test schema.');
}
$db = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$suffix = bin2hex(random_bytes(5));
$actorName = 'account_test_actor_' . $suffix;
$managerName = 'account_test_manager_' . $suffix;
$targetName = 'account_test_target_' . $suffix;
$roleCode = 'account_test_role_' . $suffix;
$managerRoleCode = 'account_test_mgr_' . $suffix;
$actorId = 0;
$managerId = 0;
$roleId = 0;
$managerRoleId = 0;
$targetId = 0;
$audit = new Audit($db);
$rbac = new Rbac($db, $audit);
$accounts = new AdminAccounts($db, $rbac, $audit);
$_SERVER['HTTP_USER_AGENT'] = 'isolated admin-account test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_X_REQUEST_ID'] = bin2hex(random_bytes(16));

try {
    $superRoleId = (int) $db->query("SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1")->fetchColumn();
    adminAccountsCheck($superRoleId > 0, 'The isolated test schema must have its seeded super_admin role.');
    $role = $db->prepare(
        'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
         VALUES (:code, :name, :description, :scope, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $role->execute(['code' => $roleCode, 'name' => '账号集成测试角色', 'description' => '', 'scope' => 'self']);
    $roleId = (int) $db->lastInsertId();
    $permission = $db->prepare(
        'INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at)
         VALUES (:role_id, :permission, UTC_TIMESTAMP(6))'
    );
    $permission->execute(['role_id' => $roleId, 'permission' => 'dashboard.read']);
    $role->execute(['code' => $managerRoleCode, 'name' => '账号管理权限测试角色', 'description' => '', 'scope' => 'self']);
    $managerRoleId = (int) $db->lastInsertId();
    $permission->execute(['role_id' => $managerRoleId, 'permission' => 'books.read']);
    $permission->execute(['role_id' => $managerRoleId, 'permission' => 'accounts.manage']);
    $permission->execute(['role_id' => $managerRoleId, 'permission' => 'accounts.read']);
    $actor = $db->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
         VALUES (:username, :name, \'\', :hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $actor->execute(['username' => $actorName, 'name' => '集成测试操作者', 'hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
    $actorId = (int) $db->lastInsertId();
    $manager = $db->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
         VALUES (:username, :name, \'\', :hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $manager->execute(['username' => $managerName, 'name' => '普通测试管理员', 'hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
    $managerId = (int) $db->lastInsertId();
    $assignActor = $db->prepare(
        'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
    );
    $assignActor->execute(['user_id' => $actorId, 'role_id' => $superRoleId]);
    $assignActor->execute(['user_id' => $managerId, 'role_id' => $managerRoleId]);
    $trustedActor = ['id' => $actorId, 'display_name' => '集成测试操作者', 'roles' => ['super_admin']];
    $regularActor = ['id' => $managerId, 'display_name' => '普通测试管理员', 'roles' => [$managerRoleCode]];
    adminAccountsExpectStatus(fn() => $accounts->create($regularActor, []), 403, 'Non-super-admin account management');
    adminAccountsExpectStatus(fn() => $accounts->list($regularActor, 1, 20, ''), 403, 'Non-super-admin account directory access');
    adminAccountsExpectStatus(fn() => $accounts->effectivePermissions($regularActor, $actorId), 403, 'Non-super-admin permission inspection');

    adminAccountsExpectStatus(fn() => Auth::hashPassword("test-password-\0invalid"), 422, 'NUL password validation');
    adminAccountsExpectStatus(fn() => $accounts->create($trustedActor, ['userName' => ['invalid']]), 422, 'Account profile scalar validation');
    adminAccountsExpectStatus(fn() => Auth::hashPassword(str_repeat('x', 73)), 422, 'Bcrypt input length validation');
    $password = str_repeat('x', 56) . bin2hex(random_bytes(8));
    $created = $accounts->create($trustedActor, [
        'userName' => $targetName,
        'displayName' => '集成测试目标账号',
        'email' => '',
        'password' => $password,
        'legacyMemberUcode' => null,
        'roleIds' => [$roleId],
    ]);
    $targetId = (int) $created['id'];
    adminAccountsCheck(!array_key_exists('password_hash', $created), 'Account response must not expose password hashes.');
    $storedHash = $db->prepare('SELECT password_hash FROM ay_v2_users WHERE id = :id');
    $storedHash->execute(['id' => $targetId]);
    $hash = (string) $storedHash->fetchColumn();
    adminAccountsCheck(password_verify($password, $hash), 'New password must be stored as a supported password hash.');
    adminAccountsCheck(!password_verify(substr($password, 0, -1) . ($password[71] === 'x' ? 'y' : 'x'), $hash), 'Every accepted password byte must participate in verification.');

    $page = $accounts->list($trustedActor, 1, 100, $targetName);
    adminAccountsCheck($page['total'] === 1 && count($page['records']) === 1, 'Account search must return the newly created account.');
    adminAccountsCheck($page['records'][0]['roles'][0]['code'] === $roleCode, 'Account list must include assigned role labels.');
    adminAccountsCheck(!array_key_exists('password_hash', $page['records'][0]), 'Account list must not expose password hashes.');
    $effective = $accounts->effectivePermissions($trustedActor, $targetId);
    adminAccountsCheck($effective['permissions'] === ['dashboard.read'], 'Effective permissions must reflect the assigned active role.');

    $routeTokenInsert = $db->prepare(
        'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
         VALUES (:user_id, :token_hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR))'
    );
    $regularToken = bin2hex(random_bytes(32));
    $routeTokenInsert->execute(['user_id' => $managerId, 'token_hash' => hash('sha256', $regularToken)]);
    $regularMenus = adminAccountsHttpRequest('GET', '/api/v2/admin/menus', $regularToken);
    adminAccountsCheck(
        (int) ($regularMenus['code'] ?? 0) === 200
        && !in_array('/admin/accounts', array_column($regularMenus['data'] ?? [], 'path'), true),
        'Non-super-admin account menus stay hidden even when accounts.read is granted.'
    );
    $privateKeyword = 'private-route-test-' . $suffix;
    $regularAccountRoute = adminAccountsHttpRequest(
        'GET',
        '/api/v2/admin/accounts?current=1&size=20&keyword=' . rawurlencode($privateKeyword),
        $regularToken
    );
    adminAccountsCheck((int) ($regularAccountRoute['code'] ?? 0) === 403,
        'Account directory HTTP route must reject a non-super-admin after permission checks.');
    $deniedRouteAudit = $db->prepare(
        "SELECT object_label, detail_json FROM ay_v2_audit_events
         WHERE action = 'access.denied' AND object_type = 'api_route' ORDER BY id DESC LIMIT 1"
    );
    $deniedRouteAudit->execute();
    $deniedRouteRow = $deniedRouteAudit->fetch();
    adminAccountsCheck(
        $deniedRouteRow && (string) $deniedRouteRow['object_label'] === '/api/v2/admin/accounts'
        && !str_contains((string) $deniedRouteRow['object_label'] . (string) $deniedRouteRow['detail_json'], $privateKeyword),
        'Denied route audit must omit query terms that may contain private search data.'
    );
    $superToken = bin2hex(random_bytes(32));
    $routeTokenInsert->execute(['user_id' => $actorId, 'token_hash' => hash('sha256', $superToken)]);
    $superAccountRoute = adminAccountsHttpRequest('GET', '/api/v2/admin/accounts?current=1&size=20', $superToken);
    adminAccountsCheck((int) ($superAccountRoute['code'] ?? 0) === 200,
        'Super-admin HTTP route must return the account directory.');

    adminAccountsExpectStatus(fn() => $accounts->create($trustedActor, [
        'userName' => $targetName,
        'displayName' => '重复账号',
        'email' => '',
        'password' => $password,
        'roleIds' => [$roleId],
    ]), 409, 'Duplicate username');
    adminAccountsExpectStatus(fn() => $accounts->update($trustedActor, $actorId, ['active' => 0]), 403, 'Self-disable protection');
    $updated = $accounts->update($trustedActor, $targetId, [
        'roleIds' => [$managerRoleId],
        'email' => 'ops@example.invalid',
    ]);
    adminAccountsCheck($updated['roles'][0]['code'] === $managerRoleCode, 'Role assignment updates must persist the selected active role.');
    $effective = $accounts->effectivePermissions($trustedActor, $targetId);
    adminAccountsCheck(
        $effective['permissions'] === ['accounts.manage', 'accounts.read', 'books.read'],
        'Effective permissions must refresh after role assignment changes.'
    );
    $auditRow = $db->prepare(
        "SELECT before_json, after_json, detail_json FROM ay_v2_audit_events
         WHERE object_type = 'admin_account' AND object_id = :id AND action = 'admin_account.updated'
         ORDER BY id DESC LIMIT 1"
    );
    $auditRow->execute(['id' => (string) $targetId]);
    $auditSnapshot = $auditRow->fetch();
    adminAccountsCheck(
        $auditSnapshot && !array_key_exists('email', json_decode((string) $auditSnapshot['before_json'], true))
        && !array_key_exists('email', json_decode((string) $auditSnapshot['after_json'], true))
        && (json_decode((string) $auditSnapshot['detail_json'], true)['emailChanged'] ?? false) === true,
        'Account audit must not retain an email address and must record that it changed.'
    );

    $auth = new Auth($db, $audit, $rbac);
    $token = bin2hex(random_bytes(32));
    $insertToken = $db->prepare(
        'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
         VALUES (:user_id, :hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR))'
    );
    $insertToken->execute(['user_id' => $targetId, 'hash' => hash('sha256', $token)]);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    adminAccountsCheck((int) $auth->authenticate()['id'] === $targetId, 'A new active token should authenticate before revocation.');
    $revoked = $accounts->revokeTokens($trustedActor, $targetId);
    adminAccountsCheck($revoked['revokedCount'] === 1, 'Administrative token revocation must report the affected session count.');
    adminAccountsExpectStatus(fn() => $auth->authenticate(), 401, 'Revoked token');

    $disableToken = bin2hex(random_bytes(32));
    $insertToken->execute(['user_id' => $targetId, 'hash' => hash('sha256', $disableToken)]);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $disableToken;
    $accounts->update($trustedActor, $targetId, ['active' => 0]);
    adminAccountsExpectStatus(fn() => $auth->authenticate(), 401, 'Disabled account token');
    $staleToken = bin2hex(random_bytes(32));
    $insertToken->execute(['user_id' => $targetId, 'hash' => hash('sha256', $staleToken)]);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $staleToken;
    $accounts->update($trustedActor, $targetId, ['active' => 1]);
    adminAccountsExpectStatus(fn() => $auth->authenticate(), 401, 'Re-enable must revoke stale tokens left by an older status change');

    if (function_exists('pcntl_fork') && function_exists('stream_socket_pair')) {
        $locker = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $locker->beginTransaction();
        $lockAccount = $locker->prepare('SELECT id FROM ay_v2_users WHERE id = :id FOR UPDATE');
        $lockAccount->execute(['id' => $targetId]);
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Could not create a local IPC pair for the login race test.');
        }
        $pid = pcntl_fork();
        if ($pid < 0) {
            fclose($pair[0]);
            fclose($pair[1]);
            $locker->rollBack();
            throw new RuntimeException('Could not fork the local login race test.');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            try {
                $childDb = new AdminAccountsBarrierPdo($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ], $pair[1]);
                $childAuth = new Auth($childDb, new Audit($childDb), new Rbac($childDb, new Audit($childDb)));
                $childAuth->login($targetName, $password);
                fwrite($pair[1], "unexpected-token\n");
                fflush($pair[1]);
                fclose($pair[1]);
                exit(2);
            } catch (HttpException $error) {
                fwrite($pair[1], $error->status === 401 ? "denied\n" : "unexpected-http-" . $error->status . "\n");
                fflush($pair[1]);
                fclose($pair[1]);
                exit($error->status === 401 ? 0 : 3);
            } catch (Throwable $error) {
                fwrite($pair[1], "child-error\n");
                fflush($pair[1]);
                fclose($pair[1]);
                exit(4);
            }
        }
        fclose($pair[1]);
        $ready = trim((string) fgets($pair[0]));
        if ($ready !== 'prelock') {
            $locker->rollBack();
            pcntl_waitpid($pid, $childStatus);
            throw new RuntimeException('The login race child failed before attempting authentication.');
        }
        $touchAccount = $locker->prepare(
            'UPDATE ay_v2_users SET updated_at = GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id = :id'
        );
        $touchAccount->execute(['id' => $targetId]);
        $revoke = $locker->prepare('UPDATE ay_v2_tokens SET revoked_at = UTC_TIMESTAMP(6) WHERE user_id = :id AND revoked_at IS NULL');
        $revoke->execute(['id' => $targetId]);
        $locker->commit();
        $raceResult = trim((string) fgets($pair[0]));
        fclose($pair[0]);
        pcntl_waitpid($pid, $childStatus);
        adminAccountsCheck($raceResult === 'denied' && pcntl_wifexited($childStatus) && pcntl_wexitstatus($childStatus) === 0,
            'A login racing token revocation must reject the changed account lifecycle marker.');
        // The forked child inherited descriptors for PDO objects created before
        // the fork; reconnect before reusing the parent's DB-backed services.
        $db = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $audit = new Audit($db);
        $rbac = new Rbac($db, $audit);
        $accounts = new AdminAccounts($db, $rbac, $audit);
        $activeTokens = $db->prepare(
            'SELECT COUNT(*) FROM ay_v2_tokens WHERE user_id = :id AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)'
        );
        $activeTokens->execute(['id' => $targetId]);
        adminAccountsCheck((int) $activeTokens->fetchColumn() === 0, 'A racing login must not leave an unrevoked token after explicit revocation.');
    } else {
        echo "SKIP concurrent login/revoke race test: pcntl_fork or stream_socket_pair is unavailable\n";
    }

    echo "PASS Admin V2 accounts, HTTP authorization, lifecycle, privacy, and concurrency checks\n";
} finally {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $cleanupDb = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $cleanupDb->beginTransaction();
    try {
        if ($actorId > 0 || $managerId > 0 || $targetId > 0) {
            $ids = array_values(array_filter([$actorId, $managerId, $targetId]));
            $holders = implode(',', array_fill(0, count($ids), '?'));
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_tokens WHERE user_id IN (' . $holders . ')');
            $delete->execute($ids);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_user_roles WHERE user_id IN (' . $holders . ')');
            $delete->execute($ids);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_users WHERE id IN (' . $holders . ')');
            $delete->execute($ids);
        }
        if ($roleId > 0) {
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_role_permissions WHERE role_id = :role_id');
            $delete->execute(['role_id' => $roleId]);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_role_scopes WHERE role_id = :role_id');
            $delete->execute(['role_id' => $roleId]);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_roles WHERE id = :role_id');
            $delete->execute(['role_id' => $roleId]);
        }
        if ($managerRoleId > 0) {
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_role_permissions WHERE role_id = :role_id');
            $delete->execute(['role_id' => $managerRoleId]);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_role_scopes WHERE role_id = :role_id');
            $delete->execute(['role_id' => $managerRoleId]);
            $delete = $cleanupDb->prepare('DELETE FROM ay_v2_roles WHERE id = :role_id');
            $delete->execute(['role_id' => $managerRoleId]);
        }
        $cleanupDb->commit();
    } catch (Throwable $error) {
        if ($cleanupDb->inTransaction()) {
            $cleanupDb->rollBack();
        }
        throw $error;
    }
}
