<?php
declare(strict_types=1);

namespace core\database {
    // Load the real job without loading the legacy driver or site configuration.
    abstract class Mysqli
    {
        protected $master;
        protected $begin = false;
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    if (!class_exists('mysqli_sql_exception', false)) {
        // Also allow `php -n`: this fixture only needs the exception's type.
        class mysqli_sql_exception extends RuntimeException {}
    }

    require_once dirname(__DIR__) . '/include/chapter-publish-job.php';
    require_once dirname(__DIR__) . '/include/chapter-publish-audit.php';

    function checkChapterPublishAudit(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function checkChapterPublishAuditAutocommit(): void
    {
        $master = new class {
            public array|false|Throwable $response = ['1'];
            public int $calls = 0;
            public int $freed = 0;

            public function query(string $sql): object|false
            {
                checkChapterPublishAudit($sql === 'SELECT @@SESSION.autocommit', 'Check the master session, not a global value.');
                ++$this->calls;
                if ($this->response instanceof Throwable) {
                    throw $this->response;
                }
                return $this->response === false ? false : new class ($this, $this->response) {
                    public function __construct(private object $master, private array $row) {}
                    public function fetch_row(): array { return $this->row; }
                    public function free(): void { ++$this->master->freed; }
                };
            }
        };
        $job = new class extends ShChapterPublishJobDatabase {
            public function setSession(?object $master, bool $begin): void
            {
                $this->master = $master;
                $this->begin = $begin;
            }
        };
        checkChapterPublishAudit(!$job->publicationWritesWereAutocommitted(), 'An unopened master cannot establish a commit.');
        $job->setSession($master, true);
        checkChapterPublishAudit(!$job->publicationWritesWereAutocommitted() && $master->calls === 0,
            'An open legacy transaction must not emit a publication success.');
        $job->setSession($master, false);
        checkChapterPublishAudit($job->publicationWritesWereAutocommitted(), 'Session-level autocommit=1 confirms publication.');
        foreach ([['0'], [], false, new RuntimeException('fixture-private-check-error')] as $outcome) {
            $master->response = $outcome;
            checkChapterPublishAudit(!$job->publicationWritesWereAutocommitted(), 'Unconfirmed session state must suppress publication audit.');
        }
        checkChapterPublishAudit($master->calls === 5 && $master->freed === 3, 'Free every session check result.');
    }

    final class ChapterPublishAuditFixtureRows
    {
        private array $rows;

        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function fetch_assoc(): ?array
        {
            return array_shift($this->rows);
        }

        public function free(): void
        {
            $this->rows = [];
        }
    }

    final class ChapterPublishAuditFixtureDb extends ShChapterPublishJobDatabase
    {
        public array $attempts = [];
        private array $candidates;
        private array $affected;

        public function __construct(array $candidates, array $affected)
        {
            $this->candidates = $candidates;
            $this->affected = $affected;
        }

        public function query(string $sql): ChapterPublishAuditFixtureRows
        {
            if ($sql === "show columns from ay_article like 'first_published_at'"
                || $sql === "show columns from ay_article like 'updated_at'") {
                return new ChapterPublishAuditFixtureRows([]);
            }
            checkChapterPublishAudit(
                strpos($sql, 'select q.xid,a.status from ay_member_add_update q') === 0,
                'Unexpected publication fixture read.'
            );
            return new ChapterPublishAuditFixtureRows($this->candidates);
        }

        public function amd(string $sql): int
        {
            if (preg_match('/^update ay_article set status=1 where xid=([0-9]+) and status=3 and /', $sql, $match)) {
                $operation = 'cas';
            } elseif (preg_match('/^delete q from ay_member_add_update q.*where q.xid=([0-9]+) and /s', $sql, $match)) {
                $operation = 'cleanup';
            } else {
                throw new RuntimeException('Unexpected publication fixture write.');
            }

            $key = $operation . ':' . $match[1];
            $this->attempts[] = $key;
            checkChapterPublishAudit(array_key_exists($key, $this->affected), 'Unscripted fixture write: ' . $key);
            $result = $this->affected[$key];
            if ($result instanceof mysqli_sql_exception) {
                throw $result;
            }
            return $result;
        }
    }

    // Keep diagnostic assertions isolated from system/FPM logs. Only the two helpers above are loaded.
    $log = tempnam(sys_get_temp_dir(), 'sh-chapter-audit-');
    checkChapterPublishAudit($log !== false, 'Could not create fixture diagnostic capture.');
    $previousLog = ini_get('error_log');
    try {
        checkChapterPublishAudit(ini_set('error_log', $log) !== false, 'Could not set fixture diagnostic capture.');
        checkChapterPublishAuditAutocommit();
        $fixtureTime = '2026-12-25 12:00:00';
        $db = new ChapterPublishAuditFixtureDb([
            ['xid' => '101', 'status' => '3'], // CAS changed the chapter.
            ['xid' => '102', 'status' => '3'], // A competing publisher won after the read.
            ['xid' => '103', 'status' => '1'], // Already public: only remove appointments.
            ['xid' => '104', 'status' => null], // Orphan: only remove appointments.
            ['xid' => '105', 'status' => '3'], // CAS threw before confirming a change.
            ['xid' => '106', 'status' => '3'], // CAS succeeded, then cleanup failed.
            ['xid' => '107', 'status' => '3'], // Next eligible chapter still runs.
        ], [
            'cas:101' => 1, 'cleanup:101' => 1,
            'cas:102' => 0, 'cleanup:102' => 1,
            'cleanup:103' => 1, 'cleanup:104' => 1,
            'cas:105' => new mysqli_sql_exception('fixture-private-db-message', 1205),
            'cas:106' => 1, 'cleanup:106' => new mysqli_sql_exception('fixture-private-db-message', 1213),
            'cas:107' => 1, 'cleanup:107' => 1,
        ]);
        $published = sh_chapter_run_publish_job($db, $fixtureTime);
        checkChapterPublishAudit($published === [101, 106, 107], 'Only confirmed CAS changes should be returned.');
        checkChapterPublishAudit($db->attempts === [
            'cas:101', 'cleanup:101', 'cas:102', 'cleanup:102', 'cleanup:103', 'cleanup:104',
            'cas:105', 'cas:106', 'cleanup:106', 'cas:107', 'cleanup:107',
        ], 'A candidate race, a cleanup-only row, or an SQL failure changed job control flow.');

        $batches = [];
        $collect = static function (array $events) use (&$batches): void {
            $batches[] = $events;
        };
        sh_chapter_audit_publications([], true, $collect);
        sh_chapter_audit_publications($published, false, $collect);
        checkChapterPublishAudit($batches === [], 'Empty or non-autocommit results must not reach the sink.');

        sh_chapter_audit_publications($published, true, $collect);
        checkChapterPublishAudit(
            count($batches) === 1 && array_column($batches[0], 'object_id') === ['101', '106', '107'],
            'Audit IDs must be the exact confirmed CAS chapter IDs as strings.'
        );
        foreach ($batches[0] as $event) {
            $xid = $event['object_id'];
            $expected = [
                'actor_type' => 'system',
                'actor_id' => 'scheduled_chapter_publisher',
                'actor_label' => '章节定时发布任务',
                'actor_roles' => ['system'],
                'action' => 'chapter.scheduled_published',
                'object_type' => 'chapter',
                'object_id' => $xid,
                'object_label' => '章节#' . $xid,
                'source' => 'system',
                'result' => 'success',
                'description' => '定时发布任务公开了已审核的预约章节。',
                'before' => ['status' => 3],
                'after' => ['status' => 1],
            ];
            ksort($event);
            ksort($expected);
            checkChapterPublishAudit($event === $expected, 'Publication audit payload must include only the safe projection.');
        }

        $bulkCandidates = [];
        $bulkAffected = [];
        foreach (range(201, 301) as $xid) {
            $bulkCandidates[] = ['xid' => (string) $xid, 'status' => '3'];
            $bulkAffected['cas:' . $xid] = 1;
            $bulkAffected['cleanup:' . $xid] = 1;
        }
        $bulkDb = new ChapterPublishAuditFixtureDb($bulkCandidates, $bulkAffected);
        $bulkPublished = sh_chapter_run_publish_job($bulkDb, $fixtureTime);
        checkChapterPublishAudit($bulkPublished === range(201, 301), 'Bulk fixture should report each confirmed publication.');
        $batches = [];
        sh_chapter_audit_publications($bulkPublished, true, $collect);
        checkChapterPublishAudit(array_map('count', $batches) === [50, 50, 1], 'Audit sink batches must be bounded by 50.');
        checkChapterPublishAudit(
            array_column(array_merge(...$batches), 'object_id') === array_map('strval', $bulkPublished),
            'Successful audit batches must preserve every publication ID exactly once and in order.'
        );

        $beforeFailure = $bulkPublished;
        $attemptedBatches = [];
        ob_start();
        try {
            sh_chapter_audit_publications($bulkPublished, true, static function (array $events) use (&$attemptedBatches): void {
                $attemptedBatches[] = array_column($events, 'object_id');
                if (count($attemptedBatches) === 2) {
                    throw new RuntimeException('fixture-private-audit-message');
                }
            });
        } finally {
            $auditOutput = ob_get_clean();
        }
        checkChapterPublishAudit(
            $attemptedBatches === [array_map('strval', range(201, 250)), array_map('strval', range(251, 300))],
            'Do not retry an uncertain audit write or attempt later audit batches after failure.'
        );
        checkChapterPublishAudit(
            $bulkPublished === $beforeFailure && $auditOutput === '',
            'An audit failure must neither change the publication result nor contaminate its output.'
        );

        $diagnostics = file_get_contents($log);
        checkChapterPublishAudit(
            is_string($diagnostics)
                && strpos($diagnostics, '定时章节处理失败 xid=105，MySQL 错误码 1205') !== false
                && strpos($diagnostics, '定时章节处理失败 xid=106，MySQL 错误码 1213') !== false
                && substr_count($diagnostics, '定时章节发布审计跳过：旧连接未确认自动提交。') === 1
                && substr_count($diagnostics, '定时章节发布审计写入失败：RuntimeException。') === 1
                && strpos($diagnostics, 'fixture-private-') === false,
            'Expected distinct, sanitized diagnostics for job errors, non-autocommit, and audit errors.'
        );
    } finally {
        ini_set('error_log', is_string($previousLog) ? $previousLog : '');
        unlink($log);
    }

    echo "PASS: scheduled chapter publication audit (DB-free)\n";
}
