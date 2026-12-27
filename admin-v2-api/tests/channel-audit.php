<?php
declare(strict_types=1);

use Shan\AdminV2\App;
use Shan\AdminV2\Audit;

require dirname(__DIR__) . '/src/HttpException.php';
require dirname(__DIR__) . '/src/Audit.php';
require dirname(__DIR__) . '/src/App.php';

function channelAuditIntegrationCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function channelAuditHttpRequest(string $method, string $uri, string $token, array $query = []): array
{
    $bootstrap = var_export(dirname(__DIR__) . '/public/index.php', true);
    $code = '$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';'
        . '$_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
        . '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export($token === '' ? '' : 'Bearer ' . $token, true) . ';'
        . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
        . '$_GET = ' . var_export($query, true) . ';'
        . 'require ' . $bootstrap . ';';
    $environment = [];
    foreach (['ADMIN_V2_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD', 'ADMIN_V2_TOKEN_TTL'] as $name) {
        $value = getenv($name);
        if (is_string($value)) {
            $environment[$name] = $value;
        }
    }
    foreach (['ADMIN_V2_LEGACY_DSN', 'ADMIN_V2_LEGACY_DB_USER', 'ADMIN_V2_LEGACY_DB_PASSWORD', 'ADMIN_V2_ARCHIVE_DSN', 'ADMIN_V2_ARCHIVE_DB_USER', 'ADMIN_V2_ARCHIVE_DB_PASSWORD'] as $name) {
        $environment[$name] = '';
    }
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated channel audit route test.');
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($body)) {
        throw new RuntimeException('Channel audit HTTP route process failed: ' . trim((string) $errors));
    }
    $response = json_decode($body, true);
    if (!is_array($response)) {
        throw new RuntimeException('Channel audit HTTP route returned invalid JSON: ' . $body);
    }
    return $response;
}

