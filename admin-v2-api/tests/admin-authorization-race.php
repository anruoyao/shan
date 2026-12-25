<?php
declare(strict_types=1);

use Shan\AdminV2\AdminAccounts;
use Shan\AdminV2\Audit;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Rbac;

final class AdminAuthorizationRaceBarrierPdo extends PDO
{
    private bool $signaled = false;

    public function __construct(
        string $dsn,
        ?string $username,
        ?string $password,
        array $options,
        private $barrierInput,
        private $barrierOutput
    ) {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function beginTransaction(): bool
    {
        if (!$this->signaled) {
            $this->signaled = true;
            if (fwrite($this->barrierOutput, "READY\n") === false || !fflush($this->barrierOutput)) {
                throw new RuntimeException('Could not signal the authorization race barrier.');
            }
            $signal = fgets($this->barrierInput);
            if ($signal !== "GO\n") {
                throw new RuntimeException('Authorization race barrier was not released.');
            }
        }
        return parent::beginTransaction();
    }
}

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Auth.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/AdminAccounts.php';

function adminAuthorizationRaceInvoke(PDO $db, string $operation, array $actor, array $arguments): mixed
{
    $audit = new Audit($db);
    $rbac = new Rbac($db, $audit);
    $accounts = new AdminAccounts($db, $rbac, $audit);

    return match ($operation) {
        'accounts.create' => $accounts->create($actor, $arguments['input']),
        'accounts.update' => $accounts->update($actor, (int) $arguments['user_id'], $arguments['input']),
        'accounts.revoke_tokens' => $accounts->revokeTokens($actor, (int) $arguments['user_id']),
        'rbac.create_role' => $rbac->createRole($actor, $arguments['input']),
        'rbac.update_role' => $rbac->updateRole($actor, (int) $arguments['role_id'], $arguments['input']),
        default => throw new InvalidArgumentException('Unsupported synthetic authorization operation.'),
    };
}

function adminAuthorizationRaceChild(array $payload): never
{
    try {
        if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
            || getenv('ADMIN_V2_DSN') !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4') {
            fwrite(STDOUT, "RESULT=GUARD_REJECTED\n");
            exit(2);
        }
        $db = new AdminAuthorizationRaceBarrierPdo(
            (string) getenv('ADMIN_V2_DSN'),
            (string) getenv('ADMIN_V2_DB_USER'),
            (string) getenv('ADMIN_V2_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ],
            STDIN,
            STDOUT
        );
        try {
            adminAuthorizationRaceInvoke($db, (string) $payload['operation'], $payload['actor'], $payload['arguments']);
            fwrite(STDOUT, "RESULT=RETURNED\n");
            fflush(STDOUT);
            exit(0);
        } catch (HttpException $error) {
            fwrite(STDOUT, 'RESULT=HTTP_' . $error->status . "\n");
            fflush(STDOUT);
            exit(0);
        } catch (Throwable) {
            fwrite(STDOUT, "RESULT=ERROR\n");
            fflush(STDOUT);
            exit(2);
        }
    } catch (Throwable) {
        fwrite(STDOUT, "RESULT=ERROR\n");
        fflush(STDOUT);
        exit(2);
    }
}

function adminAuthorizationRaceCheck(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
    }
}

function adminAuthorizationRaceInsertUser(PDO $db, string $username, string $displayName, string $passwordHash, int $active): int
{
    $statement = $db->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
         VALUES (:username, :display_name, \'\', :password_hash, :active, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $statement->execute([
        'username' => $username,
        'display_name' => $displayName,
        'password_hash' => $passwordHash,
        'active' => $active,
    ]);
    return (int) $db->lastInsertId();
}

