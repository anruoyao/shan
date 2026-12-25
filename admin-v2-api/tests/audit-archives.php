<?php
declare(strict_types=1);

use Shan\AdminV2\Archive;
use Shan\AdminV2\Audit;

require dirname(__DIR__) . '/src/Archive.php';
require dirname(__DIR__) . '/src/Audit.php';

final class ArchiveMetadataFailurePdo extends PDO
{
    public function __construct(string $dsn, string $username, string $password, array $options = [])
    {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'INSERT INTO ay_v2_audit_archives')) {
            throw new RuntimeException('synthetic metadata failure');
        }
        return parent::prepare($query, $options);
    }
}

function auditArchiveCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Seed historical synthetic rows in the same canonical key order as Audit::append. */
function auditArchiveSeedExpired(PDO $db, int $count, DateTimeImmutable $firstTime): array
{
    $fieldNames = [
        'event_id', 'occurred_at', 'actor_type', 'actor_id', 'actor_label', 'actor_roles', 'action',
        'object_type', 'object_id', 'object_label', 'author_id', 'author_label', 'book_id', 'book_label',
        'source', 'result', 'description', 'before_json', 'after_json', 'detail_json', 'ip_address',
        'user_agent', 'request_id', 'previous_hash',
    ];
    $columns = implode(', ', $fieldNames) . ', event_hash';
    $placeholders = ':' . implode(', :', $fieldNames) . ', :event_hash';
    $insert = $db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
    $head = $db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');

    $db->beginTransaction();
    try {
        $chain = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        auditArchiveCheck(is_array($chain), 'Synthetic audit chain sentinel is missing.');
        $previousHash = (string) $chain['last_hash'];
        $firstId = 0;
        $lastId = 0;

        for ($sequence = 1; $sequence <= $count; $sequence++) {
            $fields = [
                'event_id' => bin2hex(random_bytes(16)),
                'occurred_at' => $firstTime->modify('+' . ($sequence - 1) . ' microseconds')->format('Y-m-d H:i:s.u'),
                'actor_type' => 'system',
                'actor_id' => 'archive_fixture',
                'actor_label' => '归档合成测试',
                'actor_roles' => '["system"]',
                'action' => 'archive.fixture.expired',
                'object_type' => 'fixture',
                'object_id' => (string) $sequence,
                'object_label' => 'synthetic-expired-' . $sequence,
                'author_id' => '',
                'author_label' => '',
                'book_id' => '',
                'book_label' => '',
                'source' => 'archive_fixture',
                'result' => 'success',
                'description' => 'Synthetic expired event for archive integration test.',
                'before_json' => 'null',
                'after_json' => 'null',
                'detail_json' => json_encode(['sequence' => $sequence], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'ip_address' => '127.0.0.1',
                'user_agent' => '',
                'request_id' => bin2hex(random_bytes(16)),
                'previous_hash' => $previousHash,
            ];
            $canonical = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $eventHash = hash('sha256', $previousHash . "\n" . $canonical);
            $insert->execute($fields + ['event_hash' => $eventHash]);
            $id = (int) $db->lastInsertId();
            auditArchiveCheck($id > 0, 'Synthetic event insert did not produce an ID.');
            $head->execute(['id' => $id, 'hash' => $eventHash]);
            auditArchiveCheck($head->rowCount() === 1, 'Synthetic event did not advance the audit chain sentinel.');
            $firstId = $firstId ?: $id;
            $lastId = $id;
            $previousHash = $eventHash;
        }

        $db->commit();
        return [$firstId, $lastId, $previousHash];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function auditArchiveReadGzip(string $path, int $expectedCount, string $generatedMarker): array
{
    $gzip = gzopen($path, 'rb');
    auditArchiveCheck($gzip !== false, 'Archive gzip file could not be opened.');
    $events = [];
    try {
        while (($line = gzgets($gzip)) !== false) {
            auditArchiveCheck(!str_contains($line, $generatedMarker), 'Generated column value leaked into NDJSON.');
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            auditArchiveCheck(is_array($event) && !array_key_exists('generated_fixture_value', $event), 'Generated column key leaked into NDJSON.');
            $events[] = $event;
        }
    } finally {
        gzclose($gzip);
    }
    auditArchiveCheck(count($events) === $expectedCount, 'Archive NDJSON event count did not match the batch size.');
    return $events;
}

function auditArchiveRemoveOwnedDirectory(string $directory, string $expectedRealPath, string $temporaryRoot): void
{
    $realPath = realpath($directory);
    auditArchiveCheck(
        $realPath !== false && $realPath === $expectedRealPath && dirname($realPath) === $temporaryRoot
            && str_starts_with(basename($realPath), 'shbook-audit-archives-'),
        'Refusing to clean an archive directory whose realpath is not the owned private temporary path.'
    );
    foreach (scandir($realPath) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $realPath . DIRECTORY_SEPARATOR . $entry;
        $pathReal = realpath($path);
        auditArchiveCheck(
            $pathReal !== false && $pathReal === $path && dirname($pathReal) === $realPath && is_file($pathReal),
            'Refusing to remove an unexpected archive fixture path.'
        );
        auditArchiveCheck(unlink($pathReal), 'Could not remove an owned synthetic archive file.');
    }
    auditArchiveCheck(rmdir($realPath), 'Could not remove the owned private archive directory.');
}

$schemaName = 'not-created';
$archiveDirectory = '';
$archiveDirectoryReal = '';
$temporaryRoot = realpath(sys_get_temp_dir());

try {
    $baseDsn = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
    if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
        || getenv('ADMIN_V2_DSN') !== $baseDsn) {
        throw new RuntimeException('Archive fixture isolation guard is missing or does not match the approved localhost test schema.');
    }
    $adminUser = 'root';
    $adminPassword = getenv('MYSQL_ROOT_PASSWORD');
    if (!is_string($adminPassword)) {
        throw new RuntimeException('Archive fixture test credentials are unavailable.');
    }
    auditArchiveCheck(is_string($temporaryRoot) && $temporaryRoot !== '', 'Could not resolve the system temporary directory.');

    $baseDb = new PDO($baseDsn, $adminUser, $adminPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);

    $schemaName = 'shan_admin_v2_test_archives_' . bin2hex(random_bytes(8));
    auditArchiveCheck(
        preg_match('/\Ashan_admin_v2_test_archives_[a-f0-9]{16}\z/D', $schemaName) === 1,
        'Generated archive test schema name is outside the allowlisted shape.'
    );
    $exists = $baseDb->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :schema');
    $exists->execute(['schema' => $schemaName]);
    auditArchiveCheck((int) $exists->fetchColumn() === 0, 'Random archive test schema already exists; refusing to use it.');
    $baseDb->exec('CREATE DATABASE `' . $schemaName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    $testDsn = 'mysql:host=127.0.0.1;port=13306;dbname=' . $schemaName . ';charset=utf8mb4';
    $dbOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ];
    $db = new PDO($testDsn, $adminUser, $adminPassword, $dbOptions);

    $db->exec(
        'CREATE TABLE ay_v2_audit_chain (
            id TINYINT UNSIGNED NOT NULL,
            last_event_id BIGINT UNSIGNED NULL,
            last_hash CHAR(64) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $db->exec(
        "CREATE TABLE ay_v2_audit_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id CHAR(32) NOT NULL,
            occurred_at DATETIME(6) NOT NULL,
            actor_type VARCHAR(24) NOT NULL,
            actor_id VARCHAR(64) NOT NULL DEFAULT '',
            actor_label VARCHAR(160) NOT NULL,
            actor_roles LONGTEXT NOT NULL,
            action VARCHAR(100) NOT NULL,
            object_type VARCHAR(64) NOT NULL DEFAULT '',
            object_id VARCHAR(100) NOT NULL DEFAULT '',
            object_label VARCHAR(255) NOT NULL DEFAULT '',
            author_id VARCHAR(100) NOT NULL DEFAULT '',
            author_label VARCHAR(160) NOT NULL DEFAULT '',
            book_id VARCHAR(100) NOT NULL DEFAULT '',
            book_label VARCHAR(255) NOT NULL DEFAULT '',
            source VARCHAR(32) NOT NULL,
            result VARCHAR(16) NOT NULL,
            description VARCHAR(1000) NOT NULL,
            before_json LONGTEXT NULL,
            after_json LONGTEXT NULL,
            detail_json LONGTEXT NOT NULL,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            user_agent VARCHAR(500) NOT NULL DEFAULT '',
            request_id CHAR(32) NOT NULL,
            previous_hash CHAR(64) NOT NULL,
            event_hash CHAR(64) NOT NULL,
            generated_fixture_value VARCHAR(80) GENERATED ALWAYS AS ('archive_generated_column_must_not_export') VIRTUAL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_archive_fixture_event_id (event_id),
            UNIQUE KEY uq_archive_fixture_event_hash (event_hash),
            KEY ix_archive_fixture_time (occurred_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->exec(
        'CREATE TABLE ay_v2_audit_archives (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            period_start DATETIME(6) NOT NULL,
            period_end DATETIME(6) NOT NULL,
            event_count BIGINT UNSIGNED NOT NULL,
            first_event_id BIGINT UNSIGNED NOT NULL,
            last_event_id BIGINT UNSIGNED NOT NULL,
            first_previous_hash CHAR(64) NOT NULL,
            last_event_hash CHAR(64) NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_archive_fixture_period (period_start, period_end),
            KEY ix_archive_fixture_end (period_end)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $genesisHash = str_repeat('0', 64);
    $sentinel = $db->prepare(
        'INSERT INTO ay_v2_audit_chain (id, last_event_id, last_hash, updated_at)
         VALUES (1, NULL, :hash, UTC_TIMESTAMP(6))'
    );
    $sentinel->execute(['hash' => $genesisHash]);

    $archiveDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'shbook-audit-archives-' . bin2hex(random_bytes(8));
    auditArchiveCheck(!file_exists($archiveDirectory), 'Random private archive directory already exists.');
    auditArchiveCheck(mkdir($archiveDirectory, 0700), 'Could not create private synthetic archive directory.');
    $archiveDirectoryReal = realpath($archiveDirectory) ?: '';
    auditArchiveCheck(
        $archiveDirectoryReal === $archiveDirectory && dirname($archiveDirectoryReal) === $temporaryRoot
            && (fileperms($archiveDirectoryReal) & 0077) === 0,
        'Private archive directory realpath or permissions are unsafe.'
    );
    putenv('ADMIN_V2_ARCHIVE_DIR=' . $archiveDirectoryReal);
    putenv('ADMIN_V2_ARCHIVE_GROUP_READ');

    $expiredBase = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-4 months');
    [$firstExpiredId, $lastExpiredId] = auditArchiveSeedExpired($db, 501, $expiredBase);
    $audit = new Audit($db);
    $activeId = $audit->append([
        'actor_type' => 'system',
        'actor_id' => 'archive_fixture',
        'actor_label' => '归档活动哨兵',
        'actor_roles' => ['system'],
        'action' => 'archive.fixture.active_sentinel',
        'object_type' => 'fixture',
        'object_id' => 'active-sentinel',
        'object_label' => 'active-sentinel',
        'source' => 'archive_fixture',
        'result' => 'success',
        'description' => 'Synthetic active event retained by archive fixture.',
        'detail' => ['active_sentinel' => true],
    ]);
    auditArchiveCheck($activeId > $lastExpiredId, 'Actual Audit append did not follow the 501 historical fixture rows.');
    $generated = $db->query('SELECT generated_fixture_value FROM ay_v2_audit_events WHERE id = ' . $firstExpiredId)->fetchColumn();
    auditArchiveCheck($generated === 'archive_generated_column_must_not_export', 'Synthetic generated column was not created as expected.');

    $failingDb = new ArchiveMetadataFailurePdo($testDsn, $adminUser, $adminPassword, $dbOptions);
    $failureThrown = false;
    try {
        (new Archive($failingDb))->archiveExpired();
    } catch (RuntimeException $error) {
        $failureThrown = $error->getMessage() === 'synthetic metadata failure';
    }
    auditArchiveCheck($failureThrown, 'Synthetic archive metadata failure was not injected at the intended boundary.');
    auditArchiveCheck(!$failingDb->inTransaction(), 'Archive metadata failure left a transaction open.');
    auditArchiveCheck((int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_archives')->fetchColumn() === 0, 'Failed archive wrote metadata despite rollback.');
    auditArchiveCheck((int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn() === 502, 'Failed archive did not preserve all 502 active/history events.');
    auditArchiveCheck(count(array_diff(scandir($archiveDirectoryReal) ?: [], ['.', '..'])) === 0, 'Failed archive left an orphan file in the owned directory.');

    $archive = new Archive($db);
    $firstArchive = $archive->archiveExpired();
    auditArchiveCheck(is_array($firstArchive) && (int) $firstArchive['events'] === 500, 'First archive call did not process exactly 500 expired events.');
    auditArchiveCheck((int) $firstArchive['id'] > 0 && is_string($firstArchive['file']), 'First archive metadata is incomplete.');
    $firstArchivePath = $archiveDirectoryReal . DIRECTORY_SEPARATOR . $firstArchive['file'];
    $firstMode = fileperms($firstArchivePath);
    auditArchiveCheck(is_int($firstMode) && ($firstMode & 0777) === 0600, 'First gzip file mode is not exactly 0600.');
    $firstEvents = auditArchiveReadGzip($firstArchivePath, 500, 'archive_generated_column_must_not_export');
    auditArchiveCheck((int) $firstEvents[0]['id'] === $firstExpiredId, 'First archive did not start at the first synthetic event.');

    $firstDownload = $archive->fileForDownload((int) $firstArchive['id']);
    auditArchiveCheck(is_resource($firstDownload['handle']), 'Archive download handle was not returned.');
    $downloadBytes = stream_get_contents($firstDownload['handle']);
    fclose($firstDownload['handle']);
    auditArchiveCheck(
        is_string($downloadBytes) && strlen($downloadBytes) === (int) $firstDownload['size']
            && hash_equals((string) $firstDownload['sha256'], hash('sha256', $downloadBytes)),
        'Archive download handle did not return the verified gzip bytes.'
    );

    putenv('ADMIN_V2_ARCHIVE_GROUP_READ=1');
    auditArchiveCheck(chmod($archiveDirectoryReal, 0750), 'Could not set the fixture directory group mode.');
    try {
        $archive->archiveExpired();
        throw new RuntimeException('Shared writer unexpectedly used a directory without inherited group.');
    } catch (RuntimeException $error) {
        auditArchiveCheck(str_contains($error->getMessage(), 'inherited group'), 'Shared writer must require setgid before archiving.');
    }
    auditArchiveCheck(chmod($archiveDirectoryReal, 02750), 'Could not set the fixture archive group inheritance.');
    $secondArchive = $archive->archiveExpired();
    auditArchiveCheck(is_array($secondArchive) && (int) $secondArchive['events'] === 1, 'Second archive call did not process the remaining single expired event.');
    $secondArchivePath = $archiveDirectoryReal . DIRECTORY_SEPARATOR . $secondArchive['file'];
    $secondMode = fileperms($secondArchivePath);
    auditArchiveCheck(is_int($secondMode) && ($secondMode & 0777) === 0640, 'Shared gzip file mode is not exactly 0640.');
    $secondEvents = auditArchiveReadGzip($secondArchivePath, 1, 'archive_generated_column_must_not_export');
    auditArchiveCheck((int) $secondEvents[0]['id'] === $lastExpiredId, 'Second archive did not contain only the 501st expired event.');
    auditArchiveCheck($archive->archiveExpired() === null, 'Archive did not stop after expired rows were exhausted.');

    $verified = $archive->verify();
    auditArchiveCheck(count($verified) === 2 && $verified[0]['verified'] === true && $verified[1]['verified'] === true, 'Both archive metadata records did not verify.');
    auditArchiveCheck(chmod($archiveDirectoryReal, 02550), 'Could not emulate a read-only archive directory.');
    try {
        $readOnlyDownload = $archive->fileForDownload((int) $secondArchive['id']);
        auditArchiveCheck(is_resource($readOnlyDownload['handle']), 'Read-only archive directory did not allow verified downloads.');
        fclose($readOnlyDownload['handle']);
    } finally {
        chmod($archiveDirectoryReal, 02750);
    }
    auditArchiveCheck(chmod($secondArchivePath, 0660), 'Could not prepare an unsafe group-writable archive fixture.');
    try {
        $archive->verify();
        throw new RuntimeException('Expected verification to reject a group-writable gzip.');
    } catch (RuntimeException $error) {
        auditArchiveCheck(str_contains($error->getMessage(), 'unsafe permissions'), 'Archive verification accepted group-writable storage.');
    } finally {
        chmod($secondArchivePath, 0640);
    }
    $remaining = $db->query('SELECT id, action FROM ay_v2_audit_events')->fetchAll();
    auditArchiveCheck(count($remaining) === 1 && (int) $remaining[0]['id'] === $activeId, 'The single active event was not retained after both archive batches.');
    auditArchiveCheck((string) $remaining[0]['action'] === 'archive.fixture.active_sentinel', 'The retained active sentinel event changed unexpectedly.');

    $originalArchiveBytes = file_get_contents($firstArchivePath);
    auditArchiveCheck(is_string($originalArchiveBytes) && $originalArchiveBytes !== '', 'Could not snapshot owned gzip file for tamper check.');
    auditArchiveCheck(file_put_contents($firstArchivePath, $originalArchiveBytes . 'tampered') === strlen($originalArchiveBytes) + 8, 'Could not create synthetic archive tampering.');
    $tamperRejected = false;
    try {
        $archive->verify((int) $firstArchive['id']);
    } catch (RuntimeException $error) {
        $tamperRejected = str_contains($error->getMessage(), 'checksum does not match');
    } finally {
        auditArchiveCheck(file_put_contents($firstArchivePath, $originalArchiveBytes) === strlen($originalArchiveBytes), 'Could not restore the original owned gzip file after tamper check.');
    }
    auditArchiveCheck($tamperRejected, 'Archive verification did not reject modified gzip bytes.');
    auditArchiveCheck(count($archive->verify()) === 2, 'Archive verification did not recover after restoring the original gzip file.');

    fwrite(STDOUT, "PASS audit archive failure recovery, 500+1 batches, shared read-only download, active retention, NDJSON projection, verify/tamper schema={$schemaName}\n");
} catch (Throwable $error) {
    $class = get_class($error);
    $message = $error instanceof PDOException ? 'database operation failed' : $error->getMessage();
    fwrite(STDERR, 'ERROR audit archive fixture schema=' . $schemaName . ' class=' . $class . ' message=' . $message . "\n");
    exit(1);
} finally {
    if ($archiveDirectory !== '' && $archiveDirectoryReal !== '') {
        try {
            auditArchiveRemoveOwnedDirectory($archiveDirectory, $archiveDirectoryReal, (string) $temporaryRoot);
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, 'ERROR private archive fixture cleanup refused: ' . get_class($cleanupError) . "\n");
        }
    }
}