if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    throw new RuntimeException('Refusing channel audit writes without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.');
}
$dsn = getenv('ADMIN_V2_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4') {
    throw new RuntimeException('Refusing channel audit writes outside the isolated localhost:13306 test schema.');
}
$dbUser = getenv('ADMIN_V2_DB_USER') ?: '';
$dbPassword = getenv('ADMIN_V2_DB_PASSWORD') ?: '';
$db = new PDO($dsn, $dbUser, $dbPassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$setupDb = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$suffix = bin2hex(random_bytes(5));
$superName = 'channel_audit_super_' . $suffix;
$regularName = 'channel_audit_regular_' . $suffix;
$roleCode = 'channel_audit_regular_' . $suffix;
$superId = 0;
$regularId = 0;
$roleId = 0;
$superToken = bin2hex(random_bytes(32));
$regularToken = bin2hex(random_bytes(32));
$channelId = (string) (100 + (hexdec(substr($suffix, 0, 4)) % 899));
$bookId = (string) (900000000 + hexdec(substr($suffix, 0, 6)));
$chapterId = (string) (1900000000 + hexdec(substr($suffix, 0, 6)));
$authorRole = 'synthetic_author_' . $suffix;

try {
    $reflection = new ReflectionClass(App::class);
    $windowApp = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('db')->setValue($windowApp, $setupDb);
    try {
        foreach (['2027-05-31T12:34:56Z' => '2027-02-28 12:34:56', '2028-05-31T12:34:56Z' => '2028-02-29 12:34:56'] as $clock => $expectedMinimum) {
            $timestamp = (new DateTimeImmutable($clock))->format('U');
            $setupDb->exec('SET timestamp = ' . $timestamp);
            [$minimum, $maximum] = $reflection->getMethod('onlineWindow')->invoke($windowApp);
            channelAuditIntegrationCheck($minimum->format('Y-m-d H:i:s') === $expectedMinimum, 'Month-end online retention must match the SQL archive cutoff.');
            $bound = $reflection->getMethod('dateBound')->invoke($windowApp, '2000-01-01T00:00:00Z', $minimum, $minimum, $maximum);
            channelAuditIntegrationCheck($bound === $minimum, 'Explicit old time filters must use the same retention boundary.');
        }
    } finally {
        $setupDb->exec('SET timestamp = 0');
    }
    // The application account intentionally cannot mutate RBAC. Root is used
    // only for this hard-guarded synthetic fixture; audit events still use the
    // least-privilege application connection.
    $setupDb->exec("INSERT IGNORE INTO ay_v2_permissions (code, label, resource, action) VALUES ('audit.channel.read', '查询渠道接口审计摘要', 'audit.channel', 'read')");
    $superRoleId = (int) $setupDb->query("SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1")->fetchColumn();
    channelAuditIntegrationCheck($superRoleId > 0, 'The isolated schema must contain super_admin.');
    $role = $setupDb->prepare(
        'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
         VALUES (:code, :name, :description, \'self\', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $role->execute(['code' => $roleCode, 'name' => '渠道审计普通角色', 'description' => '']);
    $roleId = (int) $setupDb->lastInsertId();
    $grant = $setupDb->prepare('INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at) VALUES (:role_id, :permission, UTC_TIMESTAMP(6))');
    foreach (['audit.channel.read', 'audit.read', 'audit.archive.read', 'dashboard.read'] as $permission) {
        $grant->execute(['role_id' => $roleId, 'permission' => $permission]);
    }
    $user = $setupDb->prepare(
        'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
         VALUES (:username, :name, \'\', :hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $user->execute(['username' => $superName, 'name' => '渠道审计超级管理员', 'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $superId = (int) $setupDb->lastInsertId();
    $user->execute(['username' => $regularName, 'name' => '渠道审计普通管理员', 'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $regularId = (int) $setupDb->lastInsertId();
    $assign = $setupDb->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))');
    $assign->execute(['user_id' => $superId, 'role_id' => $superRoleId]);
    $assign->execute(['user_id' => $regularId, 'role_id' => $roleId]);
    $token = $setupDb->prepare('INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at) VALUES (:user_id, :hash, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR))');
    $token->execute(['user_id' => $superId, 'hash' => hash('sha256', $superToken)]);
    $token->execute(['user_id' => $regularId, 'hash' => hash('sha256', $regularToken)]);

    $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
    $_SERVER['HTTP_USER_AGENT'] = 'channel-audit-test-private-agent';
    $_SERVER['HTTP_X_REQUEST_ID'] = bin2hex(random_bytes(16));
    $audit = new Audit($db);
    $audit->append([
        'actor_type' => 'channel', 'actor_id' => $channelId, 'actor_label' => '渠道#' . $channelId, 'actor_roles' => ['channel'],
        'action' => 'channel.api.request', 'object_type' => 'channel_api', 'object_id' => 'api/book.php', 'object_label' => 'api/book.php',
        'source' => 'channel_api', 'result' => 'success', 'description' => 'synthetic channel success', 'book_id' => $bookId,
        'detail' => ['channel_id' => $channelId, 'channel_verified' => true, 'item_count' => 1, 'item_ids' => [$bookId], 'http_status' => 200, 'content_type' => 'application/json', 'app_code' => '200', 'response_kind' => 'success', 'response_shape' => 'object', 'bytes' => 123, 'digest' => str_repeat('a', 64), 'digest_algorithm' => 'hmac-sha256', 'duration_ms' => 12],
    ]);
    $audit->append([
        'actor_type' => 'channel', 'actor_id' => $channelId, 'actor_label' => '渠道#' . $channelId, 'actor_roles' => ['channel'],
        'action' => 'channel.api.request', 'object_type' => 'channel_api', 'object_id' => 'api/hy/getBookList.php', 'object_label' => 'api/hy/getBookList.php',
        'source' => 'channel_api', 'result' => 'failed', 'description' => 'synthetic channel failure',
        'detail' => ['channel_id' => $channelId, 'channel_verified' => false, 'http_status' => 500, 'content_type' => 'application/json', 'app_code' => '500', 'response_kind' => 'error', 'response_shape' => 'empty', 'bytes' => 30, 'digest' => str_repeat('b', 64), 'digest_algorithm' => 'sha256', 'duration_ms' => 4],
    ]);
    for ($markers = 1; $markers < 7; $markers++) {
        $audit->append([
            'actor_type' => 'channel_claim', 'actor_id' => $channelId, 'actor_label' => '合成不完整渠道事件', 'actor_roles' => [],
            'action' => ($markers & 1) !== 0 ? 'channel.api.request' : 'synthetic.partial_channel',
            'source' => ($markers & 2) !== 0 ? 'channel_api' : 'admin_v2',
            'object_type' => ($markers & 4) !== 0 ? 'channel_api' : 'book',
            'object_id' => 'api/book.php', 'book_id' => $bookId, 'result' => 'success',
            'description' => 'synthetic partial channel markers', 'detail' => ['response_kind' => 'success'],
        ]);
    }
    $audit->append([
        'actor_type' => 'admin', 'actor_id' => 'synthetic', 'actor_label' => 'unrelated event', 'actor_roles' => [],
        'action' => 'book.updated', 'object_type' => 'book', 'object_id' => 'not-channel', 'source' => 'admin_v2', 'result' => 'success',
        'description' => 'must not leak into channel endpoint', 'detail' => ['response_kind' => 'success'],
    ]);
    $audit->append([
        'actor_type' => 'author', 'actor_id' => 'synthetic', 'actor_label' => '合成作者', 'actor_roles' => [$authorRole],
        'action' => 'author.chapter.update', 'object_type' => 'chapter', 'object_id' => $chapterId,
        'object_label' => '合成章节', 'book_id' => $bookId, 'source' => 'legacy_app', 'result' => 'failed',
        'description' => '合成章节更新失败。',
    ]);

    $unauthorized = channelAuditHttpRequest('GET', '/api/v2/admin/channel-audit', '', ['current' => 1, 'size' => 20]);
    channelAuditIntegrationCheck((int) ($unauthorized['code'] ?? 0) === 401, 'Unauthenticated channel audit access must be rejected.');
    foreach ([
        ['DELETE', '/api/v2/admin/audit'],
        ['DELETE', '/api/v2/admin/audit/1'],
        ['POST', '/api/v2/admin/audit/clear'],
        ['PUT', '/api/v2/admin/channel-audit'],
        ['DELETE', '/api/v2/admin/archives/1'],
    ] as [$method, $route]) {
        $mutation = channelAuditHttpRequest($method, $route, $superToken);
        channelAuditIntegrationCheck(($mutation['code'] ?? 0) === 404, 'Audit editing and clearing endpoints must remain unavailable even to super-admins.');
    }
    foreach ([
        'UPDATE ay_v2_audit_events SET description = description WHERE id = 0',
        'DELETE FROM ay_v2_audit_events WHERE id = 0',
    ] as $statement) {
        $denied = false;
        try {
            $db->exec($statement);
        } catch (PDOException $error) {
            $denied = (int) ($error->errorInfo[1] ?? 0) === 1142;
        }
        channelAuditIntegrationCheck($denied, 'The application database identity must have append-only event privileges.');
    }
    $regular = channelAuditHttpRequest('GET', '/api/v2/admin/channel-audit', $regularToken, ['current' => 1, 'size' => 20]);
    channelAuditIntegrationCheck((int) ($regular['code'] ?? 0) === 403, 'Non-super-admin channel audit access must be rejected even with the permission code.');
    $regularAudit = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, ['action' => 'channel.api.request']);
    channelAuditIntegrationCheck(($regularAudit['code'] ?? 0) === 200 && ($regularAudit['data']['total'] ?? -1) === 0, 'The general audit query must also enforce channel privacy for ordinary roles.');
    $partialAudit = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, ['actor' => $channelId, 'book' => $bookId]);
    channelAuditIntegrationCheck(($partialAudit['code'] ?? 0) === 200 && ($partialAudit['data']['total'] ?? -1) === 0, 'Every partial channel-marker combination must remain hidden from ordinary audit readers.');
    $superAudit = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $superToken, ['actor' => $channelId, 'book' => $bookId]);
    channelAuditIntegrationCheck(($superAudit['code'] ?? 0) === 200 && ($superAudit['data']['total'] ?? -1) === 7, 'The super-admin audit view must retain complete and partial channel events.');
    $classMismatch = (int) $setupDb->query(
        "SELECT COUNT(*) FROM ay_v2_audit_events
         WHERE (channel_class = 0) <> (action <> 'channel.api.request' AND source <> 'channel_api' AND object_type <> 'channel_api')
            OR (channel_class = 1) <> (action = 'channel.api.request' AND source = 'channel_api' AND object_type = 'channel_api')"
    )->fetchColumn();
    channelAuditIntegrationCheck($classMismatch === 0, 'Generated channel classes must preserve both original SQL predicates.');
    $kindExpression = $setupDb->query(
        "SELECT GENERATION_EXPRESSION FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND COLUMN_NAME = 'channel_response_kind'"
    )->fetchColumn();
    channelAuditIntegrationCheck(is_string($kindExpression) && $kindExpression !== '', 'The response-kind query index must be installed.');
    // MySQL escapes literal quotes in information_schema expression metadata.
    $kindExpression = str_replace("\\'", "'", $kindExpression);
    $setupDb->exec(
        'CREATE TEMPORARY TABLE channel_kind_fixture (
            action VARCHAR(100) NOT NULL, source VARCHAR(32) NOT NULL, object_type VARCHAR(64) NOT NULL,
            detail_json LONGTEXT NOT NULL,
            channel_response_kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin GENERATED ALWAYS AS (' . $kindExpression . ') VIRTUAL
        ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $kindFixture = $setupDb->prepare(
        "INSERT INTO channel_kind_fixture (action, source, object_type, detail_json)
         VALUES ('channel.api.request', 'channel_api', 'channel_api', :detail)"
    );
    foreach (['success', 'success ', 'success  ', ' success', "success\t", 'SUCCESS', 'empty', 'error', 'non_json', 'unknown'] as $kindValue) {
        $kindFixture->execute(['detail' => json_encode(['response_kind' => $kindValue], JSON_THROW_ON_ERROR)]);
    }
    $kindFixture->execute(['detail' => 'not-json']);
    $kindMismatch = (int) $setupDb->query(
        "SELECT COUNT(*) FROM channel_kind_fixture
         WHERE NOT (
            channel_response_kind <=> CASE
                WHEN CAST(RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE 'null' END, '$.response_kind'))) AS BINARY) IN
                    (CAST('success' AS BINARY), CAST('empty' AS BINARY), CAST('error' AS BINARY), CAST('non_json' AS BINARY), CAST('unknown' AS BINARY))
                THEN RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE 'null' END, '$.response_kind')))
                ELSE NULL END
         )"
    )->fetchColumn();
    channelAuditIntegrationCheck($kindMismatch === 0, 'Indexed response kinds must safely preserve valid JSON values and reject malformed legacy JSON.');
    $successKinds = (int) $setupDb->query("SELECT COUNT(*) FROM channel_kind_fixture WHERE channel_response_kind = 'success'")->fetchColumn();
    channelAuditIntegrationCheck($successKinds === 3, 'Response-kind indexing must preserve trailing spaces while rejecting leading spaces, tabs and uppercase values.');
    $regularArchive = channelAuditHttpRequest('GET', '/api/v2/admin/archives/1/download', $regularToken);
    channelAuditIntegrationCheck(($regularArchive['code'] ?? 0) === 403, 'An ordinary role must not bypass channel privacy through a complete archive download.');
    $archiveMetadata = channelAuditHttpRequest('GET', '/api/v2/admin/archives', $regularToken);
    channelAuditIntegrationCheck(($archiveMetadata['code'] ?? 0) === 200 && is_array($archiveMetadata['data'] ?? null) && count($archiveMetadata['data']) <= 100, 'The archive metadata view must remain bounded and available to its read permission.');
    $private = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, ['chapter' => $chapterId]);
    channelAuditIntegrationCheck(($private['data']['total'] ?? -1) === 0, 'audit.read alone does not grant access to unrelated records.');
    $grant->execute(['role_id' => $roleId, 'permission' => 'audit.site.read']);
    $noChannel = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, ['actor' => $channelId, 'book' => $bookId]);
    channelAuditIntegrationCheck(($noChannel['data']['total'] ?? -1) === 0, 'Site metadata excludes complete and partial channel captures.');
    $generic = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, [
        'role' => $authorRole, 'chapter' => $chapterId, 'book' => $bookId, 'source' => 'legacy_app', 'result' => 'failed',
    ]);
    channelAuditIntegrationCheck(($generic['data']['total'] ?? 0) === 1 && ($generic['data']['records'][0]['object_id'] ?? '') === $chapterId, 'General audit filters must match the historical role, chapter, source and failed result.');
    channelAuditIntegrationCheck(!array_intersect(['user_agent','ip_address','description','before_json','after_json','detail_json'],
        array_keys($generic['data']['records'][0])), 'Ordinary audit metadata must not expose raw details, address or snapshots.');
    foreach ([['q' => ['invalid']], ['chapter' => '-1'], ['role' => str_repeat('x', 65)]] as $invalid) {
        $rejected = channelAuditHttpRequest('GET', '/api/v2/admin/audit', $regularToken, $invalid);
        channelAuditIntegrationCheck(($rejected['code'] ?? 0) === 422, 'Invalid general audit filters must return validation errors.');
    }
    $expectedToday = (int) $setupDb->query("SELECT COUNT(*) FROM ay_v2_audit_events WHERE occurred_at >= DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR) - INTERVAL 8 HOUR AND action <> 'channel.api.request' AND source <> 'channel_api' AND object_type <> 'channel_api'")->fetchColumn();
    $dashboard = channelAuditHttpRequest('GET', '/api/v2/admin/dashboard', $regularToken);
    channelAuditIntegrationCheck(($dashboard['data']['auditsToday'] ?? -1) === $expectedToday, 'Ordinary dashboard totals must apply the same channel privacy boundary as audit rows.');
    $earliestOnline = (string) $setupDb->query('SELECT DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MONTH)')->fetchColumn();
    $response = channelAuditHttpRequest('GET', '/api/v2/admin/channel-audit', $superToken, [
        'current' => 1, 'size' => 20, 'endpoint' => 'api/book.php', 'channel' => $channelId, 'kind' => 'success',
        'ip' => '203.0.113.77', 'book' => $bookId, 'q' => '203.0.113', 'from' => '2000-01-01T00:00:00Z',
    ]);
    channelAuditIntegrationCheck((int) ($response['code'] ?? 0) === 200, 'Super-admin channel audit query must succeed.');
    $data = $response['data'] ?? [];
    channelAuditIntegrationCheck((int) ($data['total'] ?? 0) === 1 && count($data['records'] ?? []) === 1, 'Channel audit filters must isolate the requested endpoint, channel and response kind.');
    $record = $data['records'][0] ?? [];
    channelAuditIntegrationCheck(($record['endpoint'] ?? '') === 'api/book.php' && ($record['channel_id'] ?? '') === $channelId, 'Channel projection must return fixed endpoint and channel ID.');
    channelAuditIntegrationCheck(($record['ip_address'] ?? '') === '203.0.113.77', 'Channel projection must retain the validated source IP.');
    channelAuditIntegrationCheck(($record['channel_verified'] ?? false) === true && ($record['book_id'] ?? '') === $bookId, 'Channel projection must include observed verification and book linkage.');
    channelAuditIntegrationCheck(($record['item_count'] ?? null) === 1 && ($record['item_ids'] ?? []) === [$bookId], 'Channel projection must include the bounded returned-object summary.');
    channelAuditIntegrationCheck(!array_key_exists('user_agent', $record) && !array_key_exists('detail_json', $record) && !array_key_exists('before_json', $record), 'Channel projection must not expose user agents or raw snapshots.');
    channelAuditIntegrationCheck(($data['from'] ?? '') !== '2000-01-01T00:00:00.000000Z', 'Channel query must clamp the online window to three months.');
    $actualFrom = new DateTimeImmutable((string) $data['from']);
    $minimumFrom = new DateTimeImmutable($earliestOnline, new DateTimeZone('UTC'));
    channelAuditIntegrationCheck(abs((float) $actualFrom->format('U.u') - (float) $minimumFrom->format('U.u')) < 10, 'Online queries must use the same calendar-month boundary as SQL archival.');
    channelAuditIntegrationCheck(($data['summary']['total'] ?? 0) === 1 && ($data['summary']['success'] ?? 0) === 1, 'Summary must use the same filters as rows.');
    $empty = channelAuditHttpRequest('GET', '/api/v2/admin/channel-audit', $superToken, ['channel' => $channelId, 'ip' => '192.0.2.99']);
    channelAuditIntegrationCheck(($empty['data']['total'] ?? -1) === 0 && ($empty['data']['summary']['total'] ?? -1) === 0, 'An unmatched IP must yield matching empty rows and totals.');
    foreach ([['ip' => 'invalid-ip'], ['book' => '-1'], ['endpoint' => '../private'], ['kind' => 'private'], ['channel' => ['2']]] as $invalid) {
        $rejected = channelAuditHttpRequest('GET', '/api/v2/admin/channel-audit', $superToken, $invalid);
        channelAuditIntegrationCheck(($rejected['code'] ?? 0) === 422, 'Invalid channel filters must be rejected with a validation response.');
    }
    $menus = channelAuditHttpRequest('GET', '/api/v2/admin/menus', $superToken);
    channelAuditIntegrationCheck(in_array('/admin/channel-audit', array_column($menus['data'] ?? [], 'path'), true), 'Super-admin menus must expose the channel audit view.');
    channelAuditIntegrationCheck(in_array('/admin/archives', array_column($menus['data'] ?? [], 'path'), true), 'An authorized menu must expose the archive status view.');
    echo "PASS channel audit isolated authorization, projection, filters, and summary checks\n";
} finally {
    $cleanup = new PDO($dsn, 'root', getenv('MYSQL_ROOT_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $cleanup->beginTransaction();
    try {
        if ($superId > 0 || $regularId > 0) {
            $ids = array_values(array_filter([$superId, $regularId]));
            $holders = implode(',', array_fill(0, count($ids), '?'));
            $statement = $cleanup->prepare('DELETE FROM ay_v2_tokens WHERE user_id IN (' . $holders . ')');
            $statement->execute($ids);
            $statement = $cleanup->prepare('DELETE FROM ay_v2_user_roles WHERE user_id IN (' . $holders . ')');
            $statement->execute($ids);
            $statement = $cleanup->prepare('DELETE FROM ay_v2_users WHERE id IN (' . $holders . ')');
            $statement->execute($ids);
        }
        if ($roleId > 0) {
            $statement = $cleanup->prepare('DELETE FROM ay_v2_role_permissions WHERE role_id = :id');
            $statement->execute(['id' => $roleId]);
            $statement = $cleanup->prepare('DELETE FROM ay_v2_roles WHERE id = :id');
            $statement->execute(['id' => $roleId]);
        }
        $cleanup->commit();
    } catch (Throwable $error) {
        if ($cleanup->inTransaction()) {
            $cleanup->rollBack();
        }
        throw $error;
    }
}