function adminAuthorizationRaceInsertRole(PDO $db, string $code, string $name): int
{
    $statement = $db->prepare(
        'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
         VALUES (:code, :name, \'\', \'self\', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $statement->execute(['code' => $code, 'name' => $name]);
    return (int) $db->lastInsertId();
}

function adminAuthorizationRaceAssignRole(PDO $db, int $userId, int $roleId): void
{
    $statement = $db->prepare(
        'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
    );
    $statement->execute(['user_id' => $userId, 'role_id' => $roleId]);
}

function adminAuthorizationRaceUserSnapshot(PDO $db, string $username, bool $includeTokens = false): ?array
{
    $query = $db->prepare(
        'SELECT id, username, display_name, email, legacy_member_ucode, active, updated_at
         FROM ay_v2_users WHERE username = :username'
    );
    $query->execute(['username' => $username]);
    $user = $query->fetch();
    if (!$user) {
        return null;
    }
    $roles = $db->prepare('SELECT role_id FROM ay_v2_user_roles WHERE user_id = :user_id ORDER BY role_id');
    $roles->execute(['user_id' => (int) $user['id']]);
    $snapshot = ['user' => $user, 'role_ids' => array_map('intval', array_column($roles->fetchAll(), 'role_id'))];
    if ($includeTokens) {
        $tokens = $db->prepare(
            'SELECT id, token_hash, expires_at, last_used_at, revoked_at FROM ay_v2_tokens WHERE user_id = :user_id ORDER BY id'
        );
        $tokens->execute(['user_id' => (int) $user['id']]);
        $snapshot['tokens'] = $tokens->fetchAll();
    }
    return $snapshot;
}

function adminAuthorizationRaceRoleSnapshot(PDO $db, string $code): ?array
{
    $query = $db->prepare(
        'SELECT id, code, name, description, data_scope, active, updated_at FROM ay_v2_roles WHERE code = :code'
    );
    $query->execute(['code' => $code]);
    $role = $query->fetch();
    if (!$role) {
        return null;
    }
    $permissions = $db->prepare(
        'SELECT permission_code FROM ay_v2_role_permissions WHERE role_id = :role_id ORDER BY permission_code'
    );
    $permissions->execute(['role_id' => (int) $role['id']]);
    $scopes = $db->prepare(
        'SELECT resource_type, resource_value FROM ay_v2_role_scopes WHERE role_id = :role_id ORDER BY resource_type, resource_value'
    );
    $scopes->execute(['role_id' => (int) $role['id']]);
    return [
        'role' => $role,
        'permissions' => array_column($permissions->fetchAll(), 'permission_code'),
        'scopes' => $scopes->fetchAll(),
    ];
}

function adminAuthorizationRaceTargetSnapshot(PDO $db, array $target): ?array
{
    return match ($target['kind']) {
        'user' => adminAuthorizationRaceUserSnapshot($db, $target['username']),
        'user_tokens' => adminAuthorizationRaceUserSnapshot($db, $target['username'], true),
        'role' => adminAuthorizationRaceRoleSnapshot($db, $target['code']),
        default => throw new InvalidArgumentException('Unsupported synthetic target snapshot.'),
    };
}

function adminAuthorizationRaceUserId(PDO $db, string $username): int
{
    $statement = $db->prepare('SELECT id FROM ay_v2_users WHERE username = :username');
    $statement->execute(['username' => $username]);
    return (int) $statement->fetchColumn();
}

function adminAuthorizationRaceAuditSnapshot(PDO $db): array
{
    $head = $db->query('SELECT last_event_id, last_hash FROM ay_v2_audit_chain WHERE id = 1')->fetch();
    if (!is_array($head)) {
        throw new RuntimeException('The isolated audit chain row is missing.');
    }
    return [
        'last_event_id' => $head['last_event_id'] === null ? null : (int) $head['last_event_id'],
        'last_hash' => (string) $head['last_hash'],
        'event_count' => (int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn(),
    ];
}

function adminAuthorizationRaceLaunchChild(array $payload, callable $invalidateActor, array $environment): string
{
    $encoded = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, realpath(__FILE__) ?: __FILE__, '--authorization-race-child', $encoded],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    if (!is_resource($process)) {
        return 'CHILD_START_FAILED';
    }

    stream_set_timeout($pipes[1], 20);
    $ready = fgets($pipes[1]);
    if ($ready !== "READY\n") {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
        return 'CHILD_START_FAILED';
    }

    $released = false;
    $result = 'CHILD_FAILED';
    try {
        $invalidateActor();
        if (fwrite($pipes[0], "GO\n") === false || !fflush($pipes[0])) {
            return 'CHILD_RELEASE_FAILED';
        }
        $released = true;
        $line = fgets($pipes[1]);
        if (is_string($line) && preg_match('/\ARESULT=([A-Z_0-9]+)\z/', trim($line), $match)) {
            $result = $match[1];
        }
    } finally {
        if (!$released && is_resource($pipes[0])) {
            fwrite($pipes[0], "ABORT\n");
            fflush($pipes[0]);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
    }
    return $result;
}

function adminAuthorizationRaceStatus(PDO $db, string $operation, array $actor, array $arguments): string
{
    try {
        adminAuthorizationRaceInvoke($db, $operation, $actor, $arguments);
        return 'RETURNED';
    } catch (HttpException $error) {
        return 'HTTP_' . $error->status;
    } catch (Throwable) {
        return 'ERROR';
    }
}

if (($argv[1] ?? '') === '--authorization-race-child') {
    $decoded = base64_decode((string) ($argv[2] ?? ''), true);
    $payload = is_string($decoded) ? json_decode($decoded, true) : null;
    if (!is_array($payload)) {
        fwrite(STDOUT, "RESULT=ERROR\n");
        exit(2);
    }
    adminAuthorizationRaceChild($payload);
}

if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    fwrite(STDERR, "Refusing authorization-race writes without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.\n");
    exit(2);
}
$dsn = getenv('ADMIN_V2_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4') {
    fwrite(STDERR, "Refusing authorization-race writes outside the isolated localhost:13306 test schema.\n");
    exit(2);
}

$db = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 5,
]);

