<?php
declare(strict_types=1);

use Shan\AdminV2\Audit;
use Shan\AdminV2\LegacyReadModel;
use Shan\AdminV2\Rbac;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/BookAccess.php';
require dirname(__DIR__) . '/src/LegacyReadModel.php';

function sameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }
}

$dsn = getenv('ADMIN_V2_DSN');
$dbUser = getenv('ADMIN_V2_DB_USER');
$dbPassword = getenv('ADMIN_V2_DB_PASSWORD') ?: '';
$legacyDsn = getenv('ADMIN_V2_LEGACY_DSN');
$legacyUser = getenv('ADMIN_V2_LEGACY_DB_USER') ?: $dbUser;
$legacyPassword = getenv('ADMIN_V2_LEGACY_DB_PASSWORD') ?: $dbPassword;
if (PHP_SAPI !== 'cli' || getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || $dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4'
    || $legacyDsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_v2_legacy_fixture;charset=utf8mb4'
    || !$dbUser) {
    throw new RuntimeException('Refusing RBAC writes outside the isolated localhost:13306 fixture databases.');
}

$db = new PDO($dsn, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$legacy = new PDO($legacyDsn, $legacyUser, $legacyPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$suffix = bin2hex(random_bytes(5));
$username = 'scope_test_' . $suffix;
$roleAssigned = 'scope_assigned_' . $suffix;
$roleSelf = 'scope_self_' . $suffix;
$roleIrrelevant = 'scope_unrelated_' . $suffix;

$db->beginTransaction();
try {
    $insertUser = $db->prepare('INSERT INTO ay_v2_users (username, display_name, email, password_hash, legacy_member_ucode, active, created_at, updated_at) VALUES (:username, :name, "", :hash, :ucode, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
    $insertUser->execute(['username' => $username, 'name' => 'scope regression test', 'hash' => password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT), 'ucode' => '101001']);
    $userId = (int) $db->lastInsertId();
    $insertRole = $db->prepare('INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at) VALUES (:code, :name, "", :scope, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
    foreach ([[$roleAssigned, 'assigned'], [$roleSelf, 'self'], [$roleIrrelevant, 'all']] as [$code, $scope]) {
        $insertRole->execute(['code' => $code, 'name' => $code, 'scope' => $scope]);
    }
    $roleIds = $db->prepare('SELECT id, code FROM ay_v2_roles WHERE code IN (:assigned, :self, :unrelated)');
    $roleIds->execute(['assigned' => $roleAssigned, 'self' => $roleSelf, 'unrelated' => $roleIrrelevant]);
    $roles = [];
    foreach ($roleIds->fetchAll() as $row) {
        $roles[$row['code']] = (int) $row['id'];
    }
    $insertUserRole = $db->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user, :role, UTC_TIMESTAMP(6))');
    foreach ($roles as $roleId) {
        $insertUserRole->execute(['user' => $userId, 'role' => $roleId]);
    }

    $insertPermission = $db->prepare('INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at) VALUES (:role, :permission, UTC_TIMESTAMP(6))');
    foreach ([$roleAssigned => ['authors.read', 'books.read'], $roleSelf => ['authors.read', 'books.read'], $roleIrrelevant => ['dashboard.read']] as $code => $permissions) {
        foreach ($permissions as $permission) {
            $insertPermission->execute(['role' => $roles[$code], 'permission' => $permission]);
        }
    }
    $insertScope = $db->prepare('INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at) VALUES (:role, :resource, :value, UTC_TIMESTAMP(6))');
    $insertScope->execute(['role' => $roles[$roleAssigned], 'resource' => 'authors', 'value' => '101002']);
    $insertScope->execute(['role' => $roles[$roleAssigned], 'resource' => 'books', 'value' => '11002']);

    $user = ['id' => $userId, 'legacy_member_ucode' => '101001'];
    $rbac = new Rbac($db, new Audit($db));
    $authorsScope = $rbac->resourceScope($user, 'authors');
    $bookScope = $rbac->resourceScope($user, 'books');
    sort($authorsScope['ids']);
    sameValue(['101001', '101002'], $authorsScope['ids'], 'permission-filtered union of self and assigned author scopes');
    sameValue(['11002'], $bookScope['ids'], 'unrelated all-scope role must not broaden book IDs');
    sameValue(['101001'], $bookScope['bookOwners'], 'self book scope must resolve to legacy author owner');

    $readModel = new LegacyReadModel($legacy, $rbac);
    $authorPage = $readModel->authors($user, 1, 20, '');
    $bookPage = $readModel->books($user, 1, 20, '');
    sameValue(2, (int) $authorPage['total'], 'author read model must enforce the union scope');
    sameValue(2, (int) $bookPage['total'], 'book read model may return assigned book plus own-author books');
    echo "RBAC scope integration passed: independent roles were unioned only for granted read permissions; synthetic author/book rows remained in scope.\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
