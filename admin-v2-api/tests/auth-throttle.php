<?php
declare(strict_types=1);

use Shan\AdminV2\Audit;
use Shan\AdminV2\Auth;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Rbac;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/Rbac.php';
require dirname(__DIR__) . '/src/Auth.php';

function authThrottleCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function authThrottleExpectStatus(Auth $auth, string $username, string $password, string $ip, int $status, string $label): void
{
    authThrottleSetIp($ip);
    try {
        $auth->login($username, $password);
    } catch (HttpException $error) {
        authThrottleCheck($error->status === $status, $label . ': expected HTTP ' . $status . ', got HTTP ' . $error->status);
        return;
    }
    throw new RuntimeException($label . ': expected an HTTP exception.');
}

function authThrottleSetIp(string $ip): void
{
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTP_X_REQUEST_ID'] = bin2hex(random_bytes(16));
}

function authThrottleUsernameHash(string $username): string
{
    return hash('sha256', mb_strtolower(trim($username), 'UTF-8'));
}

function authThrottleSeedAttempts(PDO $fixtureDb, string $usernameHash, string $ip, int $succeeded, int $count, bool $old = false): void
{
    $timestamp = $old
        ? 'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 16 MINUTE)'
        : 'UTC_TIMESTAMP(6)';
    $statement = $fixtureDb->prepare(
        'INSERT INTO ay_v2_login_attempts (username_hash, ip_address, succeeded, attempted_at)
         VALUES (:username_hash, :ip, :succeeded, ' . $timestamp . ')'
    );
    for ($i = 0; $i < $count; $i++) {
        $statement->execute([
            'username_hash' => $usernameHash,
            'ip' => $ip,
            'succeeded' => $succeeded,
        ]);
    }
}

function authThrottleAttemptTotal(PDO $db, string $ip, ?string $usernameHash = null): int
{
    if ($usernameHash === null) {
        $statement = $db->prepare('SELECT COUNT(*) FROM ay_v2_login_attempts WHERE ip_address = :ip');
        $statement->execute(['ip' => $ip]);
    } else {
        $statement = $db->prepare(
            'SELECT COUNT(*) FROM ay_v2_login_attempts WHERE username_hash = :username_hash AND ip_address = :ip'
        );
        $statement->execute(['username_hash' => $usernameHash, 'ip' => $ip]);
    }
    return (int) $statement->fetchColumn();
}

function authThrottleRecentFailures(PDO $db, string $ip, ?string $usernameHash = null): int
{
    if ($usernameHash === null) {
        $statement = $db->prepare(
            'SELECT COUNT(*) FROM ay_v2_login_attempts
             WHERE ip_address = :ip AND succeeded = 0
               AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 15 MINUTE)'
        );
        $statement->execute(['ip' => $ip]);
    } else {
        $statement = $db->prepare(
            'SELECT COUNT(*) FROM ay_v2_login_attempts
             WHERE username_hash = :username_hash AND ip_address = :ip AND succeeded = 0
               AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 15 MINUTE)'
        );
        $statement->execute(['username_hash' => $usernameHash, 'ip' => $ip]);
    }
    return (int) $statement->fetchColumn();
}

