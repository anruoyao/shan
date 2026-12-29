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

$zhangyueNginx = file_get_contents($root . '/deploy/nginx-zhangyue.conf');
channelAuditCheck(is_string($zhangyueNginx)
    && str_contains($zhangyueNginx, 'location ~ ^/books(?:/|$)')
    && str_contains($zhangyueNginx, 'if ($arg_sign = "") { return 418; }')
    && str_contains($zhangyueNginx, 'location @shbook_website_books_fallback')
    && str_contains($zhangyueNginx, 'fastcgi_param SCRIPT_FILENAME $document_root/index.php;')
    && str_contains($zhangyueNginx, 'access_log off;')
    && preg_match('/^\s*location\s+[^;{]*api\/zy/m', $zhangyueNginx) !== 1,
    'Partner REST routes must preserve the public /books fallback and not replace existing PHP endpoints.');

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
require_once $root . '/include/zhangyue-channel.php';
$zyRoutes = ['api/zy/books', 'api/zy/books/:id', 'api/zy/books/:book_id/chapters', 'api/zy/books/:book_id/chapters/:chapter_id'];
channelAuditCheck(ChannelAudit::ROUTES === [...array_keys($routes), ...$zyRoutes], 'Audit accepts only the twelve fixed endpoint templates.');
foreach ([
    ['/books', '/api/zy/books.php'],
    ['/books/61', '/api/zy/book.php'],
    ['/books/61/chapters', '/api/zy/chapters.php'],
    ['/books/61/chapters/701', '/api/zy/chapter.php'],
] as $operation => [$canonical, $legacy]) {
    foreach ([$canonical, $legacy] as $path) {
        channelAuditCheck((sh_zhangyue_route($path)[1] ?? '') === $zyRoutes[$operation], 'REST and PHP paths must map to the same fixed audit template.');
    }
}
channelAuditCheck(sh_zhangyue_route('/api/zy/unknown.php') === null, 'An unknown legacy path is not a supported endpoint.');
channelAuditCheck(ChannelAudit::REASONS === [
    'book_unavailable', 'chapter_unavailable', 'authentication_failed', 'invalid_request',
    'empty_catalog', 'empty_chapters', 'not_configured', 'internal_error', 'method_not_allowed',
], 'Reasons must remain a fixed, non-sensitive vocabulary.');
$view = file_get_contents($root . '/admin-v2/src/views/admin/channel-audit/index.vue');
$api = file_get_contents($root . '/admin-v2-api/src/App.php');
channelAuditCheck(is_string($api) && str_contains($api, '\\ChannelAudit::ROUTES') && str_contains($api, '\\ChannelAudit::REASONS'),
    'V2 must validate endpoints and projected reason codes against the capture allowlists.');
foreach (ChannelAudit::ROUTES as $route) {
    channelAuditCheck(is_string($view) && str_contains($view, "'" . $route . "'"), 'V2 endpoint filter must support ' . $route);
}
foreach (ChannelAudit::REASONS as $reason) {
    channelAuditCheck(str_contains($view, $reason . ':'), 'V2 must display a label for each fixed reason: ' . $reason);
}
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
foreach (['books', 'volumes'] as $collection) {
    $result = $summary->invoke(null, '{"code":1,"data":{"' . $collection . '":[ ]},"msg":"success"}');
    channelAuditCheck($result === ['code' => '1', 'kind' => 'empty', 'shape' => 'object'], 'An empty HY collection is not a returned object.');
}
foreach ($zyRoutes as $route) {
    $routeProperty->setValue(null, $route);
    foreach (['{"error_code":1002,"error":"synthetic"}', '{"data":"","errno":1002,"errmsg":"synthetic"}'] as $json) {
        $result = $summary->invoke(null, $json);
        channelAuditCheck($result['kind'] === 'error' && $result['code'] === '1002', 'Both ZY error envelopes must fail for ' . $route);
    }
    $result = $summary->invoke(null, '{"other":"ignored","error_code":1002}');
    channelAuditCheck($result['kind'] === 'non_json' && $result['code'] === '', 'Only a fixed leading error field can supply a code.');
}
$routeProperty->setValue(null, '');

