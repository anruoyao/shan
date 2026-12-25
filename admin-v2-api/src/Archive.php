<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use RuntimeException;

final class Archive
{
    private const HASH_FIELDS = [
        'event_id', 'occurred_at', 'actor_type', 'actor_id', 'actor_label', 'actor_roles', 'action',
        'object_type', 'object_id', 'object_label', 'author_id', 'author_label', 'book_id', 'book_label',
        'source', 'result', 'description', 'before_json', 'after_json', 'detail_json', 'ip_address',
        'user_agent', 'request_id', 'previous_hash',
    ];

    public function __construct(private PDO $db)
    {
    }

    /** Archive at most 500 aged events per invocation to bound memory and lock time. */
    public function archiveExpired(): ?array
    {
        $directory = $this->directory(forWrite: true);
        $temporary = null;
        $finalPath = null;
        $fileName = null;
        $committed = false;
        $this->db->beginTransaction();
        try {
            // Serializes archival with all appends, which lock the same chain-head row.
            $head = $this->db->query('SELECT id FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
            if (!$head) {
                throw new RuntimeException('Audit chain head row is missing; refusing to archive without its lock.');
            }
            $columns = 'id, ' . implode(', ', self::HASH_FIELDS) . ', event_hash';
            $events = $this->db->query(
                'SELECT ' . $columns . ' FROM ay_v2_audit_events
                 WHERE occurred_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MONTH)
                 ORDER BY id ASC LIMIT 500'
            )->fetchAll();
            if (!$events) {
                $this->db->commit();
                return null;
            }
            $this->assertInternalChain($events);
            $this->assertPreviousArchiveBoundary($events[0]);

            $first = $events[0];
            $last = $events[count($events) - 1];
            $fileName = sprintf('audit_%s_%s_%s.jsonl.gz', preg_replace('/[^0-9]/', '', (string) $first['occurred_at']), preg_replace('/[^0-9]/', '', (string) $last['occurred_at']), bin2hex(random_bytes(6)));
            $temporary = $directory . DIRECTORY_SEPARATOR . '.' . $fileName . '.tmp';
            $finalPath = $directory . DIRECTORY_SEPARATOR . $fileName;
            $gzip = gzopen($temporary, 'wb9');
            if ($gzip === false) {
                throw new RuntimeException('Cannot create compressed audit archive.');
            }
            try {
                foreach ($events as $event) {
                    $line = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
                    if (gzwrite($gzip, $line) !== strlen($line)) {
                        throw new RuntimeException('Could not write the complete compressed audit archive.');
                    }
                }
            } catch (\Throwable $error) {
                gzclose($gzip);
                throw $error;
            }
            if (!gzclose($gzip)) {
                throw new RuntimeException('Could not finalize the compressed audit archive.');
            }
            $mode = $this->groupReadable() ? 0640 : 0600;
            $permissions = chmod($temporary, $mode) ? fileperms($temporary) : false;
            if (!is_int($permissions) || ($permissions & 0777) !== $mode) {
                throw new RuntimeException('Could not set the restricted audit archive permissions.');
            }
            $verified = $this->inspectGzip($temporary);
            if ($verified['count'] !== count($events)
                || (int) $verified['first']['id'] !== (int) $first['id']
                || (int) $verified['last']['id'] !== (int) $last['id']
                || !hash_equals((string) $verified['first']['previous_hash'], (string) $first['previous_hash'])
                || !hash_equals((string) $verified['last']['event_hash'], (string) $last['event_hash'])) {
                throw new RuntimeException('Compressed audit archive did not pass read-back verification.');
            }
            if (!rename($temporary, $finalPath)) {
                throw new RuntimeException('Could not atomically publish the audit archive.');
            }
            $temporary = null;
            $sha256 = hash_file('sha256', $finalPath);
            if (!is_string($sha256)) {
                throw new RuntimeException('Could not calculate archive checksum.');
            }

            $metadata = $this->db->prepare(
                'INSERT INTO ay_v2_audit_archives
                 (period_start, period_end, event_count, first_event_id, last_event_id, first_previous_hash, last_event_hash, file_name, sha256, created_at)
                 VALUES (:period_start, :period_end, :event_count, :first_event_id, :last_event_id, :first_previous_hash, :last_event_hash, :file_name, :sha256, UTC_TIMESTAMP(6))'
            );
            $metadata->execute([
                'period_start' => $first['occurred_at'], 'period_end' => $last['occurred_at'], 'event_count' => count($events),
                'first_event_id' => $first['id'], 'last_event_id' => $last['id'],
                'first_previous_hash' => $first['previous_hash'], 'last_event_hash' => $last['event_hash'],
                'file_name' => $fileName, 'sha256' => $sha256,
            ]);
            $archiveId = (int) $this->db->lastInsertId();
            $delete = $this->db->prepare('DELETE FROM ay_v2_audit_events WHERE id BETWEEN :first AND :last AND occurred_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MONTH)');
            $delete->execute(['first' => $first['id'], 'last' => $last['id']]);
            if ($delete->rowCount() !== count($events)) {
                throw new RuntimeException('Audit event count changed during archival; transaction rolled back.');
            }
            $this->db->commit();
            $committed = true;
            return ['id' => $archiveId, 'file' => $fileName, 'events' => count($events), 'sha256' => $sha256];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
            if (!$committed && is_string($finalPath) && is_file($finalPath)) {
                try {
                    $reference = $this->db->prepare('SELECT 1 FROM ay_v2_audit_archives WHERE file_name = :file_name LIMIT 1');
                    $reference->execute(['file_name' => $fileName]);
                    if (!$reference->fetchColumn()) {
                        @unlink($finalPath);
                    }
                } catch (\Throwable) {
                    // Preserve an unclassified file rather than risk deleting a committed archive.
                }
            }
            throw $error;
        }
    }