function authThrottleAuditSnapshot(PDO $db): array
{
    $head = $db->query('SELECT last_event_id, last_hash FROM ay_v2_audit_chain WHERE id = 1')->fetch();
    authThrottleCheck(is_array($head), 'The isolated audit chain row is missing.');
    $count = (int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    return [
        'last_event_id' => $head['last_event_id'] === null ? null : (int) $head['last_event_id'],
        'last_hash' => (string) $head['last_hash'],
        'event_count' => $count,
    ];
}

function authThrottleTokenCount(PDO $db, int $userId): int
{
    $statement = $db->prepare('SELECT COUNT(*) FROM ay_v2_tokens WHERE user_id = :user_id');
    $statement->execute(['user_id' => $userId]);
    return (int) $statement->fetchColumn();
}

function authThrottleExpectBlockedWithoutWrites(
    Auth $auth,
    PDO $db,
    string $username,
    string $password,
    string $ip,
    int $userId,
    int $expectedPairAttempts,
    int $expectedIpAttempts,
    string $label
): void {
    $usernameHash = authThrottleUsernameHash($username);
    authThrottleCheck(
        authThrottleAttemptTotal($db, $ip, $usernameHash) === $expectedPairAttempts,
        $label . ': unexpected pre-throttle username/IP attempt count.'
    );
    authThrottleCheck(
        authThrottleAttemptTotal($db, $ip) === $expectedIpAttempts,
        $label . ': unexpected pre-throttle IP attempt count.'
    );
    $beforeAudit = authThrottleAuditSnapshot($db);
    $beforeTokens = authThrottleTokenCount($db, $userId);

    authThrottleExpectStatus($auth, $username, $password, $ip, 429, $label);

    authThrottleCheck(
        authThrottleAttemptTotal($db, $ip, $usernameHash) === $expectedPairAttempts,
        $label . ': throttled login inserted a username/IP attempt.'
    );
    authThrottleCheck(
        authThrottleAttemptTotal($db, $ip) === $expectedIpAttempts,
        $label . ': throttled login inserted an IP attempt.'
    );
    authThrottleCheck(
        authThrottleAuditSnapshot($db) === $beforeAudit,
        $label . ': throttled login changed the audit chain head or event count.'
    );
    authThrottleCheck(
        authThrottleTokenCount($db, $userId) === $beforeTokens,
        $label . ': throttled login inserted a token.'
    );
}

if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    throw new RuntimeException('Refusing auth-throttle writes without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.');
}
$dsn = getenv('ADMIN_V2_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4') {
    throw new RuntimeException('Refusing auth-throttle writes outside the isolated localhost:13306 test schema.');
}