$suffix = bin2hex(random_bytes(6));
$superRoleId = 0;
$fixturePasswordHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
$userNames = [];
$roleCodes = [];
$targetRoleId = 0;
$raceUpdateRoleId = 0;
$inactiveUpdateRoleId = 0;
$raceTargetNames = [
    'accounts.update' => 'auth_race_update_target_' . $suffix,
    'accounts.revoke_tokens' => 'auth_race_revoke_target_' . $suffix,
    'inactive.accounts.update' => 'auth_race_inactive_update_target_' . $suffix,
    'inactive.accounts.revoke_tokens' => 'auth_race_inactive_revoke_target_' . $suffix,
];
$raceCreatedUsername = 'auth_race_created_target_' . $suffix;
$inactiveCreatedUsername = 'auth_race_inactive_created_target_' . $suffix;
$raceCreatedRoleCode = 'auth_race_created_role_' . $suffix;
$inactiveCreatedRoleCode = 'auth_race_inactive_created_role_' . $suffix;
$baseRoleCode = 'auth_race_account_role_' . $suffix;
$raceUpdateRoleCode = 'auth_race_update_role_' . $suffix;
$inactiveUpdateRoleCode = 'auth_race_inactive_update_role_' . $suffix;
$roleCodes = [$raceCreatedRoleCode, $inactiveCreatedRoleCode, $baseRoleCode, $raceUpdateRoleCode, $inactiveUpdateRoleCode];
$userNames = [
    $raceCreatedUsername,
    $inactiveCreatedUsername,
    ...array_values($raceTargetNames),
];
$raceActorKeys = [
    'race_accounts_create',
    'race_accounts_update',
    'race_accounts_revoke_tokens',
    'race_rbac_create_role',
    'race_rbac_update_role',
];
$inactiveActorKeys = [
    'inactive_accounts_create',
    'inactive_accounts_update',
    'inactive_accounts_revoke_tokens',
    'inactive_rbac_create_role',
    'inactive_rbac_update_role',
];
foreach (array_merge($raceActorKeys, $inactiveActorKeys) as $actorKey) {
    $userNames[] = 'auth_race_' . $actorKey . '_' . $suffix;
}
$userNames = array_values(array_unique($userNames));
$failures = [];