// Inspect the same metadata sent to the writer, without any database configuration.
function channelAuditProbe(string $route, string $body, int $status, bool $verified, string $reason): array
{
    $audit = new ReflectionClass(ChannelAudit::class);
    $initial = $audit->getDefaultProperties();
    $level = ob_get_level();
    http_response_code($status);
    ChannelAudit::begin($route, '6');
    try {
        channelAuditCheck(ob_get_level() === $level + 1, 'A fixed template must open exactly one transparent capture.');
        ChannelAudit::resolvedChannel('2');
        ChannelAudit::returnedItem(9900, 9901);
        if ($verified) {
            ChannelAudit::resolvedChannel('6');
            ChannelAudit::returnedItem(701, 61);
        }
        ChannelAudit::reason($reason);
        foreach ([substr($body, 0, 3), substr($body, 3)] as $chunk) {
            channelAuditCheck(ChannelAudit::capture($chunk, PHP_OUTPUT_HANDLER_WRITE) === $chunk, 'Response bytes must be transparent.');
        }
        channelAuditCheck(strlen($audit->getProperty('prefix')->getValue()) <= 128, 'Response inspection must be bounded.');
        $event = $audit->getMethod('eventSummary')->invoke(null, $audit->getProperty('hash')->getValue());
        channelAuditCheck($event['channel_id'] === '6' && $event['channel_verified'] === $verified, 'Only authenticated ZY requests may resolve channel 6.');
        channelAuditCheck($event['digest'] === hash('sha256', $body) && $event['bytes'] === strlen($body), 'Digest and byte count must include the full body.');
        channelAuditCheck(!str_contains(json_encode($event, JSON_THROW_ON_ERROR), 'private-marker'), 'Response or request data reached the audit event.');
        return $event;
    } finally {
        // Stop the synthetic capture before closing its buffer. Never invoke persistence here.
        $audit->getProperty('active')->setValue(null, false);
        if (ob_get_level() > $level) {
            ob_end_clean();
        }
        foreach ($initial as $field => $value) {
            $audit->getProperty($field)->setValue(null, $value);
        }
    }
}

putenv('CHANNEL_AUDIT_HMAC_KEY=');
putenv('ADMIN_V2_AUDIT_DSN=');
$_GET = ['uid' => '3', 'sign' => 'private-marker'];
$_POST = ['uid' => '4'];
foreach ($zyRoutes as $index => $route) {
    $list = $index === 0 || $index === 2;
    $value = '{"id":701,"name":"private-marker' . str_repeat('x', 8192) . '"}';
    $event = channelAuditProbe($route, $list ? '[' . $value . ']' : $value, 200, true, 'private-marker');
    channelAuditCheck($event['result'] === 'success' && $event['response_shape'] === ($list ? 'array' : 'object') && $event['app_code'] === '', 'Recognize a bare ZY response: ' . $route);
    channelAuditCheck($event['item_count'] === 1 && $event['item_ids'] === ['701'] && $event['book_id'] === '61' && $event['reason'] === '', 'Keep only authorized returned IDs and allowlisted reasons.');
    if ($list) {
        $reason = $index === 0 ? 'empty_catalog' : 'empty_chapters';
        $event = channelAuditProbe($route, "[ \n ]", 200, true, $reason);
        channelAuditCheck($event['result'] === 'success' && $event['response_kind'] === 'empty' && $event['item_count'] === 0 && $event['item_ids'] === [] && $event['book_id'] === '' && $event['reason'] === $reason, 'Empty catalogues and chapters cannot be linked to requested books.');
    }
}
$event = channelAuditProbe($zyRoutes[3], '{"id":"701","title":"synthetic","content":"private-marker"}', 200, true, '');
channelAuditCheck($event['result'] === 'success' && $event['response_shape'] === 'object' && $event['item_ids'] === ['701'],
    'Legacy chapter details have a bare object with a string id.');
foreach ([
    ['{"error_code":1002,"error":"private-marker"}', 200, false, 'authentication_failed'],
    ['{"data":"","errno":2003,"errmsg":"private-marker"}', 200, true, 'book_unavailable'],
    ['{"id":701}', 503, true, 'internal_error'],
] as [$body, $status, $verified, $reason]) {
    $event = channelAuditProbe('api/zy/books/:id', $body, $status, $verified, $reason);
    channelAuditCheck($event['result'] === 'failed' && $event['reason'] === $reason && $event['book_id'] === '' && $event['item_count'] === null && $event['item_ids'] === [], 'Errors and non-2xx responses must discard callback IDs.');
}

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

echo "PASS channel audit: 12 fixed endpoints, bounded metadata, authentication, privacy and transparent capture\n";
