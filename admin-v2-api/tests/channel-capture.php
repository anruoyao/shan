<?php
declare(strict_types=1);

use Shan\AdminV2\Archive;

require dirname(__DIR__) . '/src/Archive.php';

function channelCaptureIntegrationCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function channelCaptureRunChild(string $code, array $environment): array
{
    channelCaptureIntegrationCheck(
        array_keys($environment) === [
            'ADMIN_V2_AUDIT_DSN', 'ADMIN_V2_AUDIT_DB_USER', 'ADMIN_V2_AUDIT_DB_PASSWORD', 'CHANNEL_AUDIT_HMAC_KEY',
        ],
        'Capture child environment must contain only isolated audit settings.'
    );
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $environment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch isolated ChannelAudit capture child.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if (!is_string($output) || !is_string($errors)) {
        throw new RuntimeException('Could not collect isolated ChannelAudit child output.');
    }
    return ['exit_code' => $exitCode, 'output' => $output, 'errors' => $errors];
}

function channelCaptureChildPreamble(string $helper, string $route, string $peer, int $httpStatus, array $get = [], array $post = [], string $fixedChannel = ''): string
{
    $code = 'if (getenv("ADMIN_V2_DSN") !== false || getenv("ADMIN_V2_DB_USER") !== false || getenv("ADMIN_V2_DB_PASSWORD") !== false || getenv("ADMIN_V2_LEGACY_DSN") !== false || getenv("ADMIN_V2_LEGACY_DB_USER") !== false || getenv("ADMIN_V2_LEGACY_DB_PASSWORD") !== false) { fwrite(STDERR, "unexpected inherited DB environment"); exit(91); }';
    $code .= '$_SERVER["REMOTE_ADDR"] = ' . var_export($peer, true) . ';';
    $code .= '$_SERVER["HTTP_X_FORWARDED_FOR"] = "192.0.2.44, 10.0.0.3";';
    $code .= '$_SERVER["HTTP_CLIENT_IP"] = "203.0.113.199";';
    $code .= '$_SERVER["HTTP_USER_AGENT"] = "synthetic-private-user-agent";';
    $code .= '$_SERVER["HTTP_X_REQUEST_ID"] = "synthetic_request_id_123456";';
    $code .= '$_GET = ' . var_export($get, true) . ';';
    $code .= '$_POST = ' . var_export($post, true) . ';';
    $code .= 'header("Content-Type: application/json; charset=utf-8");';
    $code .= 'http_response_code(' . $httpStatus . ');';
    $code .= 'require ' . var_export($helper, true) . ';';
    $code .= 'ChannelAudit::begin(' . var_export($route, true) . ', ' . var_export($fixedChannel, true) . ');';
    return $code;
}

function channelCaptureEvent(PDO $db, int $afterId, string $route, string $peer): array
{
    $query = $db->prepare(
        'SELECT * FROM ay_v2_audit_events
         WHERE id > :after_id AND object_id = :route AND ip_address = :peer
         ORDER BY id ASC'
    );
    $query->execute(['after_id' => $afterId, 'route' => $route, 'peer' => $peer]);
    return $query->fetchAll();
}

