<?php
declare(strict_types=1);

/** Reproduce the console service tests. No web server, live site config or data import.
 * Each case runs in its own PHP process so that temporary tables and globals expire.
 * See README.md for the isolated, schema-only fixture prerequisites. */
if (PHP_SAPI !== 'cli') exit(1);

const CASES = [
    'personal-settings', 'legacy-identity', 'unified-identity', 'editorial', 'manuscripts', 'editorial-tools',
    'club-desk', 'protected-books', 'contract-desk', 'member-desk', 'member-tools', 'author-inbox', 'legacy-rbac-desk', 'editorial-message',
    'review-workbench', 'catalog', 'cms-tools', 'media', 'audit-desk', 'audit-actors', 'reader-insights', 'native-pulse',
];
const DUAL_ROLE = ['manuscripts', 'contract-desk'];

function offlineFixture(): array
{
    $socket = (string)getenv('SH_TEST_SOCKET');
    $writer = (string)getenv('SH_TEST_WRITER');
    $operator = (string)getenv('SH_TEST_OPERATOR');
    $password = (string)getenv('SH_TEST_OPERATOR_PASSWORD');
    $writePassword = (string)getenv('SH_TEST_WRITER_PASSWORD');
    if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
        || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $socket) || realpath($socket) !== $socket || filetype($socket) !== 'socket'
        || !preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $operator) || !preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $writer)
        || $writer === 'root' || $writer === $operator || $password === '' || $writePassword === '' || $password === $writePassword) {
        throw new RuntimeException('Missing isolated-test opt-in, local socket or distinct fixture credentials.');
    }
    $prefix = 'mysql:unix_socket=' . $socket . ';charset=utf8mb4;dbname=';
    $v2 = $prefix . 'shan_admin_v2_test';
    $fixture = $prefix . 'shan_v2_legacy_fixture';
    $check = new PDO($fixture, $operator, $password);
    if (!(int)$check->query('SELECT @@skip_networking')->fetchColumn()
        || $check->query('SELECT DATABASE()')->fetchColumn() !== 'shan_v2_legacy_fixture') {
        throw new RuntimeException('Refusing a networked server or an unexpected schema.');
    }
    $env = [
        'ADMIN_V2_ALLOW_ISOLATED_TEST'=>'shan_admin_v2_test', 'ADMIN_V2_DSN'=>$v2,
        'ADMIN_V2_DB_USER'=>$operator, 'ADMIN_V2_DB_PASSWORD'=>$password,
        'ADMIN_V2_LEGACY_DSN'=>$fixture, 'ADMIN_V2_LEGACY_DB_USER'=>$operator, 'ADMIN_V2_LEGACY_DB_PASSWORD'=>$password,
        'ADMIN_V2_CHANNEL_MAP'=>'1-隔离甲,2-隔离乙,6-独立渠道', 'ADMIN_V2_ROYALTIES_COIN_RATE'=>'100',
        'ADMIN_V2_ROYALTIES_LEDGER_ENABLED'=>'1', 'ADMIN_V2_CONTRACTS_FILES_ENABLED'=>'1',
    ];
    foreach (['EDITORIAL','CLUB','CHANNELS','ROYALTIES','CONTRACTS','MEMBERS','SITE','CATALOG'] as $module) {
        foreach (['ENABLED'=>'1','DSN'=>$fixture,'USER'=>$writer,'PASSWORD'=>$writePassword] as $key=>$value) {
            $env["ADMIN_V2_{$module}_$key"] = $value;
        }
    }
    return $env;
}

$only = $argv[1] ?? 'all';
if (!in_array($only, ['all','insights-perf',...CASES], true)) exit(2);
try {
    $env = offlineFixture();
} catch (Throwable $e) {
    fwrite(STDERR, "Refusing to run. Check the offline socket and fixture settings in README.md.\n");
    exit(2);
}
$count = 0;
foreach ($only === 'all' ? CASES : [$only] as $suite) {
    foreach (in_array($suite, DUAL_ROLE, true) ? [0,1] : [0] as $founder) {
        echo 'RUN ' . $suite . ($founder ? ' (founder)' : '') . "\n";
        // An explicit environment avoids inheriting any site DSNs in child processes.
        $caseEnv = $env;
        if ($suite === 'legacy-rbac-desk') {
            foreach (array_keys($caseEnv) as $key) {
                if (str_ends_with($key, '_USER') && $caseEnv[$key] === getenv('SH_TEST_WRITER')) unset($caseEnv[$key]);
            }
            $caseEnv += ['ADMIN_V2_LEGACY_RBAC_ENABLED'=>'1','ADMIN_V2_LEGACY_RBAC_DSN'=>$env['ADMIN_V2_LEGACY_DSN'],
                'ADMIN_V2_LEGACY_RBAC_USER'=>(string)getenv('SH_TEST_WRITER'), 'ADMIN_V2_LEGACY_RBAC_PASSWORD'=>(string)getenv('SH_TEST_WRITER_PASSWORD')];
        }
        $process = proc_open([PHP_BINARY, __DIR__ . '/' . $suite . '.php'], [STDIN,STDOUT,STDERR], $pipes,
            __DIR__, ['SH_TEST_FOUNDER'=>(string)$founder] + $caseEnv);
        if (!is_resource($process) || proc_close($process) !== 0) exit(1);
        ++$count;
    }
}
echo "PASS $count offline cases\n";
