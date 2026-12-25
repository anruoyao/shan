<?php
declare(strict_types=1);

function channelAuditCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$helper = $root . '/include/channel-audit.php';
$routes = [
    'api/list.php' => "dirname(__DIR__) . '/include/channel-audit.php'",
    'api/book.php' => "dirname(__DIR__) . '/include/channel-audit.php'",
    'api/chapter.php' => "dirname(__DIR__) . '/include/channel-audit.php'",
    'api/article.php' => "dirname(__DIR__) . '/include/channel-audit.php'",
    'api/hy/getBookList.php' => "dirname(__DIR__, 2) . '/include/channel-audit.php'",
    'api/hy/getBookInfo.php' => "dirname(__DIR__, 2) . '/include/channel-audit.php'",
    'api/hy/getChapterList.php' => "dirname(__DIR__, 2) . '/include/channel-audit.php'",
    'api/hy/getChapterInfo.php' => "dirname(__DIR__, 2) . '/include/channel-audit.php'",
];

$source = file_get_contents($helper);
channelAuditCheck(is_string($source), 'Channel audit helper must be readable.');
foreach (['sign', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'php://input', 'preview', 'content_body'] as $forbidden) {
    channelAuditCheck(stripos($source, $forbidden) === false, 'Channel audit helper must not retain request secrets or response previews: ' . $forbidden);
}
channelAuditCheck(strpos($source, 'return $chunk;') !== false, 'Capture handler must return every output chunk unchanged.');
channelAuditCheck(strpos($source, "'REMOTE_ADDR'") !== false, 'Channel audit must use the direct peer address.');
channelAuditCheck(strpos($source, 'CHANNEL_AUDIT_HMAC_KEY') !== false, 'Channel audit must support a configured HMAC digest.');
channelAuditCheck(strpos($source, 'PHP_OUTPUT_HANDLER_FINAL') !== false, 'Capture must persist only once PHP has finalized response output.');
channelAuditCheck(strpos($source, 'ob_end_flush') === false && strpos($source, 'ob_end_clean') === false, 'Capture must preserve application-owned output buffers.');
channelAuditCheck(strpos($source, 'JSON_THROW_ON_ERROR') !== false, 'Audit chain JSON must fail closed before inserting an unhashable event.');
channelAuditCheck(strpos($source, 'catch (Throwable $error)') !== false, 'Audit persistence must fail open.');

foreach ($routes as $route => $includeExpression) {
    $path = $root . '/' . $route;
    $entry = file_get_contents($path);
    channelAuditCheck(is_string($entry), 'Channel entrypoint must be readable: ' . $route);
    $begin = "ChannelAudit::begin('" . $route . "'";
    channelAuditCheck(strpos($entry, $begin) !== false, 'Channel entrypoint must start its fixed-route capture: ' . $route);
    $beginAt = strpos($entry, $begin);
    $coreAt = strpos($entry, "require_once('../core/start.php')");
    if ($coreAt === false) {
        $coreAt = strpos($entry, "require_once('../../core/start.php')");
    }
    channelAuditCheck($beginAt !== false && $coreAt !== false && $beginAt < $coreAt, 'Capture must start before core/bootstrap output: ' . $route);
    channelAuditCheck(strpos($entry, $includeExpression) !== false, 'Channel entrypoint must load the shared capture helper: ' . $route);
    $baseAt = strpos($entry, "require_once(dirname(__FILE__).'/base.inc.php');");
    $resolvedAt = strpos($entry, 'ChannelAudit::resolvedChannel($qudao);');
    channelAuditCheck($baseAt !== false && $resolvedAt > $baseAt, 'Resolved channel must come from the existing configuration: ' . $route);
    channelAuditCheck(substr_count($entry, 'ChannelAudit::returnedItem(') === 1, 'Each response builder must record returned identifiers once per item: ' . $route);
}

require $helper;
$summary = new ReflectionMethod(ChannelAudit::class, 'responseSummary');
$routeProperty = new ReflectionProperty(ChannelAudit::class, 'route');
$routeProperty->setValue(null, 'api/book.php');
foreach (['302', '303'] as $appCode) {
    $result = $summary->invoke(null, '{"code": ' . $appCode . ',"content": "","msg": "error"}');
    channelAuditCheck($result['kind'] === 'error' && $result['code'] === $appCode, 'An empty error envelope must remain a failed response.');
}
$result = $summary->invoke(null, '{"code": 200,"content": "","msg": "success"}');
channelAuditCheck($result['kind'] === 'empty', 'An empty successful response must be classified as empty.');
$result = $summary->invoke(null, '{"private": "value", "code": 200, "content": {}}');
channelAuditCheck($result['code'] === '' && $result['kind'] === 'non_json', 'Only the fixed legacy envelope may contribute a business code.');
$routeProperty->setValue(null, 'api/hy/getBookList.php');
$result = $summary->invoke(null, '{"code": 500,"data": "","msg": "error"}');
channelAuditCheck($result['kind'] === 'error' && $result['code'] === '500', 'The HY error envelope must be classified as failed.');
$routeProperty->setValue(null, '');

$code = '$_SERVER["REMOTE_ADDR"]="198.51.100.4";'
    . 'require ' . var_export($helper, true) . ';'
    . 'ChannelAudit::begin("api/book.php");'
    . 'http_response_code(200);'
    . 'ob_start();'
    . 'echo ' . var_export('{"code": 200,"content": {"bookId": 7},"msg": "success"}', true) . ';';
$pipes = [];
$process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, [
    'ADMIN_V2_AUDIT_DSN' => '',
    'CHANNEL_AUDIT_HMAC_KEY' => 'static-test-key',
]);
channelAuditCheck(is_resource($process), 'Could not launch transparent capture child process.');
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);
channelAuditCheck($exitCode === 0, 'Transparent capture child failed: ' . trim((string) $errors));
channelAuditCheck($output === '{"code": 200,"content": {"bookId": 7},"msg": "success"}', 'Channel capture changed response bytes.');
channelAuditCheck(strpos((string) $errors, '渠道审计失败') !== false, 'Missing audit configuration must make the failure visible in the error log.');

$precedenceCode = '$_POST["uid"]="999";$_GET["uid"]="2";'
    . 'require ' . var_export($helper, true) . ';'
    . 'ChannelAudit::begin("api/book.php");'
    . '$property = new ReflectionProperty("ChannelAudit", "channel");'
    . '$property->setAccessible(true);'
    . 'echo "[" . $property->getValue() . "]";';
$pipes = [];
$process = proc_open([PHP_BINARY, '-r', $precedenceCode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, [
    'ADMIN_V2_AUDIT_DSN' => '',
]);
channelAuditCheck(is_resource($process), 'Could not launch uid precedence child process.');
fclose($pipes[0]);
$precedenceOutput = stream_get_contents($pipes[1]);
$precedenceErrors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$precedenceExitCode = proc_close($process);
channelAuditCheck($precedenceExitCode === 0, 'Uid precedence child failed: ' . trim((string) $precedenceErrors));
channelAuditCheck($precedenceOutput === '[]', 'An invalid POST uid must not be attributed to a valid GET uid.');

echo "PASS channel audit wiring, privacy guards, and transparent response capture\n";
