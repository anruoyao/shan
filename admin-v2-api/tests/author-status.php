<?php
declare(strict_types=1);

// Run only against the explicitly opted-in local fixture instance.
// No .env file is loaded and all audit events remain in newly created schemas.
const AUTHOR_STATUS_TEST_DSN = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
const AUTHOR_STATUS_ROOT_DSN = 'mysql:host=127.0.0.1;port=13306;charset=utf8mb4';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL CLI-only fixture.\n");
    exit(2);
}
if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || getenv('ADMIN_V2_DSN') !== AUTHOR_STATUS_TEST_DSN) {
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
use Shan\AdminV2\AuthorStatus;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Rbac;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/Archive.php';
require dirname(__DIR__) . '/src/BookAccess.php';
require dirname(__DIR__) . '/src/AuthorStatus.php';
require __DIR__ . '/fixtures/author-status-http.php';

final class AuthorStatusFixtureFailure extends RuntimeException
{
}

final class AuthorStatusCountingPdo extends PDO
{
    public int $statusUpdateAttempts = 0;

    public function __construct(string $dsn, string $username, string $password, array $options)
    {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (preg_match('/\A\s*UPDATE\s+ay_member\s+SET\s+status\s*=/i', $query) === 1) {
            $this->statusUpdateAttempts++;
        }
        return parent::prepare($query, $options);
    }
}

final class AuthorStatusBeginHookPdo extends PDO
{
    private int $beginCount = 0;

    public function __construct(
        string $dsn,
        string $username,
        string $password,
        array $options,
        private Closure $beforeSecondBegin
    ) {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function beginTransaction(): bool
    {
        $this->beginCount++;
        if ($this->beginCount === 2) {
            ($this->beforeSecondBegin)();
        }
        return parent::beginTransaction();
    }
}

function authorStatusCheck(bool $condition, string $stage): void
{
    if (!$condition) {
        throw new AuthorStatusFixtureFailure($stage);
    }
}

function authorStatusExpectHttp(callable $operation, int $status, string $stage): void
{
    try {
        $operation();
    } catch (HttpException $error) {
        authorStatusCheck($error->status === $status, $stage);
        return;
    }
    throw new AuthorStatusFixtureFailure($stage);
}

function authorStatusConnect(string $dsn, string $username, string $password): PDO
{
    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
    ]);
}

function authorStatusIdentifier(string $identifier): string
{
    authorStatusCheck(preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $identifier) === 1, 'safe generated SQL identifier');
    return '`' . $identifier . '`';
}

function authorStatusAccount(string $name, string $host): string
{
    authorStatusCheck(preg_match('/\A[a-zA-Z0-9_]{1,32}\z/D', $name) === 1, 'safe generated SQL account');
    authorStatusCheck(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'trusted observed IPv4 account host');
    return "'" . $name . "'@'" . $host . "'";
}

function authorStatusPeerHost(PDO $root): string
{
    $host = $root->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    authorStatusCheck(is_string($host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
        'root session peer is a validated IPv4 address');
    return $host;
}

function authorStatusApplyMigration(PDO $db, string $path): void
{
    $sql = file_get_contents($path);
    authorStatusCheck(is_string($sql) && $sql !== '', 'read migration file');
    $statements = preg_split('/;[ \t]*(?:\r?\n|$)/', $sql);
    authorStatusCheck(is_array($statements), 'split migration statements');
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $db->exec($statement);
        }
    }
}

