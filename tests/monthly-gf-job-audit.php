<?php
declare(strict_types=1);

namespace core\database {
    // Runtime type gate only: this fixture cannot open a connection.
    abstract class Mysqli {}
}

namespace core\basic {
    final class Config
    {
        public static bool $transaction = false;

        public static function get(string $key): bool
        {
            return $key === 'database.transaction' && self::$transaction;
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    if (!defined('MYSQLI_ASSOC')) {
        define('MYSQLI_ASSOC', 1);
    }

    function author_fee_monthly_tables_available($db): bool { return true; }
    function escape_string($value): string { return addslashes((string) $value); }

    function checkMonthlyGfJob(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    final class MonthlyGfFixtureRows
    {
        public bool $freed = false;

        public function __construct(private array $rows) {}
        public function fetch_all(int $mode): array { return $this->rows; }
        public function fetch_row(): ?array { return $this->rows[0] ?? null; }
        public function free(): void { $this->freed = true; }
    }

    trait MonthlyGfFixtureSql
    {
        public array $rows = [
            ['book_id' => 101, 'author_uid' => 201, 'gross_rmb' => '12.50000000', 'calculated_fen' => 1000, 'channel_enabled' => 0],
            ['book_id' => 102, 'author_uid' => 202, 'gross_rmb' => '3.75000000', 'calculated_fen' => 300, 'channel_enabled' => 1],
        ];
        public array $steps = [];
        public int $upserts = 0;
        public int $failAt = 0;
        public int $affectedRows = 1;
        public string $session = 'one';
        public ?MonthlyGfFixtureRows $probe = null;

        public function one(string $sql, int $mode): array
        {
            if (in_array($sql, ["SHOW TABLES LIKE 'ay_reader_tip_event'", "SHOW TABLES LIKE 'ay_score_ticket_event'"], true)) {
                return ['present' => true];
            }
            checkMonthlyGfJob(strpos($sql, 'SHOW FIELDS FROM ay_content') === 0, 'Unexpected metadata read.');
            return $sql === "SHOW FIELDS FROM ay_content WHERE Field='sq_1'" ? ['Field' => 'sq_1'] : [];
        }

        public function query(string $sql, string $connection = 'master', ?string $database = null, bool $throwOnError = false)
        {
            checkMonthlyGfJob($connection === 'master' && $database === null, 'Use the same primary connection.');
            if ($sql !== 'SELECT @@SESSION.autocommit') {
                checkMonthlyGfJob(strpos($sql, 'SELECT r.book_id,r.author_uid') === 0, 'Unexpected calculation read.');
                $this->steps[] = 'calculate';
                return new MonthlyGfFixtureRows($this->rows);
            }
            checkMonthlyGfJob($throwOnError, 'Probe must not invoke the legacy exit handler.');
            $this->steps[] = 'verify';
            if ($this->session === 'exception') {
                throw new RuntimeException('fixture-private-probe-error');
            }
            if ($this->session === 'warning') {
                fopen(__FILE__ . '/fixture-private-probe-path', 'rb');
            }
            if ($this->session === 'false') {
                return false;
            }
            return $this->probe = new MonthlyGfFixtureRows([
                'one' => [['1']], 'off' => [[0]], 'empty' => [],
            ][$this->session]);
        }

        public function amd(string $sql, ?string $database, bool $throwOnError): int
        {
            checkMonthlyGfJob($database === null && $throwOnError, 'Keep the original write contract.');
            if (strpos($sql, 'INSERT IGNORE INTO ay_gf_subscription_event') === 0) {
                $this->steps[] = 'backfill';
            } else {
                checkMonthlyGfJob(strpos($sql, 'INSERT INTO ay_gf_monthly_stat') === 0, 'Unexpected calculation write.');
                $this->steps[] = 'upsert';
                if (++$this->upserts === $this->failAt) {
                    throw new RuntimeException('fixture-business-write-failure');
                }
            }
            return $this->affectedRows;
        }
    }

    final class MonthlyGfFixtureDb extends \core\database\Mysqli { use MonthlyGfFixtureSql; }
    final class MonthlyGfUnknownDb { use MonthlyGfFixtureSql; }

    if (defined('SHBOOK_MONTHLY_GF_CRON_FIXTURE')) {
        // Both subprocess and in-process cases share these DB-free stubs.
        $dsql = new MonthlyGfFixtureDb();
        $dsql->failAt = (int) getenv('SHBOOK_MONTHLY_GF_FIXTURE_FAIL_AT');
        $rmb2jinbi = 100;
        return;
    }

    require_once dirname(__DIR__) . '/include/gf/monthly-job.php';

    function checkMonthlyGfEvent(array $event, ?int $rows): void
    {
        $complete = $rows !== null;
        checkMonthlyGfJob($event === [
            'actor_type' => 'system',
            'actor_id' => 'scheduled_monthly_royalty',
            'actor_label' => '月度稿费统计任务',
            'actor_roles' => ['system'],
            'action' => $complete ? 'royalty.monthly.job_completed' : 'royalty.monthly.job_failed',
            'object_type' => 'royalty_month',
            'object_id' => '2026-11',
            'object_label' => '月份 2026-11',
            'source' => 'system',
            'result' => $complete ? 'success' : 'failed',
            'description' => $complete ? '月度稿费统计任务完成。' : '月度稿费统计任务失败，写入结果未确认。',
            'detail' => $complete ? ['processed_stat_rows' => $rows] : ['write_state' => 'unconfirmed'],
        ], 'Record only the fixed, minimal system event projection.');
    }

    function monthlyGfJobDiagnostics(callable $exercise): string
    {
        $temporaryDirectory = realpath(sys_get_temp_dir());
        checkMonthlyGfJob(is_string($temporaryDirectory), 'Could not resolve the temporary directory.');
        $log = tempnam($temporaryDirectory, 'sh-monthly-gf-diagnostic-');
        checkMonthlyGfJob(is_string($log) && realpath($log) === $log && dirname($log) === $temporaryDirectory,
            'Could not create an owned diagnostic log.');
        $previous = ini_get('error_log');
        try {
            checkMonthlyGfJob(ini_set('error_log', $log) !== false, 'Could not redirect fixture diagnostics.');
            $exercise();
            $contents = file_get_contents($log);
            checkMonthlyGfJob(is_string($contents), 'Could not read the diagnostics.');
            return $contents;
        } finally {
            ini_set('error_log', (string) $previous);
            checkMonthlyGfJob(realpath($log) === $log && unlink($log), 'Could not clean the owned diagnostic log.');
        }
    }

    function checkMonthlyGfCli(): void
    {
        $temporaryDirectory = realpath(sys_get_temp_dir());
        checkMonthlyGfJob(is_string($temporaryDirectory), 'Could not resolve the temporary directory.');
        $root = $temporaryDirectory . '/sh-monthly-gf-cron-' . bin2hex(random_bytes(12));
        checkMonthlyGfJob(mkdir($root, 0700) && realpath($root) === $root && (fileperms($root) & 0777) === 0700,
            'Could not establish an owned private CLI fixture.');
        $directories = ['cron', 'core', 'include', 'include/gf'];
        $sources = ['cron/monthly-gf.php', 'include/gf/monthly.php', 'include/gf/monthly-job.php'];
        $log = $root . '/audit.log';
        try {
            foreach ($directories as $directory) {
                checkMonthlyGfJob(mkdir($root . '/' . $directory, 0700), 'Could not prepare fixture directories.');
            }
            foreach ($sources as $path) {
                checkMonthlyGfJob(copy(dirname(__DIR__) . '/' . $path, $root . '/' . $path), 'Could not copy the CLI source.');
            }
            $bootstrap = '<?php define("ROOT_PATH", dirname(__DIR__)); define("SHBOOK_MONTHLY_GF_CRON_FIXTURE", true);'
                . 'require ' . var_export(__FILE__, true) . ';';
            checkMonthlyGfJob(file_put_contents($root . '/core/init.php', $bootstrap) !== false, 'Could not create the synthetic bootstrap.');
            foreach ([
                ['--month=2026-11', 0, 0, "稿费统计完成，月份 2026-11，作品数 2\n", ''],
                ['--month=2026-11', 2, 1, '', "稿费统计失败：fixture-business-write-failure\n"],
                ['--not-a-real-option', 0, 2, '', "用法：php cron/monthly-gf.php [--month=YYYY-MM]\n"],
            ] as [$argument, $failAt, $code, $expectedOutput, $expectedError]) {
                checkMonthlyGfJob(file_put_contents($log, '') !== false, 'Could not prepare the CLI log.');
                $process = proc_open(
                    [PHP_BINARY, '-n', '-d', 'log_errors=1', '-d', 'error_log=' . $log, $root . '/cron/monthly-gf.php', $argument],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    $root,
                    ['SHBOOK_MONTHLY_GF_FIXTURE_FAIL_AT' => (string) $failAt]
                );
                checkMonthlyGfJob(is_resource($process), 'Could not start the real CLI entry with the synthetic bootstrap.');
                fclose($pipes[0]);
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                checkMonthlyGfJob(proc_close($process) === $code && $output === $expectedOutput && $error === $expectedError,
                    'CLI must preserve business stdout, stderr and exit code.');
                $diagnostics = file_get_contents($log);
                checkMonthlyGfJob(is_string($diagnostics)
                    && ($code === 2 ? $diagnostics === '' : substr_count($diagnostics, '月度稿费任务审计写入失败：RuntimeException。') === 1),
                    'Only an executed run should warn about the explicitly unconfigured audit sink.');
            }
        } finally {
            checkMonthlyGfJob(realpath($root) === $root, 'Refusing to clean an unexpected CLI fixture root.');
            foreach (array_merge($sources, ['core/init.php', 'audit.log']) as $path) {
                $file = $root . '/' . $path;
                if (is_file($file)) {
                    checkMonthlyGfJob(realpath($file) === $file && unlink($file), 'Could not clean an owned CLI fixture file.');
                }
            }
            foreach (array_reverse($directories) as $directory) {
                $path = $root . '/' . $directory;
                if (is_dir($path)) {
                    checkMonthlyGfJob(realpath($path) === $path && rmdir($path), 'Could not clean an owned CLI fixture directory.');
                }
            }
            checkMonthlyGfJob(rmdir($root), 'Could not clean the owned CLI fixture root.');
        }
    }

    $events = [];
    $collect = static function (array $event) use (&$events): void { $events[] = $event; };
    foreach ([2, 0] as $selected) {
        $db = new MonthlyGfFixtureDb();
        $db->affectedRows = 0;
        $db->rows = array_slice($db->rows, 0, $selected);
        $events = [];
        checkMonthlyGfJob(gf_monthly_run_job($db, '2026-11', 100, static function (array $event) use ($db, $collect): void {
            $db->steps[] = 'audit';
            $collect($event);
        }) === $selected, 'Report selected rows, not affected rows.');
        checkMonthlyGfJob($db->steps === array_merge(['backfill', 'calculate'], array_fill(0, $selected, 'upsert'), ['verify', 'audit'])
            && $db->probe?->freed === true && count($events) === 1, 'Check commit eligibility and append only after the calculation.');
        checkMonthlyGfEvent($events[0], $selected);
    }

    foreach (['transaction', 'unknown', 'off', 'false', 'empty', 'exception', 'warning'] as $mode) {
        $db = $mode === 'unknown' ? new MonthlyGfUnknownDb() : new MonthlyGfFixtureDb();
        $db->session = $mode;
        \core\basic\Config::$transaction = $mode === 'transaction';
        $events = [];
        $diagnostics = monthlyGfJobDiagnostics(static function () use ($db, $collect): void {
            checkMonthlyGfJob(gf_monthly_run_job($db, '2026-11', 100, $collect) === 2, 'A probe failure must not change the calculation result.');
        });
        checkMonthlyGfJob($events === [] && substr_count($diagnostics, '月度稿费任务审计跳过：无法确认旧连接自动提交。') === 1
            && !str_contains($diagnostics, 'fixture-private'), 'Never record unconfirmed success or expose probe errors.');
        checkMonthlyGfJob(in_array('verify', $db->steps, true) === !in_array($mode, ['transaction', 'unknown'], true),
            'Check only a known primary connection with legacy transaction mode off.');
    }
    \core\basic\Config::$transaction = false;

    $diagnostics = monthlyGfJobDiagnostics(static function (): void {
        $db = new MonthlyGfFixtureDb();
        checkMonthlyGfJob(gf_monthly_run_job($db, '2026-11', 100, static function (): void {
            fopen(__FILE__ . '/fixture-private-sink-path', 'rb');
        }) === 2, 'A writer warning must not change the calculation result.');
    });
    checkMonthlyGfJob(substr_count($diagnostics, '月度稿费任务审计写入失败：RuntimeException。') === 1
        && !str_contains($diagnostics, 'fixture-private'), 'Contain audit warnings without private diagnostics.');

    \core\basic\Config::$transaction = true;
    $events = [];
    $db = new MonthlyGfFixtureDb();
    $db->failAt = 2;
    try {
        gf_monthly_run_job($db, '2026-11', 100, $collect);
        throw new LogicException('Expected the original business failure.');
    } catch (RuntimeException $error) {
        checkMonthlyGfJob($error->getMessage() === 'fixture-business-write-failure', 'Preserve the business exception unchanged.');
    }
    checkMonthlyGfJob($db->steps === ['backfill', 'calculate', 'upsert', 'upsert'] && count($events) === 1,
        'A partial failure is auditable without implying any commit or rollback.');
    checkMonthlyGfEvent($events[0], null);
    \core\basic\Config::$transaction = false;

    $events = [];
    $db = new MonthlyGfFixtureDb();
    try {
        gf_monthly_run_job($db, '2026-13', 100, $collect);
        throw new LogicException('Expected original malformed-month validation.');
    } catch (InvalidArgumentException $expected) {
        checkMonthlyGfJob($events === [] && $db->steps === [], 'Malformed months must not reach audit or calculation SQL.');
    }

    checkMonthlyGfCli();
    fwrite(STDOUT, "PASS: monthly royalty job audit DB-free integration\n");
}