try {
    $superRoleId = (int) $db->query("SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1")->fetchColumn();
    if ($superRoleId < 1) {
        throw new RuntimeException('The isolated schema has no active super_admin role.');
    }

    $targetRoleId = adminAuthorizationRaceInsertRole($db, $baseRoleCode, 'Authorization race target role');
    $raceUpdateRoleId = adminAuthorizationRaceInsertRole($db, $raceUpdateRoleCode, 'Authorization race update role');
    $inactiveUpdateRoleId = adminAuthorizationRaceInsertRole($db, $inactiveUpdateRoleCode, 'Inactive authorization update role');

    $createActor = function (string $actorKey, int $active) use ($db, $suffix, $fixturePasswordHash, $superRoleId): array {
        $username = 'auth_race_' . $actorKey . '_' . $suffix;
        $displayName = 'Authorization race ' . $actorKey;
        $id = adminAuthorizationRaceInsertUser($db, $username, $displayName, $fixturePasswordHash, $active);
        adminAuthorizationRaceAssignRole($db, $id, $superRoleId);
        return ['id' => $id, 'display_name' => $displayName, 'roles' => ['super_admin']];
    };

    $raceActors = [];
    foreach ($raceActorKeys as $actorKey) {
        $raceActors[$actorKey] = $createActor($actorKey, 1);
    }
    $inactiveActors = [];
    foreach ($inactiveActorKeys as $actorKey) {
        $inactiveActors[$actorKey] = $createActor($actorKey, 0);
    }

    foreach ([$raceTargetNames['accounts.update'], $raceTargetNames['accounts.revoke_tokens'],
        $raceTargetNames['inactive.accounts.update'], $raceTargetNames['inactive.accounts.revoke_tokens']] as $index => $username) {
        adminAuthorizationRaceInsertUser($db, $username, 'Authorization race target ' . $index, $fixturePasswordHash, 1);
    }
    $seedToken = $db->prepare(
        'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
         SELECT id, :token_hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR)
         FROM ay_v2_users WHERE username = :username'
    );
    foreach ([$raceTargetNames['accounts.revoke_tokens'], $raceTargetNames['inactive.accounts.revoke_tokens']] as $username) {
        $seedToken->execute(['username' => $username, 'token_hash' => hash('sha256', random_bytes(32))]);
    }

    $raceSpecs = [
        [
            'label' => 'AdminAccounts::create after actor role removal',
            'operation' => 'accounts.create',
            'actor_key' => 'race_accounts_create',
            'invalidation' => 'role',
            'target' => ['kind' => 'user', 'username' => $raceCreatedUsername],
            'arguments' => ['input' => [
                'userName' => $raceCreatedUsername,
                'displayName' => 'Racing account create target',
                'email' => '',
                'password' => 'Race-test-password-' . $suffix,
                'roleIds' => [$targetRoleId],
            ]],
        ],
        [
            'label' => 'AdminAccounts::update after actor deactivation',
            'operation' => 'accounts.update',
            'actor_key' => 'race_accounts_update',
            'invalidation' => 'inactive',
            'target' => ['kind' => 'user', 'username' => $raceTargetNames['accounts.update']],
            'arguments' => ['user_id' => 0, 'input' => ['displayName' => 'Must not be updated after actor deactivation']],
        ],
        [
            'label' => 'AdminAccounts::revokeTokens after actor role removal',
            'operation' => 'accounts.revoke_tokens',
            'actor_key' => 'race_accounts_revoke_tokens',
            'invalidation' => 'role',
            'target' => ['kind' => 'user_tokens', 'username' => $raceTargetNames['accounts.revoke_tokens']],
            'arguments' => ['user_id' => 0],
        ],
        [
            'label' => 'Rbac::createRole after actor deactivation',
            'operation' => 'rbac.create_role',
            'actor_key' => 'race_rbac_create_role',
            'invalidation' => 'inactive',
            'target' => ['kind' => 'role', 'code' => $raceCreatedRoleCode],
            'arguments' => ['input' => [
                'code' => $raceCreatedRoleCode,
                'name' => 'Must not be created after actor deactivation',
                'description' => '',
                'dataScope' => 'self',
                'permissions' => [],
            ]],
        ],
        [
            'label' => 'Rbac::updateRole after actor role removal',
            'operation' => 'rbac.update_role',
            'actor_key' => 'race_rbac_update_role',
            'invalidation' => 'role',
            'target' => ['kind' => 'role', 'code' => $raceUpdateRoleCode],
            'arguments' => ['role_id' => $raceUpdateRoleId, 'input' => ['name' => 'Must not be updated after actor role removal']],
        ],
    ];

    $childEnvironment = [
        'ADMIN_V2_ALLOW_ISOLATED_TEST' => 'shan_admin_v2_test',
        'ADMIN_V2_DSN' => $dsn,
        'ADMIN_V2_DB_USER' => getenv('ADMIN_V2_DB_USER') ?: '',
        'ADMIN_V2_DB_PASSWORD' => getenv('ADMIN_V2_DB_PASSWORD') ?: '',
    ];
    foreach ($raceSpecs as $spec) {
        $actor = $raceActors[$spec['actor_key']];
        $arguments = $spec['arguments'];
        if ($spec['operation'] === 'accounts.update' || $spec['operation'] === 'accounts.revoke_tokens') {
            $arguments['user_id'] = adminAuthorizationRaceUserId($db, $spec['target']['username']);
        }
        $beforeTarget = adminAuthorizationRaceTargetSnapshot($db, $spec['target']);
        $beforeAudit = adminAuthorizationRaceAuditSnapshot($db);
        $payload = ['operation' => $spec['operation'], 'actor' => $actor, 'arguments' => $arguments];
        $result = adminAuthorizationRaceLaunchChild(
            $payload,
            function () use ($db, $spec, $actor, $superRoleId): void {
                $db->beginTransaction();
                try {
                    if ($spec['invalidation'] === 'role') {
                        $remove = $db->prepare('DELETE FROM ay_v2_user_roles WHERE user_id = :user_id AND role_id = :role_id');
                        $remove->execute(['user_id' => (int) $actor['id'], 'role_id' => $superRoleId]);
                        if ($remove->rowCount() !== 1) {
                            throw new RuntimeException('Could not invalidate the synthetic super_admin membership.');
                        }
                    } else {
                        $deactivate = $db->prepare(
                            'UPDATE ay_v2_users SET active = 0, updated_at = GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND)
                             WHERE id = :user_id AND active = 1'
                        );
                        $deactivate->execute(['user_id' => (int) $actor['id']]);
                        if ($deactivate->rowCount() !== 1) {
                            throw new RuntimeException('Could not deactivate the synthetic super_admin actor.');
                        }
                    }
                    $db->commit();
                } catch (Throwable $error) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $error;
                }
            },
            $childEnvironment
        );
        $afterTarget = adminAuthorizationRaceTargetSnapshot($db, $spec['target']);
        $afterAudit = adminAuthorizationRaceAuditSnapshot($db);
        adminAuthorizationRaceCheck($result === 'HTTP_403', $spec['label'] . ': expected HTTP 403, observed ' . $result . '.', $failures);
        adminAuthorizationRaceCheck($beforeTarget === $afterTarget, $spec['label'] . ': target state changed after authorization was revoked.', $failures);
        adminAuthorizationRaceCheck($beforeAudit === $afterAudit, $spec['label'] . ': audit chain changed after authorization was revoked.', $failures);
    }

    $inactiveSpecs = [
        [
            'label' => 'AdminAccounts::create for permanently inactive actor',
            'operation' => 'accounts.create',
            'actor_key' => 'inactive_accounts_create',
            'target' => ['kind' => 'user', 'username' => $inactiveCreatedUsername],
            'arguments' => ['input' => [
                'userName' => $inactiveCreatedUsername,
                'displayName' => 'Inactive actor create target',
                'email' => '',
                'password' => 'Inactive-test-password-' . $suffix,
                'roleIds' => [$targetRoleId],
            ]],
        ],
        [
            'label' => 'AdminAccounts::update for permanently inactive actor',
            'operation' => 'accounts.update',
            'actor_key' => 'inactive_accounts_update',
            'target' => ['kind' => 'user', 'username' => $raceTargetNames['inactive.accounts.update']],
            'arguments' => ['user_id' => 0, 'input' => ['displayName' => 'Must not change for inactive actor']],
        ],
        [
            'label' => 'AdminAccounts::revokeTokens for permanently inactive actor',
            'operation' => 'accounts.revoke_tokens',
            'actor_key' => 'inactive_accounts_revoke_tokens',
            'target' => ['kind' => 'user_tokens', 'username' => $raceTargetNames['inactive.accounts.revoke_tokens']],
            'arguments' => ['user_id' => 0],
        ],
        [
            'label' => 'Rbac::createRole for permanently inactive actor',
            'operation' => 'rbac.create_role',
            'actor_key' => 'inactive_rbac_create_role',
            'target' => ['kind' => 'role', 'code' => $inactiveCreatedRoleCode],
            'arguments' => ['input' => [
                'code' => $inactiveCreatedRoleCode,
                'name' => 'Must not be created by inactive actor',
                'description' => '',
                'dataScope' => 'self',
                'permissions' => [],
            ]],
        ],
        [
            'label' => 'Rbac::updateRole for permanently inactive actor',
            'operation' => 'rbac.update_role',
            'actor_key' => 'inactive_rbac_update_role',
            'target' => ['kind' => 'role', 'code' => $inactiveUpdateRoleCode],
            'arguments' => ['role_id' => $inactiveUpdateRoleId, 'input' => ['name' => 'Must not change for inactive actor']],
        ],
    ];
    foreach ($inactiveSpecs as $spec) {
        $actor = $inactiveActors[$spec['actor_key']];
        $arguments = $spec['arguments'];
        if ($spec['operation'] === 'accounts.update' || $spec['operation'] === 'accounts.revoke_tokens') {
            $arguments['user_id'] = adminAuthorizationRaceUserId($db, $spec['target']['username']);
        }
        $beforeTarget = adminAuthorizationRaceTargetSnapshot($db, $spec['target']);
        $beforeAudit = adminAuthorizationRaceAuditSnapshot($db);
        $result = adminAuthorizationRaceStatus($db, $spec['operation'], $actor, $arguments);
        $afterTarget = adminAuthorizationRaceTargetSnapshot($db, $spec['target']);
        $afterAudit = adminAuthorizationRaceAuditSnapshot($db);
        adminAuthorizationRaceCheck($result === 'HTTP_403', $spec['label'] . ': expected HTTP 403, observed ' . $result . '.', $failures);
        adminAuthorizationRaceCheck($beforeTarget === $afterTarget, $spec['label'] . ': target state changed despite inactive actor.', $failures);
        adminAuthorizationRaceCheck($beforeAudit === $afterAudit, $spec['label'] . ': audit chain changed despite inactive actor.', $failures);
    }
} catch (Throwable $error) {
    $failures[] = 'Fixture execution failed (' . get_class($error) . ').';
} finally {
    try {
        $cleanup = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $cleanup->beginTransaction();
        try {
            if ($userNames) {
                $userPlaceholders = implode(',', array_fill(0, count($userNames), '?'));
                $selectUsers = $cleanup->prepare('SELECT id FROM ay_v2_users WHERE username IN (' . $userPlaceholders . ')');
                $selectUsers->execute($userNames);
                $fixtureUserIds = array_map('intval', array_column($selectUsers->fetchAll(), 'id'));
                if ($fixtureUserIds) {
                    $holders = implode(',', array_fill(0, count($fixtureUserIds), '?'));
                    $delete = $cleanup->prepare('DELETE FROM ay_v2_tokens WHERE user_id IN (' . $holders . ')');
                    $delete->execute($fixtureUserIds);
                    $delete = $cleanup->prepare('DELETE FROM ay_v2_user_roles WHERE user_id IN (' . $holders . ')');
                    $delete->execute($fixtureUserIds);
                    $delete = $cleanup->prepare('DELETE FROM ay_v2_users WHERE id IN (' . $holders . ')');
                    $delete->execute($fixtureUserIds);
                }
            }
            if ($roleCodes) {
                $rolePlaceholders = implode(',', array_fill(0, count($roleCodes), '?'));
                $selectRoles = $cleanup->prepare('SELECT id FROM ay_v2_roles WHERE code IN (' . $rolePlaceholders . ')');
                $selectRoles->execute($roleCodes);
                $fixtureRoleIds = array_map('intval', array_column($selectRoles->fetchAll(), 'id'));
                if ($fixtureRoleIds) {
                    $holders = implode(',', array_fill(0, count($fixtureRoleIds), '?'));
                    foreach (['ay_v2_user_roles', 'ay_v2_role_permissions', 'ay_v2_role_scopes'] as $table) {
                        $delete = $cleanup->prepare('DELETE FROM ' . $table . ' WHERE role_id IN (' . $holders . ')');
                        $delete->execute($fixtureRoleIds);
                    }
                    $delete = $cleanup->prepare('DELETE FROM ay_v2_roles WHERE id IN (' . $holders . ')');
                    $delete->execute($fixtureRoleIds);
                }
            }
            $cleanup->commit();
        } catch (Throwable $error) {
            if ($cleanup->inTransaction()) {
                $cleanup->rollBack();
            }
            $failures[] = 'Exact synthetic fixture cleanup failed (' . get_class($error) . ').';
        }
    } catch (Throwable $error) {
        $failures[] = 'Could not open the isolated cleanup connection (' . get_class($error) . ').';
    }
}

if ($failures) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . "\n");
    }
    exit(1);
}

echo "PASS Admin V2 authorization race and inactive actor guards\n";