    public function verify(?int $id = null): array
    {
        $statement = $id === null
            ? $this->db->query('SELECT * FROM ay_v2_audit_archives ORDER BY last_event_id, id')
            : $this->db->prepare(
                'SELECT * FROM ay_v2_audit_archives
                 WHERE last_event_id <= (SELECT last_event_id FROM ay_v2_audit_archives WHERE id = :id)
                 ORDER BY last_event_id, id'
            );
        if ($id !== null) {
            $statement->execute(['id' => $id]);
        }
        $archives = $statement->fetchAll();
        $results = [];
        $expectedPreviousHash = str_repeat('0', 64);
        $previousLastId = 0;
        foreach ($archives as $metadata) {
            $path = $this->archivePath((string) $metadata['file_name']);
            $actualSha = hash_file('sha256', $path);
            if (!is_string($actualSha) || !hash_equals((string) $metadata['sha256'], $actualSha)) {
                throw new RuntimeException('Archive ' . $metadata['id'] . ' is missing or its compressed-file checksum does not match.');
            }
            $contents = $this->inspectGzip($path, (string) $metadata['id']);
            $first = $contents['first'];
            $last = $contents['last'];
            if ($contents['count'] !== (int) $metadata['event_count'] || !$first || !$last
                || (int) $first['id'] !== (int) $metadata['first_event_id']
                || (int) $last['id'] !== (int) $metadata['last_event_id']
                || (int) $first['id'] <= $previousLastId
                || !hash_equals($expectedPreviousHash, (string) $first['previous_hash'])
                || !hash_equals((string) $metadata['first_previous_hash'], (string) $first['previous_hash'])
                || !hash_equals((string) $metadata['last_event_hash'], (string) $last['event_hash'])
                || (string) $metadata['period_start'] !== (string) $first['occurred_at']
                || (string) $metadata['period_end'] !== (string) $last['occurred_at']) {
                throw new RuntimeException('Archive ' . $metadata['id'] . ' boundary metadata does not match its contents.');
            }
            $previousLastId = (int) $last['id'];
            $expectedPreviousHash = (string) $last['event_hash'];
            if ($id === null || (int) $metadata['id'] === $id) {
                $results[] = ['id' => (int) $metadata['id'], 'events' => $contents['count'], 'sha256' => $actualSha, 'verified' => true];
            }
        }
        return $results;
    }