$appDb = new PDO($dsn, getenv('ADMIN_V2_DB_USER') ?: '', getenv('ADMIN_V2_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$fixtureDb = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$suffix = bin2hex(random_bytes(8));
$username = 'throttle_fixture_' . $suffix;
$password = 'Correct-test-password-' . bin2hex(random_bytes(8));
$wrongPassword = 'Wrong-test-password-' . bin2hex(random_bytes(8));
$usernameHash = authThrottleUsernameHash($username);
$ipNames = ['pair', 'independent', 'global', 'old', 'success'];
$ips = [];
foreach ($ipNames as $name) {
    $ips[$name] = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::1';
}
$fixturePairs = [];
foreach ($ips as $ip) {
    $fixturePairs[] = [$usernameHash, $ip];
}
$userId = 0;
$previousServerValues = [];
foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT', 'HTTP_X_REQUEST_ID'] as $serverKey) {
    $previousServerValues[$serverKey] = $_SERVER[$serverKey] ?? null;
}
$_SERVER['HTTP_USER_AGENT'] = 'isolated auth throttle integration test';

try {
    $createUser = $fixtureDb->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
         VALUES (:username, :display_name, \'\', :password_hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $createUser->execute([
        'username' => $username,
        'display_name' => 'Throttle fixture',
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $userId = (int) $fixtureDb->lastInsertId();
    authThrottleCheck($userId > 0, 'Could not create the synthetic throttle account.');

    $audit = new Audit($appDb);
    $auth = new Auth($appDb, $audit, new Rbac($appDb, $audit));

    authThrottleSeedAttempts($fixtureDb, $usernameHash, $ips['pair'], 0, 4);
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['pair'], $usernameHash) === 4,
        'The username/IP fixture must start at four recent failures.');

    authThrottleSetIp($ips['independent']);
    $independentLogin = $auth->login($username, $password);
    authThrottleCheck(
        isset($independentLogin['token']) && preg_match('/\A[a-f0-9]{64}\z/D', (string) $independentLogin['token']) === 1,
        'Four failures from another IP must not block a correct login.'
    );
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['pair'], $usernameHash) === 4,
        'A successful login from another IP must not change the original username/IP failure count.');

    authThrottleExpectStatus($auth, $username, $wrongPassword, $ips['pair'], 401, 'Fifth username/IP failure');
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['pair'], $usernameHash) === 5,
        'The fifth username/IP failure must be recorded before throttling starts.');
    authThrottleExpectBlockedWithoutWrites(
        $auth,
        $appDb,
        $username,
        $password,
        $ips['pair'],
        $userId,
        5,
        5,
        'Sixth username/IP request with correct password'
    );
    echo "ok - username/IP threshold is 4 failures, fifth returns 401, and sixth is write-free 429 even with the correct password.\n";
    echo "ok - another IP is not blocked by the original username/IP failures.\n";

    for ($i = 0; $i < 19; $i++) {
        $syntheticHash = authThrottleUsernameHash('throttle_other_' . $suffix . '_' . $i);
        $fixturePairs[] = [$syntheticHash, $ips['global']];
        authThrottleSeedAttempts($fixtureDb, $syntheticHash, $ips['global'], 0, 1);
    }
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['global']) === 19,
        'The cross-username IP fixture must start at nineteen recent failures.');
    authThrottleExpectStatus($auth, $username, $wrongPassword, $ips['global'], 401, 'Twentieth cross-username IP failure');
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['global']) === 20,
        'The twentieth IP failure must be recorded before throttling starts.');
    authThrottleExpectBlockedWithoutWrites(
        $auth,
        $appDb,
        $username,
        $password,
        $ips['global'],
        $userId,
        1,
        20,
        'Twenty-first IP request with correct password'
    );
    echo "ok - cross-username IP threshold is 19 failures, twentieth returns 401, and twenty-first is write-free 429.\n";

    authThrottleSeedAttempts($fixtureDb, $usernameHash, $ips['old'], 0, 6, true);
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['old'], $usernameHash) === 0,
        'Sixteen-minute-old failures must be outside the fifteen-minute window.');
    authThrottleExpectStatus($auth, $username, $wrongPassword, $ips['old'], 401, 'Expired old attempts');
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['old'], $usernameHash) === 1,
        'Only the new failure should count after old attempts expire.');
    echo "ok - failures older than fifteen minutes do not count toward either threshold.\n";

    authThrottleSeedAttempts($fixtureDb, $usernameHash, $ips['success'], 1, 20);
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['success'], $usernameHash) === 0,
        'Successful attempts must not count toward either threshold.');
    authThrottleExpectStatus($auth, $username, $wrongPassword, $ips['success'], 401, 'Succeeded attempts excluded');
    authThrottleCheck(authThrottleRecentFailures($appDb, $ips['success'], $usernameHash) === 1,
        'Only the new failed login should count when prior attempts succeeded.');
    echo "ok - succeeded=1 attempts do not count toward username/IP or IP-wide throttling.\n";

    echo "PASS Admin V2 login throttle boundary checks\n";
} finally {
    foreach ($previousServerValues as $serverKey => $value) {
        if ($value === null) {
            unset($_SERVER[$serverKey]);
        } else {
            $_SERVER[$serverKey] = $value;
        }
    }

    if ($userId > 0) {
        $cleanupDb = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $cleanupDb->beginTransaction();
        try {
            $deleteTokens = $cleanupDb->prepare('DELETE FROM ay_v2_tokens WHERE user_id = :user_id');
            $deleteTokens->execute(['user_id' => $userId]);

            $deleteAttempts = $cleanupDb->prepare(
                'DELETE FROM ay_v2_login_attempts WHERE username_hash = :username_hash AND ip_address = :ip'
            );
            foreach ($fixturePairs as [$fixtureHash, $fixtureIp]) {
                $deleteAttempts->execute(['username_hash' => $fixtureHash, 'ip' => $fixtureIp]);
            }

            $deleteUser = $cleanupDb->prepare('DELETE FROM ay_v2_users WHERE id = :user_id');
            $deleteUser->execute(['user_id' => $userId]);
            $cleanupDb->commit();
        } catch (Throwable $error) {
            if ($cleanupDb->inTransaction()) {
                $cleanupDb->rollBack();
            }
            throw $error;
        }
    }
    // Audit events intentionally remain append-only; only owned tokens, attempts, and user are cleaned up.
}