function channelCaptureMaxId(PDO $db): int
{
    return (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
}

function channelCaptureVerifyEvent(array $rows, string $route, string $peer, string $response, string $digestAlgorithm, string $digest, string $appCode, string $kind, string $shape, string $result, string $channelId, bool $verified, ?int $itemCount = null, array $itemIds = [], string $bookId = '', string $expectedActor = 'channel_claim'): array
{
    channelCaptureIntegrationCheck(count($rows) === 1, 'A successful capture child must append exactly one matching audit row.');
    $row = $rows[0];
    channelCaptureIntegrationCheck((string) $row['object_id'] === $route && (string) $row['object_type'] === 'channel_api', 'Audit row must use the fixed route as the channel endpoint.');
    channelCaptureIntegrationCheck((string) $row['ip_address'] === $peer, 'Audit row must retain only the validated REMOTE_ADDR peer.');
    channelCaptureIntegrationCheck((string) $row['user_agent'] === '', 'Audit row must not retain the user agent.');
    channelCaptureIntegrationCheck((string) $row['request_id'] !== 'synthetic_request_id_123456', 'Audit row must not retain the inbound request ID.');
    channelCaptureIntegrationCheck((string) $row['actor_type'] === $expectedActor, 'Audit actor type must follow channel verification state.');
    channelCaptureIntegrationCheck((string) $row['actor_id'] === $channelId, 'Audit actor ID must match the resolved or unverified channel summary.');
    channelCaptureIntegrationCheck((string) $row['result'] === $result, 'Audit result must match the HTTP and application envelope.');
    channelCaptureIntegrationCheck((string) $row['book_id'] === $bookId, 'Audit row must retain only the numeric book identifier when present.');

    $detailJson = (string) $row['detail_json'];
    $detail = json_decode($detailJson, true, 64, JSON_THROW_ON_ERROR);
    channelCaptureIntegrationCheck(is_array($detail), 'Audit response detail must be JSON.');
    channelCaptureIntegrationCheck(($detail['channel_id'] ?? null) === $channelId, 'Summary must include the channel ID.');
    channelCaptureIntegrationCheck(($detail['channel_verified'] ?? null) === $verified, 'Summary must include the channel verification state.');
    channelCaptureIntegrationCheck(($detail['app_code'] ?? null) === $appCode, 'Summary must extract the expected application envelope code.');
    channelCaptureIntegrationCheck(($detail['response_kind'] ?? null) === $kind, 'Summary must classify the response envelope.');
    channelCaptureIntegrationCheck(($detail['response_shape'] ?? null) === $shape, 'Summary must classify the response content shape.');
    channelCaptureIntegrationCheck(($detail['bytes'] ?? null) === strlen($response), 'Summary byte count must cover the exact emitted response.');
    channelCaptureIntegrationCheck(($detail['digest_algorithm'] ?? null) === $digestAlgorithm, 'Summary must identify the configured digest algorithm.');
    channelCaptureIntegrationCheck(($detail['digest'] ?? null) === $digest, 'Summary digest must match the exact emitted response bytes.');
    channelCaptureIntegrationCheck(($detail['item_count'] ?? null) === $itemCount, 'Summary returned-object count must match the callback count.');
    channelCaptureIntegrationCheck(($detail['item_ids'] ?? null) === $itemIds, 'Summary returned-object IDs must be numeric and capped at 50.');
    channelCaptureIntegrationCheck(!str_contains($detailJson, 'synthetic-private-user-agent') && !str_contains($detailJson, 'synthetic_request_id_123456'), 'Response detail must not retain user agent or request ID.');
    channelCaptureIntegrationCheck(!str_contains($detailJson, 'synthetic-signature-secret') && !str_contains($detailJson, 'query-secret-value') && !str_contains($detailJson, 'raw-response-secret-marker'), 'Response detail must not retain sign, query values, or response content.');
    channelCaptureIntegrationCheck((int) ($detail['duration_ms'] ?? -1) >= 0, 'Summary duration must be a non-negative integer.');
    return $row;
}

$expectedDsn = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
    throw new RuntimeException('Refusing ChannelAudit integration writes without the isolated-test guard.');
}
if (getenv('ADMIN_V2_DSN') !== $expectedDsn || getenv('ADMIN_V2_AUDIT_DSN') !== $expectedDsn) {
    throw new RuntimeException('Refusing ChannelAudit integration writes outside the isolated localhost test schema.');
}

$adminUser = getenv('ADMIN_V2_DB_USER');
$adminPassword = getenv('ADMIN_V2_DB_PASSWORD');
$auditUser = getenv('ADMIN_V2_AUDIT_DB_USER');
$auditPassword = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
if (!is_string($adminUser) || $adminUser === '' || !is_string($adminPassword)
    || $auditUser !== 'shan_legacy_audit' || !is_string($auditPassword)) {
    throw new RuntimeException('Isolated database credentials are missing or the audit writer is not least-privileged.');
}