    public function fileForDownload(int $id): array
    {
        $query = $this->db->prepare('SELECT id, file_name, sha256 FROM ay_v2_audit_archives WHERE id = :id');
        $query->execute(['id' => $id]);
        $metadata = $query->fetch();
        if (!$metadata) {
            throw new HttpException(404, '审计归档不存在。');
        }
        $this->verify($id);
        $path = $this->archivePath((string) $metadata['file_name']);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not open the verified archive for download.');
        }
        $stat = fstat($handle);
        $pathStat = lstat($path);
        if ($stat === false || $pathStat === false || ($pathStat['mode'] & 0170000) !== 0100000
            || $stat['dev'] !== $pathStat['dev'] || $stat['ino'] !== $pathStat['ino']) {
            fclose($handle);
            throw new RuntimeException('Archive changed while preparing download.');
        }
        $hashContext = hash_init('sha256');
        $hashedBytes = hash_update_stream($hashContext, $handle);
        $actualSha = hash_final($hashContext);
        if ($hashedBytes !== (int) $stat['size'] || !hash_equals((string) $metadata['sha256'], $actualSha) || fseek($handle, 0) !== 0) {
            fclose($handle);
            throw new RuntimeException('Archive changed after verification.');
        }
        return ['handle' => $handle, 'size' => (int) $stat['size'], 'file_name' => (string) $metadata['file_name'], 'sha256' => (string) $metadata['sha256']];
    }

    /** Fully read, decompress, CRC-check and validate a bounded JSONL archive. */
    private function inspectGzip(string $path, ?string $archiveId = null): array
    {
        $gzip = gzopen($path, 'rb');
        if ($gzip === false) {
            throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' is not a readable gzip file.');
        }
        $warning = null;
        $count = 0;
        $uncompressedBytes = 0;
        $first = null;
        $last = null;
        $previousEventHash = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            if (error_reporting() & $severity) {
                $warning = $message;
                return true;
            }
            return false;
        });
        try {
            while (true) {
                $line = gzgets($gzip, 131073);
                if ($line === false) {
                    if (gzeof($gzip)) {
                        break;
                    }
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' could not be fully decompressed.');
                }
                $lineLength = strlen($line);
                if ($lineLength === 0 || ($lineLength >= 131072 && !str_ends_with($line, "\n"))) {
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' contains an oversized or incomplete line.');
                }
                $uncompressedBytes += $lineLength;
                if ($uncompressedBytes > 80 * 1024 * 1024 || !str_ends_with($line, "\n")) {
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' exceeds read-back limits or has a truncated record.');
                }
                $event = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($event) || !$this->validEvent($event)) {
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' contains an invalid event record.');
                }
                if ($previousEventHash !== null && !hash_equals($previousEventHash, (string) $event['previous_hash'])) {
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' has a broken internal event chain.');
                }
                $previousEventHash = (string) $event['event_hash'];
                $first ??= $event;
                $last = $event;
                $count++;
                if ($count > 500) {
                    throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' exceeds the event-count limit.');
                }
            }
        } finally {
            $closed = gzclose($gzip);
            restore_error_handler();
        }
        if (!$closed || $warning !== null) {
            throw new RuntimeException('Archive ' . ($archiveId ?? 'being created') . ' failed gzip integrity checks.');
        }
        return ['count' => $count, 'first' => $first, 'last' => $last];
    }

    private function assertInternalChain(array $events): void
    {
        $previous = null;
        foreach ($events as $event) {
            if (!$this->validEvent($event)) {
                throw new RuntimeException('Refusing to archive an event with an invalid hash.');
            }
            if ($previous !== null && !hash_equals($previous, (string) $event['previous_hash'])) {
                throw new RuntimeException('Refusing to archive a broken audit chain.');
            }
            $previous = (string) $event['event_hash'];
        }
    }

    private function assertPreviousArchiveBoundary(array $firstEvent): void
    {
        $query = $this->db->prepare('SELECT last_event_id, last_event_hash FROM ay_v2_audit_archives WHERE last_event_id < :id ORDER BY last_event_id DESC LIMIT 1');
        $query->execute(['id' => $firstEvent['id']]);
        $previousArchive = $query->fetch();
        $expected = $previousArchive ? (string) $previousArchive['last_event_hash'] : str_repeat('0', 64);
        if (!hash_equals($expected, (string) $firstEvent['previous_hash'])) {
            throw new RuntimeException('The first event does not connect to the preceding archive or genesis hash.');
        }
    }

    private function validEvent(array $event): bool
    {
        foreach (self::HASH_FIELDS as $field) {
            if (!array_key_exists($field, $event)) {
                return false;
            }
        }
        $fields = [];
        foreach (self::HASH_FIELDS as $field) {
            $fields[$field] = $event[$field] === null ? null : (string) $event[$field];
        }
        $canonical = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $expected = hash('sha256', (string) $event['previous_hash'] . "\n" . $canonical);
        return isset($event['event_hash']) && hash_equals((string) $event['event_hash'], $expected);
    }

    private function groupReadable(): bool
    {
        return getenv('ADMIN_V2_ARCHIVE_GROUP_READ') === '1';
    }

    private function directory(bool $forWrite = false): string
    {
        $directory = getenv('ADMIN_V2_ARCHIVE_DIR') ?: dirname(__DIR__) . '/var/audit-archives';
        $shared = $this->groupReadable();
        if ($forWrite && !$shared && !is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create audit archive directory.');
        }
        $real = realpath($directory);
        $mode = $real === false ? false : fileperms($real);
        $forbidden = $shared ? 0027 : 0077; // Never allow group writes or world access.
        if ($real === false || !is_dir($real) || $mode === false || ($mode & $forbidden) !== 0
            || !is_readable($real) || !is_executable($real)) {
            throw new RuntimeException('Audit archive directory is missing or has unsafe read permissions.');
        }
        if ($forWrite && (!is_writable($real) || ($shared && ($mode & 02000) === 0))) {
            throw new RuntimeException('Audit archive writer needs a writable directory and, for shared reads, an inherited group.');
        }
        return $real;
    }

    private function archivePath(string $fileName): string
    {
        if (!preg_match('/\A[a-zA-Z0-9_.-]+\.jsonl\.gz\z/D', $fileName)) {
            throw new RuntimeException('Invalid archive file name in metadata.');
        }
        $path = $this->directory() . DIRECTORY_SEPARATOR . $fileName;
        $stat = @lstat($path);
        $forbidden = $this->groupReadable() ? 0037 : 0077;
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & $forbidden) !== 0) {
            throw new RuntimeException('Archive path is missing, is not a regular file, or has unsafe permissions.');
        }
        return $path;
    }
}