function authorStatusSeedRole(PDO $db, string $code, string $name, string $permission, array $scopeValues): int
{
    $insert = $db->prepare(
        'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
         VALUES (:code, :name, :description, \'assigned\', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $insert->execute(['code' => $code, 'name' => $name, 'description' => 'Synthetic author-status fixture role.']);
    $roleId = (int) $db->lastInsertId();
    $db->prepare(
        'INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at)
         VALUES (:role_id, :permission, UTC_TIMESTAMP(6))'
    )->execute(['role_id' => $roleId, 'permission' => $permission]);
    $scope = $db->prepare(
        "INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at)
         VALUES (:role_id, 'authors', :value, UTC_TIMESTAMP(6))"
    );
    foreach ($scopeValues as $value) {
        $scope->execute(['role_id' => $roleId, 'value' => $value]);
    }
    return $roleId;
}

function authorStatusSeedActor(PDO $db, string $username, string $displayName, array $roleIds): array
{
    $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    $insert = $db->prepare(
        'INSERT INTO ay_v2_users (username, display_name, password_hash, active, created_at, updated_at)
         VALUES (:username, :display_name, :password_hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $insert->execute(['username' => $username, 'display_name' => $displayName, 'password_hash' => $hash]);
    $actorId = (int) $db->lastInsertId();
    $assign = $db->prepare(
        'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
    );
    foreach ($roleIds as $roleId) {
        $assign->execute(['user_id' => $actorId, 'role_id' => $roleId]);
    }
    return ['id' => $actorId];
}

function authorStatusSeedToken(PDO $db, array $actor): string
{
    $token = bin2hex(random_bytes(32));
    $statement = $db->prepare(
        'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
         VALUES (:user, :hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 10 MINUTE))'
    );
    $statement->execute(['user' => $actor['id'], 'hash' => hash('sha256', $token)]);
    return $token;
}

function authorStatusSeedMember(PDO $db, string $ucode, int $status, int $sign, string $privateMarker): int
{
    $insert = $db->prepare(
        'INSERT INTO ay_member (ucode, status, sign, email, private_note, password_hash)
         VALUES (:ucode, :status, :sign, :email, :private_note, :password_hash)'
    );
    $insert->execute([
        'ucode' => $ucode,
        'status' => $status,
        'sign' => $sign,
        'email' => $privateMarker . '@example.invalid',
        'private_note' => $privateMarker,
        'password_hash' => hash('sha256', $privateMarker),
    ]);
    return (int) $db->lastInsertId();
}

function authorStatusMember(PDO $db, string $ucode): ?array
{
    $statement = $db->prepare('SELECT id, ucode, status, sign, private_note, email, password_hash FROM ay_member WHERE ucode = :ucode');
    $statement->execute(['ucode' => $ucode]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function authorStatusChange(
    AuthorStatus $service,
    array $actor,
    string $ucode,
    string $operationId,
    int $expectedStatus,
    int $targetStatus,
    int|string $memberId
): array {
    return $service->change($actor, $ucode, [
        'operationId' => $operationId,
        'memberId' => (string) $memberId,
        'expectedStatus' => $expectedStatus,
        'status' => $targetStatus,
    ]);
}

function authorStatusOperation(PDO $db, string $operationId): ?array
{
    $statement = $db->prepare('SELECT * FROM ay_v2_author_status_operations WHERE operation_id = :operation');
    $statement->execute(['operation' => $operationId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function authorStatusEventRows(PDO $db): array
{
    return $db->query(
        'SELECT event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action,
                object_type, object_id, object_label, author_id, author_label, book_id, book_label,
                source, result, description, before_json, after_json, detail_json, ip_address,
                user_agent, request_id, previous_hash, event_hash
         FROM ay_v2_audit_events ORDER BY id'
    )->fetchAll();
}

function authorStatusAssertAudit(PDO $db, array $privateMarkers): void
{
    $rows = authorStatusEventRows($db);
    authorStatusCheck($rows !== [], 'synthetic audit events exist');
    $validEvent = new ReflectionMethod(Archive::class, 'validEvent');
    $validEvent->setAccessible(true);
    $previousHash = str_repeat('0', 64);
    foreach ($rows as $row) {
        authorStatusCheck($validEvent->invoke(new Archive($db), $row) === true, 'Archive::validEvent accepts stored status audit event');
        authorStatusCheck(hash_equals($previousHash, (string) $row['previous_hash']), 'status audit chain links in event order');
        $previousHash = (string) $row['event_hash'];
        $serialized = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ($privateMarkers as $privateMarker) {
            authorStatusCheck(!str_contains($serialized, $privateMarker), 'private legacy member data is absent from audit event');
        }
    }
    $mutated = $rows[0];
    $mutated['description'] = (string) $mutated['description'] . ' tampered';
    authorStatusCheck($validEvent->invoke(new Archive($db), $mutated) === false, 'Archive::validEvent rejects a modified status audit event');
    $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1')->fetchColumn();
    authorStatusCheck(is_string($head) && hash_equals($previousHash, $head), 'audit chain head matches last synthetic status event');
}

function authorStatusExpectDenied(PDO $writer, string $sql, string $stage): void
{
    try {
        $writer->exec($sql);
    } catch (PDOException) {
        return;
    }
    throw new AuthorStatusFixtureFailure($stage);
}

function authorStatusCreateTrigger(PDO $root, string $schema, string $name, string $action): void
{
    $trigger = authorStatusIdentifier($name);
    $qualifiedSchema = authorStatusIdentifier($schema);
    $root->exec(
        'CREATE TRIGGER ' . $qualifiedSchema . '.' . $trigger . ' BEFORE INSERT ON ' . $qualifiedSchema . '.`ay_v2_audit_events` '
        . "FOR EACH ROW BEGIN IF NEW.action = " . $root->quote($action)
        . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated author status audit fault'; END IF; END"
    );
}

function authorStatusDropTrigger(PDO $root, string $schema, string $name): void
{
    $root->exec('DROP TRIGGER ' . authorStatusIdentifier($schema) . '.' . authorStatusIdentifier($name));
}

function authorStatusCreateLegacySchema(PDO $root, string $schema, string $engine, bool $numericUcode): void
{
    $root->exec('CREATE DATABASE ' . authorStatusIdentifier($schema) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $legacy = authorStatusConnect(
        'mysql:host=127.0.0.1;port=13306;dbname=' . $schema . ';charset=utf8mb4',
        'root',
        (string) getenv('MYSQL_ROOT_PASSWORD')
    );
    $ucodeColumn = $numericUcode
        ? 'ucode BIGINT UNSIGNED NOT NULL'
        : 'ucode VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
    $statusColumn = $numericUcode ? 'status TINYINT UNSIGNED NOT NULL DEFAULT 0' : "status CHAR(1) NOT NULL DEFAULT '0'";
    $legacy->exec(
        'CREATE TABLE ay_member (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ' . $ucodeColumn . ',
             ' . $statusColumn . ',
            sign TINYINT NOT NULL DEFAULT 1,
            email VARCHAR(190) NOT NULL DEFAULT \'\',
            private_note VARCHAR(255) NOT NULL DEFAULT \'\',
            password_hash CHAR(64) NOT NULL DEFAULT \'\',
            PRIMARY KEY (id),
            UNIQUE KEY uq_author_status_fixture_ucode (ucode)
        ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $legacy->exec(
        'CREATE TABLE ay_member_private (
            member_id BIGINT UNSIGNED NOT NULL,
            private_value VARCHAR(255) NOT NULL,
            PRIMARY KEY (member_id)
        ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function authorStatusAssertWriterGrants(PDO $writer, int $memberId, string $privateMarker): void
{
    $query = $writer->prepare('SELECT id, ucode, status, sign FROM ay_member WHERE id = :id');
    $query->execute(['id' => $memberId]);
    authorStatusCheck(is_array($query->fetch()), 'writer can read only the required legacy columns');
    authorStatusExpectDenied(
        $writer,
        'SELECT private_note FROM ay_member WHERE id = ' . $memberId,
        'writer cannot read a private legacy column'
    );
    authorStatusExpectDenied(
        $writer,
        'UPDATE ay_member SET private_note = ' . $writer->quote($privateMarker . '-forbidden') . ' WHERE id = ' . $memberId,
        'writer cannot update an extra legacy column'
    );
    authorStatusExpectDenied(
        $writer,
        'UPDATE ay_member_private SET private_value = ' . $writer->quote($privateMarker . '-forbidden') . ' WHERE member_id = ' . $memberId,
        'writer cannot update a separate legacy table'
    );
    authorStatusExpectDenied(
        $writer,
        'DELETE FROM ay_member WHERE id = ' . $memberId,
        'writer cannot delete a legacy member row'
    );
}

function authorStatusCreateService(PDO $db, PDO $writer): AuthorStatus
{
    $audit = new Audit($db);
    $rbac = new Rbac($db, $audit);
    return new AuthorStatus($db, $rbac, $audit, $writer);
}

function authorStatusRunMyisamRejection(
    PDO $v2Owner,
    PDO $legacyOwner,
    string $legacySchema,
    string $appUser,
    string $appPassword,
    string $writerUser,
    string $writerPassword
): void {
    $ucode = '992000000';
    $memberId = authorStatusSeedMember($legacyOwner, $ucode, 0, 1, 'private_myisam_rejection');
    $readRoleId = authorStatusSeedRole($v2Owner, 'author_status_read_myisam_reject',
        'Author status read MyISAM rejection', 'authors.read', [$ucode]);
    $manageRoleId = authorStatusSeedRole($v2Owner, 'author_status_manage_myisam_reject',
        'Author status manage MyISAM rejection', 'authors.status.manage', [$ucode]);
    $actor = authorStatusSeedActor($v2Owner, 'author_status_myisam_reject_' . bin2hex(random_bytes(4)),
        'Author status MyISAM rejection', [$readRoleId, $manageRoleId]);
    $writer = new AuthorStatusCountingPdo(
        'mysql:host=127.0.0.1;port=13306;dbname=' . $legacySchema . ';charset=utf8mb4',
        $writerUser,
        $writerPassword,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_AUTOCOMMIT => true,
            PDO::ATTR_TIMEOUT => 4,
        ]
    );
    $appDsn = 'mysql:host=127.0.0.1;port=13306;dbname=' . (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn() . ';charset=utf8mb4';
    $appDb = authorStatusConnect($appDsn, $appUser, $appPassword);
    $service = authorStatusCreateService($appDb, $writer);
    $operationId = bin2hex(random_bytes(16));
    $eventsBefore = (int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $actor, $ucode, $operationId, 0, 1, (string) $memberId),
        503,
        'MyISAM change is rejected before intent'
    );
    authorStatusCheck(authorStatusOperation($v2Owner, $operationId) === null, 'MyISAM rejection creates no operation intent');
    authorStatusCheck((int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === $eventsBefore,
        'MyISAM rejection appends no audit event');
    authorStatusCheck($writer->statusUpdateAttempts === 0, 'MyISAM rejection performs no legacy status CAS');
    $member = authorStatusMember($legacyOwner, $ucode);
    authorStatusCheck(is_array($member) && (int) $member['status'] === 0, 'MyISAM rejection leaves legacy row unchanged');
}

function authorStatusRunEngineSuite(
    PDO $root,
    PDO $v2Owner,
    PDO $legacyOwner,
    string $legacySchema,
    string $engineKey,
    string $ucodeBase,
    string $appUser,
    string $appPassword,
    string $writerUser,
    string $writerPassword,
    string $readUser,
    string $readPassword,
    array &$activeTriggers
): void {
    $allowedUcode = $ucodeBase;
    $readOnlyUcode = (string) ((int) $ucodeBase + 1);
    $manageOnlyUcode = (string) ((int) $ucodeBase + 2);
    $outsideUcode = (string) ((int) $ucodeBase + 3);
    $signedOutUcode = (string) ((int) $ucodeBase + 4);
    $nonBinaryUcode = (string) ((int) $ucodeBase + 5);
    $revokeUcode = (string) ((int) $ucodeBase + 6);
    $intentFailureUcode = (string) ((int) $ucodeBase + 7);
    $outcomeFailureUcode = (string) ((int) $ucodeBase + 8);
    $raceUcode = (string) ((int) $ucodeBase + 9);
    $missingUcode = (string) ((int) $ucodeBase + 10);

    $markers = [];
    $members = [];
    foreach ([
        $allowedUcode => ['status' => 0, 'sign' => 1],
        $readOnlyUcode => ['status' => 0, 'sign' => 1],
        $manageOnlyUcode => ['status' => 0, 'sign' => 1],
        $outsideUcode => ['status' => 0, 'sign' => 1],
        $signedOutUcode => ['status' => 0, 'sign' => 0],
        $nonBinaryUcode => ['status' => 2, 'sign' => 1],
        $revokeUcode => ['status' => 0, 'sign' => 1],
        $intentFailureUcode => ['status' => 0, 'sign' => 1],
        $outcomeFailureUcode => ['status' => 0, 'sign' => 1],
        $raceUcode => ['status' => 0, 'sign' => 1],
    ] as $ucode => $values) {
        $ucode = (string) $ucode;
        $marker = 'private_' . $engineKey . '_' . $ucode;
        $members[$ucode] = authorStatusSeedMember($legacyOwner, $ucode, $values['status'], $values['sign'], $marker);
        $markers[] = $marker;
        $legacyOwner->prepare('INSERT INTO ay_member_private (member_id, private_value) VALUES (:id, :value)')
            ->execute(['id' => $members[$ucode], 'value' => $marker . '-table']);
    }

    $readRoleCode = 'author_status_read_' . $engineKey;
    $manageRoleCode = 'author_status_manage_' . $engineKey;
    $readRoleId = authorStatusSeedRole($v2Owner, $readRoleCode, 'Author status read fixture ' . $engineKey,
        'authors.read', [$allowedUcode, $readOnlyUcode, $signedOutUcode, $nonBinaryUcode, $revokeUcode,
            $intentFailureUcode, $outcomeFailureUcode, $raceUcode, $missingUcode]);
    $manageRoleId = authorStatusSeedRole($v2Owner, $manageRoleCode, 'Author status manage fixture ' . $engineKey,
        'authors.status.manage', [$allowedUcode, $manageOnlyUcode, $signedOutUcode, $nonBinaryUcode, $revokeUcode,
            $intentFailureUcode, $outcomeFailureUcode, $raceUcode, $missingUcode]);
    $prefix = 'author_status_' . $engineKey . '_' . bin2hex(random_bytes(4));
    $manager = authorStatusSeedActor($v2Owner, $prefix . '_manager', 'Author status manager ' . $engineKey, [$readRoleId, $manageRoleId]);
    $reader = authorStatusSeedActor($v2Owner, $prefix . '_reader', 'Author status reader ' . $engineKey, [$readRoleId]);
    $writerOnly = authorStatusSeedActor($v2Owner, $prefix . '_write', 'Author status manage-only ' . $engineKey, [$manageRoleId]);

    $dsn = 'mysql:host=127.0.0.1;port=13306;dbname=' . $legacySchema . ';charset=utf8mb4';
    $writer = new AuthorStatusCountingPdo($dsn, $writerUser, $writerPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_AUTOCOMMIT => true,
        PDO::ATTR_TIMEOUT => 4,
    ]);
    authorStatusAssertWriterGrants($writer, $members[$allowedUcode], $markers[0]);
    $initialStatusAttempts = $writer->statusUpdateAttempts;
    $appDsn = str_replace('dbname=shan_admin_v2_test;', 'dbname=' . (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn() . ';', AUTHOR_STATUS_TEST_DSN);
    $appDb = authorStatusConnect($appDsn, $appUser, $appPassword);
    authorStatusExpectDenied(
        $appDb,
        'SELECT status FROM ' . authorStatusIdentifier($legacySchema) . '.`ay_member` LIMIT 1',
        $engineKey . ' V2 app account has no direct legacy-table access'
    );
    $service = authorStatusCreateService($appDb, $writer);

    $staleMemberOperation = bin2hex(random_bytes(16));
    $eventsBeforeStaleMember = (int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    $writesBeforeStaleMember = $writer->statusUpdateAttempts;
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $allowedUcode, $staleMemberOperation, 0, 1,
            (string) ($members[$allowedUcode] + 1)),
        409,
        $engineKey . ' same ucode with stale member primary key is rejected'
    );
    authorStatusCheck(authorStatusOperation($v2Owner, $staleMemberOperation) === null,
        $engineKey . ' stale member ID creates no operation intent');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeStaleMember,
        $engineKey . ' stale member ID makes no legacy CAS');
    authorStatusCheck((int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === $eventsBeforeStaleMember,
        $engineKey . ' stale member ID appends no audit event');

    $operationOne = bin2hex(random_bytes(16));
    $first = authorStatusChange($service, $manager, $allowedUcode, $operationOne, 0, 1, (string) $members[$allowedUcode]);
    authorStatusCheck(($first['state'] ?? null) === 'applied' && ($first['status'] ?? null) === 1, $engineKey . ' 0-to-1 applied');
    authorStatusCheck(($first['memberId'] ?? null) === (string) $members[$allowedUcode], $engineKey . ' result carries canonical memberId string');
    authorStatusCheck(array_diff(array_keys($first), [
        'operationId', 'authorUcode', 'memberId', 'expectedStatus', 'status', 'state', 'observedStatus', 'message', 'updatedAt',
    ]) === [], $engineKey . ' public result excludes internal member fields');
    authorStatusCheck(!str_contains(json_encode($first, JSON_THROW_ON_ERROR), $markers[0]), $engineKey . ' result excludes private member data');
    $row = authorStatusMember($legacyOwner, $allowedUcode);
    authorStatusCheck(is_array($row) && (int) $row['status'] === 1, $engineKey . ' 0-to-1 legacy state');
    $ledger = authorStatusOperation($v2Owner, $operationOne);
    authorStatusCheck(is_array($ledger) && (int) $ledger['legacy_member_id'] === $members[$allowedUcode], $engineKey . ' operation pins exact legacy member ID');
    authorStatusCheck($writer->statusUpdateAttempts === $initialStatusAttempts + 1, $engineKey . ' exactly one legacy CAS on first operation');

    $eventCount = (int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    $replayed = authorStatusChange($service, $manager, $allowedUcode, $operationOne, 0, 1, (string) $members[$allowedUcode]);
    authorStatusCheck(($replayed['state'] ?? null) === 'applied', $engineKey . ' successful operation replay');
    authorStatusCheck($writer->statusUpdateAttempts === $initialStatusAttempts + 1, $engineKey . ' replay does not repeat legacy CAS');
    authorStatusCheck((int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === $eventCount,
        $engineKey . ' replay does not append another audit event');
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $allowedUcode, $operationOne, 0, 1,
            (string) ($members[$allowedUcode] + 1)),
        409,
        $engineKey . ' reused operation ID with different member primary key is rejected'
    );
    authorStatusCheck($writer->statusUpdateAttempts === $initialStatusAttempts + 1,
        $engineKey . ' mismatched-member replay does not repeat legacy CAS');
    authorStatusCheck((int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === $eventCount,
        $engineKey . ' mismatched-member replay appends no audit event');
    $inspected = $service->inspect($manager, $allowedUcode, $operationOne);
    authorStatusCheck(($inspected['operationId'] ?? null) === $operationOne, $engineKey . ' public ledger inspection');

    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $allowedUcode, $operationOne, 1, 0, (string) $members[$allowedUcode]),
        409,
        $engineKey . ' reused operation ID with conflicting parameters is rejected'
    );
    authorStatusCheck($writer->statusUpdateAttempts === $initialStatusAttempts + 1, $engineKey . ' conflicting replay does not write legacy status');

    $operationTwo = bin2hex(random_bytes(16));
    $second = authorStatusChange($service, $manager, $allowedUcode, $operationTwo, 1, 0, (string) $members[$allowedUcode]);
    authorStatusCheck(($second['state'] ?? null) === 'applied' && ($second['status'] ?? null) === 0, $engineKey . ' 1-to-0 applied');
    authorStatusCheck($writer->statusUpdateAttempts === $initialStatusAttempts + 2, $engineKey . ' second distinct transition performs one CAS');

    foreach ([
        ['operationId' => 'not-an-operation-id', 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => 0, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => '0', 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => 0, 'status' => true],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => 2, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => 0, 'status' => 2],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => (string) $members[$allowedUcode], 'expectedStatus' => 0, 'status' => 0],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => '', 'expectedStatus' => 0, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => '0', 'expectedStatus' => 0, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => '01', 'expectedStatus' => 0, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'memberId' => $members[$allowedUcode], 'expectedStatus' => 0, 'status' => 1],
        ['operationId' => bin2hex(random_bytes(16)), 'expectedStatus' => 0, 'status' => 1],
    ] as $invalidInput) {
        authorStatusExpectHttp(fn() => $service->change($manager, $allowedUcode, $invalidInput), 422,
            $engineKey . ' strict memberId/input/noop validation');
    }
    $missingReconcileId = bin2hex(random_bytes(16));
    $eventsBeforeMissingReconcile = (int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    $writesBeforeMissingReconcile = $writer->statusUpdateAttempts;
    authorStatusExpectHttp(
        fn() => $service->reconcile($manager, $allowedUcode, $missingReconcileId),
        404,
        $engineKey . ' reconcile refuses a nonexistent operation ID'
    );
    authorStatusCheck(authorStatusOperation($v2Owner, $missingReconcileId) === null,
        $engineKey . ' nonexistent reconcile creates no intent');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeMissingReconcile,
        $engineKey . ' nonexistent reconcile performs no legacy CAS');
    authorStatusCheck((int) $v2Owner->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === $eventsBeforeMissingReconcile,
        $engineKey . ' nonexistent reconcile appends no audit event');

    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $outsideUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$outsideUcode]),
        404,
        $engineKey . ' read/manage scope intersection denies outside author'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $readOnlyUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$readOnlyUcode]),
        404,
        $engineKey . ' read-only scope is not enough to manage author'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $manageOnlyUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$manageOnlyUcode]),
        404,
        $engineKey . ' manage-only scope outside read scope is denied'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $reader, $allowedUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$allowedUcode]),
        403,
        $engineKey . ' read-only role cannot manage status'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $writerOnly, $allowedUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$allowedUcode]),
        403,
        $engineKey . ' manage role without read permission cannot act'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $missingUcode, bin2hex(random_bytes(16)), 0, 1, '999999999999'),
        404,
        $engineKey . ' missing author is not found'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $signedOutUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$signedOutUcode]),
        404,
        $engineKey . ' sign-zero author is not found'
    );
    authorStatusExpectHttp(
        fn() => authorStatusChange($service, $manager, $nonBinaryUcode, bin2hex(random_bytes(16)), 0, 1, (string) $members[$nonBinaryUcode]),
        409,
        $engineKey . ' non-binary legacy status is rejected without write'
    );
    authorStatusCheck((int) authorStatusMember($legacyOwner, $nonBinaryUcode)['status'] === 2,
        $engineKey . ' non-binary status remains untouched');

    $revokedOperation = bin2hex(random_bytes(16));
    $revocationDb = new AuthorStatusBeginHookPdo($appDsn, $appUser, $appPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
    ], function () use ($v2Owner, $manager, $manageRoleId): void {
        $remove = $v2Owner->prepare('DELETE FROM ay_v2_user_roles WHERE user_id = :user_id AND role_id = :role_id');
        $remove->execute(['user_id' => (int) $manager['id'], 'role_id' => $manageRoleId]);
    });
    $revokedService = authorStatusCreateService($revocationDb, $writer);
    $writesBeforeRevocation = $writer->statusUpdateAttempts;
    authorStatusExpectHttp(
        fn() => authorStatusChange($revokedService, $manager, $revokeUcode, $revokedOperation, 0, 1,
            (string) $members[$revokeUcode]),
        403,
        $engineKey . ' phase-two role revocation blocks legacy write'
    );
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeRevocation, $engineKey . ' revoked phase-two request makes no CAS');
    $revokedOperationRow = authorStatusOperation($v2Owner, $revokedOperation);
    authorStatusCheck(is_array($revokedOperationRow) && $revokedOperationRow['state'] === 'pending'
        && $revokedOperationRow['intent_event_id'] !== null, $engineKey . ' revoked phase-two request preserves durable pending intent');

    $restore = $v2Owner->prepare(
        'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
    );
    $restore->execute(['user_id' => (int) $manager['id'], 'role_id' => $manageRoleId]);

    $tokenManager = $manager + ['_token_hash' => hash('sha256', authorStatusSeedToken($v2Owner, $manager))];
    $revokedTokenOperation = bin2hex(random_bytes(16));
    $tokenRevocationDb = new AuthorStatusBeginHookPdo($appDsn, $appUser, $appPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
    ], function () use ($v2Owner, $tokenManager): void {
        $v2Owner->prepare('UPDATE ay_v2_tokens SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=:hash')
            ->execute(['hash' => $tokenManager['_token_hash']]);
    });
    $writesBeforeTokenRevocation = $writer->statusUpdateAttempts;
    $tokenRevokedService = authorStatusCreateService($tokenRevocationDb, $writer);
    authorStatusExpectHttp(
        fn() => authorStatusChange($tokenRevokedService, $tokenManager, $revokeUcode, $revokedTokenOperation, 0, 1,
            (string) $members[$revokeUcode]),
        401,
        $engineKey . ' phase-two token revocation blocks legacy write'
    );
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeTokenRevocation
        && (int) authorStatusMember($legacyOwner, $revokeUcode)['status'] === 0, 'revoked token makes no CAS');

    $raceId = bin2hex(random_bytes(16));
    $revocationDb = new AuthorStatusBeginHookPdo($appDsn, $appUser, $appPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
    ], function () use ($legacyOwner, $raceUcode): void {
        $update = $legacyOwner->prepare('UPDATE ay_member SET status = 1 WHERE ucode = :ucode AND sign <> 0');
        $update->execute(['ucode' => $raceUcode]);
    });
    $raceService = authorStatusCreateService($revocationDb, $writer);
    $writesBeforeRace = $writer->statusUpdateAttempts;
    $raceResult = authorStatusChange($raceService, $manager, $raceUcode, $raceId, 0, 1, (string) $members[$raceUcode]);
    authorStatusCheck(($raceResult['state'] ?? null) === 'conflict', $engineKey . ' deterministic legacy CAS race is reported as conflict');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeRace + 1, $engineKey . ' race invokes only the conditional CAS');
    authorStatusCheck((int) authorStatusMember($legacyOwner, $raceUcode)['status'] === 1,
        $engineKey . ' concurrent synthetic status change remains intact');

    $intentTrigger = 'author_status_intent_' . $engineKey . '_' . bin2hex(random_bytes(3));
    authorStatusCreateTrigger($root, (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $intentTrigger,
        'author.status_change.requested');
    $activeTriggers[] = [(string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $intentTrigger];
    $intentId = bin2hex(random_bytes(16));
    $writesBeforeIntentFailure = $writer->statusUpdateAttempts;
    try {
        authorStatusChange($service, $manager, $intentFailureUcode, $intentId, 0, 1, (string) $members[$intentFailureUcode]);
        throw new AuthorStatusFixtureFailure($engineKey . ' intent audit failure must abort request');
    } catch (PDOException) {
        // The synthetic BEFORE INSERT trigger failed in the intent transaction.
    }
    authorStatusCheck(authorStatusOperation($v2Owner, $intentId) === null, $engineKey . ' failed intent leaves no ledger operation');
    authorStatusCheck((int) authorStatusMember($legacyOwner, $intentFailureUcode)['status'] === 0,
        $engineKey . ' failed intent leaves legacy status unchanged');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeIntentFailure,
        $engineKey . ' failed intent never attempts legacy CAS');
    authorStatusDropTrigger($root, (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $intentTrigger);
    array_pop($activeTriggers);

    $outcomeTrigger = 'author_status_outcome_' . $engineKey . '_' . bin2hex(random_bytes(3));
    authorStatusCreateTrigger($root, (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $outcomeTrigger,
        'author.status_changed');
    $activeTriggers[] = [(string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $outcomeTrigger];
    $outcomeId = bin2hex(random_bytes(16));
    $writesBeforeOutcomeFailure = $writer->statusUpdateAttempts;
    $pending = authorStatusChange($service, $manager, $outcomeFailureUcode, $outcomeId, 0, 1,
        (string) $members[$outcomeFailureUcode]);
    authorStatusCheck(($pending['state'] ?? null) === 'pending', $engineKey . ' failed outcome audit leaves operation pending');
    authorStatusCheck((int) authorStatusMember($legacyOwner, $outcomeFailureUcode)['status'] === 1,
        $engineKey . ' successful legacy CAS survives outcome audit failure');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeOutcomeFailure + 1,
        $engineKey . ' outcome failure includes one initial legacy CAS');
    $pendingLedger = authorStatusOperation($v2Owner, $outcomeId);
    authorStatusCheck(is_array($pendingLedger) && $pendingLedger['state'] === 'pending'
        && $pendingLedger['outcome_event_id'] === null, $engineKey . ' pending ledger retains intent only');
    authorStatusDropTrigger($root, (string) $v2Owner->query('SELECT DATABASE()')->fetchColumn(), $outcomeTrigger);
    array_pop($activeTriggers);
    $reconciled = $service->reconcile($manager, $outcomeFailureUcode, $outcomeId);
    authorStatusCheck(($reconciled['state'] ?? null) === 'reconciled', $engineKey . ' same operation ID reconciles by observation');
    authorStatusCheck($writer->statusUpdateAttempts === $writesBeforeOutcomeFailure + 1,
        $engineKey . ' reconciliation is read-only and performs no second CAS');
    $reconciledLedger = authorStatusOperation($v2Owner, $outcomeId);
    authorStatusCheck(is_array($reconciledLedger) && $reconciledLedger['state'] === 'reconciled',
        $engineKey . ' reconciled ledger state is durable');

    authorStatusRunHttpSmoke([
        'ADMIN_V2_DSN' => $appDsn,
        'ADMIN_V2_DB_USER' => $appUser,
        'ADMIN_V2_DB_PASSWORD' => $appPassword,
        'ADMIN_V2_LEGACY_DSN' => $dsn,
        'ADMIN_V2_LEGACY_DB_USER' => $readUser,
        'ADMIN_V2_LEGACY_DB_PASSWORD' => $readPassword,
        'ADMIN_V2_LEGACY_WRITE_DSN' => $dsn,
        'ADMIN_V2_LEGACY_WRITE_DB_USER' => $writerUser,
        'ADMIN_V2_LEGACY_WRITE_DB_PASSWORD' => $writerPassword,
    ], $allowedUcode, (string) $members[$allowedUcode], $readOnlyUcode, (string) $members[$readOnlyUcode],
        authorStatusSeedToken($v2Owner, $manager), authorStatusSeedToken($v2Owner, $reader));
    authorStatusCheck((int) authorStatusMember($legacyOwner, $allowedUcode)['status'] === 1
        && (int) authorStatusMember($legacyOwner, $readOnlyUcode)['status'] === 0,
        'real HTTP requests update only the intended and authorized author');
    authorStatusAssertAudit($v2Owner, $markers);
}

$stage = 'isolation preflight';
$createdUsers = [];
$createdSchemas = [];
$activeTriggers = [];
try {
    $root = authorStatusConnect(AUTHOR_STATUS_ROOT_DSN, 'root', $rootPassword);
    $accountHost = authorStatusPeerHost($root);
    $suffix = bin2hex(random_bytes(6));
    $v2Schema = 'shan_admin_v2_test_authorv2_' . $suffix;
    $innoSchema = 'shan_admin_v2_test_authorin_' . $suffix;
    $myisamSchema = 'shan_admin_v2_test_authormy_' . $suffix;
    $appUser = 'sv_authorv2_' . $suffix;
    $writerUser = 'sw_authorv2_' . $suffix;
    $readUser = 'sr_authorv2_' . $suffix;
    $appPassword = bin2hex(random_bytes(24));
    $writerPassword = bin2hex(random_bytes(24));
    $readPassword = bin2hex(random_bytes(24));
    $otherDbIdentities = array_values(array_filter([
        $appUser,
        $readUser,
        getenv('ADMIN_V2_DB_USER') ?: '',
        getenv('ADMIN_V2_LEGACY_DB_USER') ?: '',
        getenv('ADMIN_V2_LEGACY_WRITE_DB_USER') ?: '',
    ], static fn(string $identity): bool => $identity !== ''));
    authorStatusCheck(!in_array($writerUser, $otherDbIdentities, true),
        'synthetic writer identity differs from API and legacy read/write identities');

    foreach ([$v2Schema, $innoSchema, $myisamSchema] as $schema) {
        $exists = $root->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :schema');
        $exists->execute(['schema' => $schema]);
        authorStatusCheck((int) $exists->fetchColumn() === 0, 'random schema ownership preflight');
    }
    $stage = 'create isolated V2 schema and apply migrations twice';
    $root->exec('CREATE DATABASE ' . authorStatusIdentifier($v2Schema) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $createdSchemas[] = $v2Schema;
    $v2Owner = authorStatusConnect(
        'mysql:host=127.0.0.1;port=13306;dbname=' . $v2Schema . ';charset=utf8mb4',
        'root',
        $rootPassword
    );
    for ($pass = 0; $pass < 2; $pass++) {
        authorStatusApplyMigration($v2Owner, dirname(__DIR__) . '/database/001_admin_v2.sql');
        authorStatusApplyMigration($v2Owner, dirname(__DIR__) . '/database/008_author_status.sql');
        authorStatusApplyMigration($v2Owner, dirname(__DIR__) . '/database/012_legacy_identity.sql');
    }

    $stage = 'create isolated legacy engine schemas';
    authorStatusCreateLegacySchema($root, $innoSchema, 'InnoDB', true);
    $createdSchemas[] = $innoSchema;
    authorStatusCreateLegacySchema($root, $myisamSchema, 'MyISAM', false);
    $createdSchemas[] = $myisamSchema;

    $stage = 'create schema-scoped synthetic accounts';
    $root->exec('CREATE USER ' . authorStatusAccount($appUser, $accountHost) . ' IDENTIFIED BY ' . $root->quote($appPassword));
    $createdUsers[] = ['name' => $appUser, 'host' => $accountHost];
    $root->exec('CREATE USER ' . authorStatusAccount($writerUser, $accountHost) . ' IDENTIFIED BY ' . $root->quote($writerPassword));
    $createdUsers[] = ['name' => $writerUser, 'host' => $accountHost];
    $root->exec('CREATE USER ' . authorStatusAccount($readUser, $accountHost) . ' IDENTIFIED BY ' . $root->quote($readPassword));
    $createdUsers[] = ['name' => $readUser, 'host' => $accountHost];
    foreach (['ay_v2_users', 'ay_v2_roles', 'ay_v2_user_roles', 'ay_v2_role_permissions', 'ay_v2_role_scopes', 'ay_v2_tokens', 'ay_v2_admin_links'] as $table) {
        $root->exec(
            'GRANT SELECT ON ' . authorStatusIdentifier($v2Schema) . '.' . authorStatusIdentifier($table)
            . ' TO ' . authorStatusAccount($appUser, $accountHost)
        );
    }
    $root->exec('GRANT UPDATE (`last_used_at`) ON ' . authorStatusIdentifier($v2Schema) . '.`ay_v2_tokens`'
        . ' TO ' . authorStatusAccount($appUser, $accountHost));
    $root->exec('GRANT SELECT (`id`, `ucode`, `status`, `sign`) ON ' . authorStatusIdentifier($innoSchema) . '.`ay_member`'
        . ' TO ' . authorStatusAccount($readUser, $accountHost));
    $root->exec(
        'GRANT SELECT, INSERT, UPDATE ON ' . authorStatusIdentifier($v2Schema) . '.`ay_v2_author_status_operations`'
        . ' TO ' . authorStatusAccount($appUser, $accountHost)
    );
    $root->exec(
        'GRANT SELECT, UPDATE (`last_event_id`, `last_hash`, `updated_at`) ON '
        . authorStatusIdentifier($v2Schema) . '.`ay_v2_audit_chain` TO ' . authorStatusAccount($appUser, $accountHost)
    );
    $root->exec(
        'GRANT SELECT, INSERT ON ' . authorStatusIdentifier($v2Schema) . '.`ay_v2_audit_events`'
        . ' TO ' . authorStatusAccount($appUser, $accountHost)
    );
    foreach ([$innoSchema, $myisamSchema] as $legacySchema) {
        $root->exec(
            'GRANT SELECT (`id`, `ucode`, `status`, `sign`), UPDATE (`status`) ON '
            . authorStatusIdentifier($legacySchema) . '.`ay_member` TO ' . authorStatusAccount($writerUser, $accountHost)
        );
    }

    $stage = 'verify complete legacy key and least-privilege grants';
    foreach ([[$innoSchema, 'InnoDB'], [$myisamSchema, 'MyISAM']] as [$schema, $engine]) {
        $legacyOwner = authorStatusConnect(
            'mysql:host=127.0.0.1;port=13306;dbname=' . $schema . ';charset=utf8mb4',
            'root',
            $rootPassword
        );
        $table = $legacyOwner->query(
            "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $legacyOwner->quote($schema)
            . " AND TABLE_NAME = 'ay_member'"
        )->fetchColumn();
        authorStatusCheck($table === $engine, $engine . ' synthetic ay_member table engine');
        $index = $legacyOwner->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = " . $legacyOwner->quote($schema) . " AND TABLE_NAME = 'ay_member'
               AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'
             GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND SUM(COLUMN_NAME = 'ucode' AND SUB_PART IS NULL) = 1"
        )->fetchColumn();
        authorStatusCheck($index !== false, $engine . ' complete unique ucode key');
        $primaryId = $legacyOwner->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = " . $legacyOwner->quote($schema) . " AND TABLE_NAME = 'ay_member' AND INDEX_NAME = 'PRIMARY'
             GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND SUM(COLUMN_NAME = 'id' AND SUB_PART IS NULL) = 1"
        )->fetchColumn();
        authorStatusCheck($primaryId !== false, $engine . ' complete single-column id primary key');
        $columns = $legacyOwner->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = " . $legacyOwner->quote($schema)
            . " AND TABLE_NAME = 'ay_member'"
        )->fetchAll(PDO::FETCH_COLUMN);
        authorStatusCheck(!array_diff(['id', 'ucode', 'status', 'sign', 'private_note', 'password_hash'], $columns),
            $engine . ' legacy fixture includes CAS and private fields');
    }

    $stage = 'InnoDB AuthorStatus integration suite';
    $innoOwner = authorStatusConnect('mysql:host=127.0.0.1;port=13306;dbname=' . $innoSchema . ';charset=utf8mb4', 'root', $rootPassword);
    authorStatusRunEngineSuite($root, $v2Owner, $innoOwner, $innoSchema, 'inno', '991000000', $appUser, $appPassword,
        $writerUser, $writerPassword, $readUser, $readPassword, $activeTriggers);
    $myisamOwner = authorStatusConnect('mysql:host=127.0.0.1;port=13306;dbname=' . $myisamSchema . ';charset=utf8mb4', 'root', $rootPassword);
    $stage = 'MyISAM rejected before intent';
    authorStatusRunMyisamRejection($v2Owner, $myisamOwner, $myisamSchema, $appUser, $appPassword,
        $writerUser, $writerPassword);

    fwrite(STDOUT, "PASS AuthorStatus isolated integration: InnoDB only; MyISAM rejected before intent; scoped authorization, CAS races, audit recovery, replay, and real loopback HTTP.\n");
} catch (Throwable $error) {
    if ($error instanceof PDOException) {
        $candidate = (string) $error->getCode();
        $sqlState = preg_match('/\A[0-9A-Z]{5}\z/D', $candidate) === 1 ? $candidate : 'unknown';
        $rawVendorCode = $error->errorInfo[1] ?? null;
        $vendorCode = is_int($rawVendorCode) || (is_string($rawVendorCode) && preg_match('/\A[0-9]{1,6}\z/D', $rawVendorCode) === 1)
            ? (string) $rawVendorCode
            : 'unknown';
        $detail = 'SQLSTATE=' . $sqlState . ' vendor=' . $vendorCode;
    } else {
        $detail = $error instanceof AuthorStatusFixtureFailure || $error instanceof AuthorStatusHttpSmokeFailure
            ? $error->getMessage() : get_class($error);
    }
    fwrite(STDERR, 'FAIL author-status fixture stage=' . $stage . ' detail=' . $detail
        . ' at=' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    $exitCode = 1;
} finally {
    if (isset($root) && $root instanceof PDO) {
        foreach ($activeTriggers as [$schema, $trigger]) {
            try {
                authorStatusDropTrigger($root, (string) $schema, (string) $trigger);
            } catch (Throwable) {
                fwrite(STDERR, "WARN could not remove an owned synthetic trigger.\n");
            }
        }
        foreach ($createdUsers as $account) {
            try {
                $root->exec('DROP USER IF EXISTS ' . authorStatusAccount((string) $account['name'], (string) $account['host']));
            } catch (Throwable) {
                fwrite(STDERR, "WARN could not remove an owned synthetic DB account.\n");
            }
        }
    }
}

if (isset($exitCode) && $exitCode !== 0) {
    exit($exitCode);
}

fwrite(STDOUT, 'Synthetic schemas retained for inspection: ' . implode(', ', $createdSchemas) . "\n");