$db = new PDO($expectedDsn, $adminUser, $adminPassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$helper = dirname(__DIR__, 2) . '/include/channel-audit.php';
$writerEnvironment = [
    'ADMIN_V2_AUDIT_DSN' => $expectedDsn,
    'ADMIN_V2_AUDIT_DB_USER' => $auditUser,
    'ADMIN_V2_AUDIT_DB_PASSWORD' => $auditPassword,
    'CHANNEL_AUDIT_HMAC_KEY' => '',
];
$initialMaxId = channelCaptureMaxId($db);
$testRows = [];

// Exercise a cleared prelude, a previously flushed prefix, a nested buffer,
// 256 KiB of streaming content, and output appended from a shutdown callback.
$largePeer = '198.51.100.' . (string) random_int(1, 254);
$largePrefix = '{"code": 200,"content": {"bookId": 7001,"chapterContent": "';
$largeBody = 'raw-response-secret-marker' . str_repeat('Z', 256 * 1024 - strlen('raw-response-secret-marker'));
$largeSuffix = '"},"msg": "success"}';
$largeResponse = $largePrefix . $largeBody . $largeSuffix;
$largeHmacKey = 'synthetic-channel-capture-hmac-key';
$largeProgram = channelCaptureChildPreamble($helper, 'api/book.php', $largePeer, 200, ['uid' => '2'], [], '');
$largeProgram .= 'ChannelAudit::resolvedChannel("2");';
$largeProgram .= 'for ($i = 1; $i <= 55; ++$i) { ChannelAudit::returnedItem(10000 + $i, 7001); }';
$largeProgram .= 'echo "raw-response-secret-marker-to-clear"; ob_clean();';
$largeProgram .= 'echo ' . var_export($largePrefix, true) . '; ob_flush();';
$largeProgram .= 'ob_start(); echo "raw-response-secret-marker" . str_repeat("Z", 256 * 1024 - strlen("raw-response-secret-marker")); ob_end_flush();';
$largeProgram .= 'register_shutdown_function(static function (): void { echo ' . var_export($largeSuffix, true) . '; });';
$largeEnvironment = $writerEnvironment;
$largeEnvironment['CHANNEL_AUDIT_HMAC_KEY'] = $largeHmacKey;
$before = channelCaptureMaxId($db);
$largeRun = channelCaptureRunChild($largeProgram, $largeEnvironment);
channelCaptureIntegrationCheck($largeRun['exit_code'] === 0, 'Large ChannelAudit child must exit successfully.');
channelCaptureIntegrationCheck($largeRun['output'] === $largeResponse, 'Capture must pass through the large response byte-for-byte, including cleared, flushed, nested, and shutdown output behavior.');
$largeDigest = hash_hmac('sha256', $largeResponse, $largeHmacKey);
$largeIds = array_map(static fn (int $id): string => (string) (10000 + $id), range(1, 50));
$rows = channelCaptureEvent($db, $before, 'api/book.php', $largePeer);
$testRows[] = channelCaptureVerifyEvent($rows, 'api/book.php', $largePeer, $largeResponse, 'hmac-sha256', $largeDigest, '200', 'success', 'object', 'success', '2', true, 55, $largeIds, '7001', 'channel');

// Both legacy error codes use an empty content field while retaining HTTP 200.
foreach ([302, 303] as $appCode) {
    $peer = '198.51.100.' . (string) random_int(1, 254);
    $response = '{"code": ' . $appCode . ',"content": "","msg": "synthetic error"}';
    $program = channelCaptureChildPreamble($helper, 'api/book.php', $peer, 200, ['uid' => '2', 'sign' => 'synthetic-signature-secret', 'unused' => 'query-secret-value'], [], '');
    $program .= 'echo ' . var_export($response, true) . ';';
    $before = channelCaptureMaxId($db);
    $run = channelCaptureRunChild($program, $writerEnvironment);
    channelCaptureIntegrationCheck($run['exit_code'] === 0 && $run['output'] === $response, 'Legacy error envelope must pass through unchanged.');
    $testRows[] = channelCaptureVerifyEvent(
        channelCaptureEvent($db, $before, 'api/book.php', $peer), 'api/book.php', $peer, $response,
        'sha256', hash('sha256', $response), (string) $appCode, 'error', 'empty', 'failed', '2', false,
        null, [], '', 'channel_claim'
    );
}

// HY responses use data/code=1, a fixed channel, and the same IP privacy rule.
$hyPeer = '2001:db8:' . dechex(random_int(1, 65535)) . '::' . dechex(random_int(1, 65535));
$hyResponse = '{"code": 1,"data": {"bookId": 7001},"msg": "success"}';
$hyProgram = channelCaptureChildPreamble($helper, 'api/hy/getBookInfo.php', $hyPeer, 200, ['uid' => '5'], ['uid' => '4'], '1');
$hyProgram .= 'ChannelAudit::resolvedChannel("1"); ChannelAudit::returnedItem(7001, 7001); echo ' . var_export($hyResponse, true) . ';';
$before = channelCaptureMaxId($db);
$hyRun = channelCaptureRunChild($hyProgram, $writerEnvironment);
channelCaptureIntegrationCheck($hyRun['exit_code'] === 0 && $hyRun['output'] === $hyResponse, 'HY fixed-channel success response must pass through unchanged.');
$testRows[] = channelCaptureVerifyEvent(
    channelCaptureEvent($db, $before, 'api/hy/getBookInfo.php', $hyPeer), 'api/hy/getBookInfo.php', $hyPeer, $hyResponse,
    'sha256', hash('sha256', $hyResponse), '1', 'success', 'object', 'success', '1', true,
    1, ['7001'], '7001', 'channel'
);

// A numeric but invalid POST uid must take precedence over a valid GET uid.
$precedencePeer = '203.0.113.' . (string) random_int(1, 254);
$precedenceResponse = '{"code": 302,"content": "","msg": "synthetic parameter error"}';
$precedenceProgram = channelCaptureChildPreamble($helper, 'api/list.php', $precedencePeer, 200, ['uid' => '2'], ['uid' => '999'], '');
$precedenceProgram .= 'echo ' . var_export($precedenceResponse, true) . ';';
$before = channelCaptureMaxId($db);
$precedenceRun = channelCaptureRunChild($precedenceProgram, $writerEnvironment);
channelCaptureIntegrationCheck($precedenceRun['exit_code'] === 0 && $precedenceRun['output'] === $precedenceResponse, 'Invalid POST uid precedence response must pass through unchanged.');
$testRows[] = channelCaptureVerifyEvent(
    channelCaptureEvent($db, $before, 'api/list.php', $precedencePeer), 'api/list.php', $precedencePeer, $precedenceResponse,
    'sha256', hash('sha256', $precedenceResponse), '302', 'error', 'empty', 'failed', '', false,
    null, [], '', 'channel_claim'
);

// HY application code 500 with an empty data field must be classified as error.
$hyErrorPeer = '2001:db8:' . dechex(random_int(1, 65535)) . '::' . dechex(random_int(1, 65535));
$hyErrorResponse = '{"code": 500,"data": "","msg": "synthetic error"}';
$hyErrorProgram = channelCaptureChildPreamble($helper, 'api/hy/getBookList.php', $hyErrorPeer, 500, [], [], '1');
$hyErrorProgram .= 'echo ' . var_export($hyErrorResponse, true) . ';';
$before = channelCaptureMaxId($db);
$hyErrorRun = channelCaptureRunChild($hyErrorProgram, $writerEnvironment);
channelCaptureIntegrationCheck($hyErrorRun['exit_code'] === 0 && $hyErrorRun['output'] === $hyErrorResponse, 'HY 500 error response must pass through unchanged.');
$testRows[] = channelCaptureVerifyEvent(
    channelCaptureEvent($db, $before, 'api/hy/getBookList.php', $hyErrorPeer), 'api/hy/getBookList.php', $hyErrorPeer, $hyErrorResponse,
    'sha256', hash('sha256', $hyErrorResponse), '500', 'error', 'empty', 'failed', '1', false,
    null, [], '', 'channel_claim'
);

// A missing object after authentication remains attributed to the accepted channel.
$acceptedErrorPeer = '192.0.2.' . (string) random_int(1, 254);
$acceptedErrorProgram = channelCaptureChildPreamble($helper, 'api/hy/getBookInfo.php', $acceptedErrorPeer, 200, [], [], '1');
$acceptedErrorProgram .= 'ChannelAudit::resolvedChannel("1"); echo ' . var_export($hyErrorResponse, true) . ';';
$before = channelCaptureMaxId($db);
$acceptedErrorRun = channelCaptureRunChild($acceptedErrorProgram, $writerEnvironment);
channelCaptureIntegrationCheck($acceptedErrorRun['exit_code'] === 0 && $acceptedErrorRun['output'] === $hyErrorResponse, 'An authenticated business error must preserve the original response.');
$testRows[] = channelCaptureVerifyEvent(
    channelCaptureEvent($db, $before, 'api/hy/getBookInfo.php', $acceptedErrorPeer), 'api/hy/getBookInfo.php', $acceptedErrorPeer, $hyErrorResponse,
    'sha256', hash('sha256', $hyErrorResponse), '500', 'error', 'empty', 'failed', '1', true,
    null, [], '', 'channel'
);

// Synthetic captures must participate in the same archive and digest checks as legacy events.
$zyChapter = 'api/zy/books/:book_id/chapters/:chapter_id';
foreach ([
    ['api/hy/getBookList.php', '{"code":1,"data":{"books":[]}}', '1', true, '1', 'empty', 'object', 'empty_catalog'],
    ['api/hy/getChapterList.php', '{"code":1,"data":{"volumes":[]}}', '1', true, '1', 'empty', 'object', 'empty_chapters'],
    ['api/zy/books', '[]', '6', true, '', 'empty', 'array', 'empty_catalog'],
    ['api/zy/books/:book_id/chapters', '[]', '6', true, '', 'empty', 'array', 'empty_chapters'],
    [$zyChapter, '{"id":7101,"content":"raw-response-secret-marker"}', '6', true, '', 'success', 'object', ''],
    [$zyChapter, '{"error_code":1002,"error":"raw-response-secret-marker"}', '6', false, '1002', 'error', 'object', 'authentication_failed'],
    ['api/zy/books/:id', '{"data":"","errno":2003,"errmsg":"raw-response-secret-marker"}', '6', true, '2003', 'error', 'empty', 'book_unavailable'],
] as [$route, $body, $channel, $verified, $appCode, $kind, $shape, $reason]) {
    $peer = '192.0.2.' . (string) random_int(1, 254);
    $program = channelCaptureChildPreamble($helper, $route, $peer, 200,
        ['uid' => '5', 'sign' => 'synthetic-signature-secret', 'unused' => 'query-secret-value'], [], $channel);
    if ($verified) {
        $program .= 'ChannelAudit::resolvedChannel(' . var_export($channel, true) . ');';
    }
    if ($kind === 'success') {
        $program .= 'ChannelAudit::returnedItem(7101, 7001);';
    }
    $program .= 'ChannelAudit::reason(' . var_export($reason ?: 'query-secret-value', true) . ');';
    $program .= 'echo ' . var_export($body, true) . ';';
    $before = channelCaptureMaxId($db);
    $run = channelCaptureRunChild($program, $writerEnvironment);
    channelCaptureIntegrationCheck($run['exit_code'] === 0 && $run['output'] === $body, 'Partner output must be byte-transparent: ' . $route);
    $row = channelCaptureVerifyEvent(
        channelCaptureEvent($db, $before, $route, $peer), $route, $peer, $body, 'sha256', hash('sha256', $body),
        $appCode, $kind, $shape, $kind === 'error' ? 'failed' : 'success', $channel, $verified,
        match ($kind) { 'empty' => 0, 'success' => 1, default => null },
        $kind === 'success' ? ['7101'] : [], $kind === 'success' ? '7001' : '', $verified ? 'channel' : 'channel_claim'
    );
    $detail = json_decode($row['detail_json'], true, 64, JSON_THROW_ON_ERROR);
    channelCaptureIntegrationCheck(($detail['reason'] ?? '') === $reason, 'Captured reasons must remain allowlisted: ' . $route);
    $testRows[] = $row;
}

// Audit credentials may fail without changing the legacy response or leaking secrets.
$failurePeer = '198.51.100.' . (string) random_int(1, 254);
$failureResponse = '{"code": 200,"content": "","msg": "synthetic success"}';
$failureProgram = channelCaptureChildPreamble($helper, 'api/book.php', $failurePeer, 200, ['uid' => '2'], [], '');
$failureProgram .= 'ChannelAudit::resolvedChannel("2"); echo ' . var_export($failureResponse, true) . ';';
$failureEnvironment = $writerEnvironment;
$failureEnvironment['ADMIN_V2_AUDIT_DB_PASSWORD'] = bin2hex(random_bytes(24));
$failureBefore = channelCaptureMaxId($db);
$failureRun = channelCaptureRunChild($failureProgram, $failureEnvironment);
channelCaptureIntegrationCheck($failureRun['exit_code'] === 0 && $failureRun['output'] === $failureResponse, 'Audit connection failure must preserve the exact legacy response.');
channelCaptureIntegrationCheck(channelCaptureEvent($db, $failureBefore, 'api/book.php', $failurePeer) === [], 'Audit connection failure must not append an event.');
channelCaptureIntegrationCheck(!str_contains($failureRun['errors'], $failureEnvironment['ADMIN_V2_AUDIT_DB_PASSWORD']), 'Audit failure diagnostics must not disclose the attempted password.');

$lastTestId = max(array_map(static fn (array $row): int => (int) $row['id'], $testRows));
$rangeQuery = $db->prepare('SELECT * FROM ay_v2_audit_events WHERE id > :first AND id <= :last ORDER BY id ASC');
$rangeQuery->execute(['first' => $initialMaxId, 'last' => $lastTestId]);
$chainRows = $rangeQuery->fetchAll();
channelCaptureIntegrationCheck(count($chainRows) >= count($testRows) && count($chainRows) <= 500, 'Synthetic audit chain range must remain bounded and include all test rows.');

$archive = new Archive($db);
$validEvent = new ReflectionMethod(Archive::class, 'validEvent');
$validEvent->setAccessible(true);
foreach ($chainRows as $row) {
    channelCaptureIntegrationCheck($validEvent->invoke($archive, $row) === true, 'Actual ChannelAudit DB row must pass Archive event-hash validation.');
}
$assertChain = new ReflectionMethod(Archive::class, 'assertInternalChain');
$assertChain->setAccessible(true);
$assertChain->invoke($archive, $chainRows);

$gzipPath = tempnam(sys_get_temp_dir(), 'channel-capture-audit-');
if (!is_string($gzipPath)) {
    throw new RuntimeException('Could not allocate temporary archive compatibility file.');
}
try {
    $gzip = gzopen($gzipPath, 'wb9');
    if ($gzip === false) {
        throw new RuntimeException('Could not create temporary gzip archive for compatibility check.');
    }
    foreach ($chainRows as $row) {
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (gzwrite($gzip, $line) !== strlen($line)) {
            gzclose($gzip);
            throw new RuntimeException('Could not write a complete temporary gzip archive.');
        }
    }
    if (!gzclose($gzip) || !chmod($gzipPath, 0600)) {
        throw new RuntimeException('Could not finalize or restrict temporary gzip archive permissions.');
    }
    $mode = fileperms($gzipPath);
    channelCaptureIntegrationCheck(is_int($mode) && ($mode & 0077) === 0, 'Temporary archive compatibility file must be owner-only.');
    $inspectGzip = new ReflectionMethod(Archive::class, 'inspectGzip');
    $inspectGzip->setAccessible(true);
    $verified = $inspectGzip->invoke($archive, $gzipPath);
    channelCaptureIntegrationCheck(($verified['count'] ?? null) === count($chainRows), 'Archive gzip reader must validate the synthetic event range.');
} finally {
    if (is_file($gzipPath)) {
        unlink($gzipPath);
    }
}

fwrite(STDOUT, "PASS ChannelAudit capture bytes, privacy, channel attribution, independent append, and Archive chain/gzip compatibility\n");
