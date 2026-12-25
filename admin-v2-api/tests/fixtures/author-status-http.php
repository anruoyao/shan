<?php
declare(strict_types=1);

final class AuthorStatusHttpSmokeFailure extends RuntimeException
{
}

/**
 * Exercise the real Admin V2 HTTP boundary using only caller-owned synthetic schemas.
 * The caller is responsible for seeding accounts, roles, scopes, tokens, and legacy rows.
 */
function authorStatusRunHttpSmoke(
    array $environment,
    string $ucode,
    string $memberId,
    string $otherUcode,
    string $otherMemberId,
    string $managerToken,
    string $readerToken
): void {
    $fail = static function (string $stage): never {
        throw new AuthorStatusHttpSmokeFailure('author-status HTTP smoke failed: ' . $stage);
    };
    $check = static function (bool $condition, string $stage) use ($fail): void {
        if (!$condition) {
            $fail($stage);
        }
    };

    $check(PHP_SAPI === 'cli', 'CLI required');
    $check(function_exists('proc_open') && function_exists('stream_socket_server'), 'process and socket APIs required');
    $check(getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') === 'shan_admin_v2_test', 'isolated-test opt-in');

    $requiredEnvironment = [
        'ADMIN_V2_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD',
        'ADMIN_V2_LEGACY_DSN', 'ADMIN_V2_LEGACY_DB_USER', 'ADMIN_V2_LEGACY_DB_PASSWORD',
        'ADMIN_V2_LEGACY_WRITE_DSN', 'ADMIN_V2_LEGACY_WRITE_DB_USER', 'ADMIN_V2_LEGACY_WRITE_DB_PASSWORD',
    ];
    foreach ($requiredEnvironment as $name) {
        $check(isset($environment[$name]) && is_string($environment[$name]) && $environment[$name] !== '', 'required test environment');
    }

    $parseDsn = static function (string $dsn): ?string {
        if (preg_match(
            '/\Amysql:host=127\.0\.0\.1;port=13306;dbname=([a-z0-9_]+);charset=utf8mb4\z/D',
            $dsn,
            $matches
        ) !== 1) {
            return null;
        }
        return $matches[1];
    };

    $v2Schema = $parseDsn($environment['ADMIN_V2_DSN']);
    $legacySchema = $parseDsn($environment['ADMIN_V2_LEGACY_DSN']);
    $writeSchema = $parseDsn($environment['ADMIN_V2_LEGACY_WRITE_DSN']);
    $check($v2Schema !== null && $legacySchema !== null && $writeSchema !== null, 'loopback:13306 DSN allowlist');
    $check($environment['ADMIN_V2_LEGACY_WRITE_DSN'] === $environment['ADMIN_V2_LEGACY_DSN'], 'writer must target the read-only fixture DSN');
    $check(
        preg_match('/\Ashan_admin_v2_test_authorv2_([a-f0-9]{12})\z/D', (string) $v2Schema, $v2Match) === 1
            && preg_match('/\Ashan_admin_v2_test_authorin_([a-f0-9]{12})\z/D', (string) $legacySchema, $legacyMatch) === 1
            && hash_equals($v2Match[1], $legacyMatch[1]),
        'new random V2 and legacy fixture schema names'
    );
    $check($writeSchema === $legacySchema && $v2Schema !== $legacySchema, 'separate V2 and legacy fixture schemas');

    $suffix = $v2Match[1];
    $expectedUsers = [
        'ADMIN_V2_DB_USER' => 'sv_authorv2_' . $suffix,
        'ADMIN_V2_LEGACY_WRITE_DB_USER' => 'sw_authorv2_' . $suffix,
        'ADMIN_V2_LEGACY_DB_USER' => 'sr_authorv2_' . $suffix,
    ];
    foreach ($expectedUsers as $key => $expectedUser) {
        $check($environment[$key] === $expectedUser, 'dedicated synthetic database identities');
    }

    $positiveInteger = static function (string $value): bool {
        return preg_match('/\A[1-9][0-9]{0,18}\z/D', $value) === 1
            && (string) (int) $value === $value;
    };
    $check($positiveInteger($ucode) && $positiveInteger($memberId)
        && $positiveInteger($otherUcode) && $positiveInteger($otherMemberId), 'positive author identifiers');
    $check($ucode !== $otherUcode && $memberId !== $otherMemberId, 'distinct author fixture rows');
    $check(preg_match('/\A[a-f0-9]{64}\z/D', $managerToken) === 1
        && preg_match('/\A[a-f0-9]{64}\z/D', $readerToken) === 1
        && !hash_equals($managerToken, $readerToken), 'distinct synthetic bearer tokens');

    $apiRoot = dirname(__DIR__, 2);
    $publicRoot = $apiRoot . '/public';
    $router = $publicRoot . '/router.php';
    $check(is_file($router), 'Admin V2 router exists');

    $socket = false;
    set_error_handler(static function (): bool {
        return true;
    });
    try {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    } finally {
        restore_error_handler();
    }
    $check(is_resource($socket), 'reserve loopback port');
    try {
        $address = stream_socket_get_name($socket, false);
        $check(is_string($address)
            && preg_match('/\A127\.0\.0\.1:([1-9][0-9]{0,4})\z/D', $address, $addressMatch) === 1
            && (int) $addressMatch[1] <= 65535, 'ephemeral loopback address');
    } finally {
        fclose($socket);
    }

    $origin = 'http://' . $address;
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    // Deliberately construct a child-only allowlist. In particular, no root credentials,
    // ambient environment, archive identity, or unrelated application secrets are inherited.
    $childEnvironment = [
        'ADMIN_V2_DSN' => $environment['ADMIN_V2_DSN'],
        'ADMIN_V2_DB_USER' => $environment['ADMIN_V2_DB_USER'],
        'ADMIN_V2_DB_PASSWORD' => $environment['ADMIN_V2_DB_PASSWORD'],
        'ADMIN_V2_LEGACY_DSN' => $environment['ADMIN_V2_LEGACY_DSN'],
        'ADMIN_V2_LEGACY_DB_USER' => $environment['ADMIN_V2_LEGACY_DB_USER'],
        'ADMIN_V2_LEGACY_DB_PASSWORD' => $environment['ADMIN_V2_LEGACY_DB_PASSWORD'],
        'ADMIN_V2_LEGACY_WRITE_DSN' => $environment['ADMIN_V2_LEGACY_WRITE_DSN'],
        'ADMIN_V2_LEGACY_WRITE_DB_USER' => $environment['ADMIN_V2_LEGACY_WRITE_DB_USER'],
        'ADMIN_V2_LEGACY_WRITE_DB_PASSWORD' => $environment['ADMIN_V2_LEGACY_WRITE_DB_PASSWORD'],
        'ADMIN_V2_ALLOWED_ORIGINS' => $origin,
        'ADMIN_V2_TOKEN_TTL' => '900',
    ];

    $server = null;
    $serverLog = null;
    try {
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $nullDevice, 'w'],
            2 => ['pipe', 'w'],
        ];
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $server = proc_open(
                [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'error_log=' . $nullDevice,
                    '-S', $address, '-t', $publicRoot, $router],
                $descriptors,
                $pipes,
                $apiRoot,
                $childEnvironment
            );
        } finally {
            restore_error_handler();
        }
        $check(is_resource($server), 'start owned PHP server');
        $serverLog = $pipes[2] ?? null;
        $check(is_resource($serverLog), 'capture owned PHP server startup');
        stream_set_blocking($serverLog, false);

        $startupDeadline = microtime(true) + 5.0;
        $startupOutput = '';
        $startedBanner = 'Development Server (' . $origin . ') started';
        do {
            $serverState = proc_get_status($server);
            $check($serverState['running'], 'owned PHP server startup');
            $startupOutput .= (string) stream_get_contents($serverLog, 8192);
            if (str_contains($startupOutput, $startedBanner)) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $startupDeadline);
        $check(str_contains($startupOutput, $startedBanner), 'owned PHP server bind confirmation');

        $request = static function (
            string $stage,
            string $method,
            string $path,
            int $expectedStatus,
            ?string $token = null,
            ?array $payload = null
        ) use ($check, $fail, $server, $serverLog, $origin): ?array {
            $serverState = proc_get_status($server);
            $check($serverState['running'], $stage . ' server running');
            $requestId = bin2hex(random_bytes(16));
            $headers = [
                'Accept: application/json',
                'Connection: close',
                'Origin: ' . $origin,
                'User-Agent: Shan-Admin-V2-Author-Status-Smoke',
                'X-Request-ID: ' . $requestId,
            ];
            if ($token !== null) {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            $options = [
                'method' => $method,
                'header' => $headers,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 5.0,
            ];
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
                $options['header'] = $headers;
                $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $context = stream_context_create(['http' => $options]);
            unset($http_response_header);
            set_error_handler(static function (): bool {
                return true;
            });
            try {
                $body = file_get_contents($origin . '/api/v2/admin' . $path, false, $context, 0, 1_048_577);
            } finally {
                restore_error_handler();
            }
            stream_get_contents($serverLog, 65_536); // Drain private server output without exposing it.
            $responseHeaders = $http_response_header ?? [];
            preg_match('/\AHTTP\/1\.[01] ([1-5][0-9]{2})(?: |\z)/D', $responseHeaders[0] ?? '', $statusMatch);
            $status = isset($statusMatch[1]) ? (int) $statusMatch[1] : null;
            $check($status === $expectedStatus, $stage . ' status' . ($status === null ? '' : ' HTTP ' . $status));
            $check(is_string($body) && strlen($body) < 1_048_577, $stage . ' response body');
            try {
                $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $fail($stage . ' JSON response');
            }
            $check(is_array($json) && ($json['code'] ?? null) === $status && is_string($json['msg'] ?? null)
                && array_key_exists('data', $json)
                && ($status < 400 ? is_array($json['data']) : $json['data'] === null), $stage . ' JSON envelope');
            return $json['data'];
        };

        $request('missing bearer token', 'GET', '/authors?current=1&size=100', 401);

        $page = $request('manager author page', 'GET', '/authors?current=1&size=100', 200, $managerToken);
        $check(is_array($page['records'] ?? null) && ($page['connected'] ?? null) === true
            && ($page['statusWriteConfigured'] ?? null) === true, 'manager author page availability');
        $rowsByUcode = [];
        foreach ($page['records'] as $row) {
            if (is_array($row) && isset($row['ucode'])) {
                $rowsByUcode[(string) $row['ucode']] = $row;
            }
        }
        $targetRow = $rowsByUcode[$ucode] ?? null;
        $otherRow = $rowsByUcode[$otherUcode] ?? null;
        $check(is_array($targetRow) && (string) ($targetRow['id'] ?? '') === $memberId
            && in_array($targetRow['status'] ?? null, [0, '0'], true)
            && ($targetRow['statusManageable'] ?? null) === true, 'target is scoped and manageable');
        $check(is_array($otherRow) && (string) ($otherRow['id'] ?? '') === $otherMemberId
            && ($otherRow['statusManageable'] ?? null) === false, 'read-only other author is not manageable');

        $makePayload = static function (string $id, string $member): array {
            return [
                'memberId' => $member,
                'status' => 1,
                'expectedStatus' => 0,
                'operationId' => $id,
            ];
        };
        $apiUcode = rawurlencode($ucode);
        $apiOtherUcode = rawurlencode($otherUcode);

        $request('reader cannot change author status', 'PUT', '/authors/' . $apiUcode . '/status', 403,
            $readerToken, $makePayload(bin2hex(random_bytes(16)), $memberId));
        $request('manager cannot write outside status scope', 'PUT', '/authors/' . $apiOtherUcode . '/status', 404,
            $managerToken, $makePayload(bin2hex(random_bytes(16)), $otherMemberId));
        $request('member row mismatch rejected', 'PUT', '/authors/' . $apiUcode . '/status', 409,
            $managerToken, $makePayload(bin2hex(random_bytes(16)), $otherMemberId));

        $operationId = bin2hex(random_bytes(16));
        $payload = $makePayload($operationId, $memberId);
        $applied = $request('manager status CAS', 'PUT', '/authors/' . $apiUcode . '/status', 200, $managerToken, $payload);
        $check(($applied['operationId'] ?? null) === $operationId && ($applied['authorUcode'] ?? null) === $ucode
            && (string) ($applied['memberId'] ?? '') === $memberId
            && ($applied['expectedStatus'] ?? null) === 0 && ($applied['status'] ?? null) === 1
            && ($applied['state'] ?? null) === 'applied' && ($applied['observedStatus'] ?? null) === 1,
            'CAS applied result');

        $replayed = $request('same operation replay', 'PUT', '/authors/' . $apiUcode . '/status', 200, $managerToken, $payload);
        $check(($replayed['operationId'] ?? null) === $operationId && ($replayed['state'] ?? null) === 'applied'
            && ($replayed['observedStatus'] ?? null) === 1, 'same operation remains terminal');

        $inspected = $request('inspect operation', 'GET', '/authors/' . $apiUcode . '/status-operations/' . $operationId,
            200, $managerToken);
        $check(($inspected['operationId'] ?? null) === $operationId && ($inspected['state'] ?? null) === 'applied'
            && ($inspected['observedStatus'] ?? null) === 1, 'operation inspection result');

        $reconciled = $request('terminal operation reconciliation', 'POST',
            '/authors/' . $apiUcode . '/status-operations/' . $operationId . '/reconcile', 200, $managerToken);
        $check(($reconciled['operationId'] ?? null) === $operationId && ($reconciled['state'] ?? null) === 'applied'
            && ($reconciled['observedStatus'] ?? null) === 1, 'terminal reconciliation result');

        $missingOperation = bin2hex(random_bytes(16));
        $request('missing operation inspection', 'GET',
            '/authors/' . $apiUcode . '/status-operations/' . $missingOperation, 404, $managerToken);
    } finally {
        if (is_resource($server)) {
            $serverState = proc_get_status($server);
            if ($serverState['running']) {
                proc_terminate($server);
                $stopDeadline = microtime(true) + 1.0;
                do {
                    $serverState = proc_get_status($server);
                    if (!$serverState['running']) {
                        break;
                    }
                    usleep(20_000);
                } while (microtime(true) < $stopDeadline);
                if (($serverState['running'] ?? false) === true) {
                    proc_terminate($server, 9);
                }
            }
            proc_close($server); // The handle belongs to this helper; never signal a port's unrelated PID.
        }
        if (is_resource($serverLog)) {
            fclose($serverLog);
        }
    }
}
