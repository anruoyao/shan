<?php
declare(strict_types=1);

use Shan\AdminV2\Archive;
use Shan\AdminV2\Database;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command is CLI-only.\n");
    exit(2);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Shan\\AdminV2\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$command = $argv[1] ?? '';
try {
    if ($command === 'bootstrap-admin') {
        fwrite(STDERR, "管理员由原后台统一维护，不再创建 V2 独立账号。\n");
        exit(2);
    }

    if ($command === 'archive') {
        $jobDb = Database::connectArchive();
        $archive = new Archive($jobDb);
        $results = [];
        while (($result = $archive->archiveExpired()) !== null) {
            $results[] = $result;
        }
        recordJob($jobDb, 'archive', true, count($results));
        fwrite(STDOUT, $results ? json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n" : "No audit events are due for archival.\n");
        exit(0);
    }
    if ($command === 'verify') {
        $id = isset($argv[2]) ? (int) $argv[2] : null;
        $jobDb = Database::connectArchive();
        $results = (new Archive($jobDb))->verify($id);
        if ($id === null) recordJob($jobDb, 'verify', true, count($results));
        fwrite(STDOUT, json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        exit(0);
    }
    if ($command === 'cleanup-auth') {
        $db = Database::connect();
        $db->beginTransaction();
        $attempts = $db->exec('DELETE FROM ay_v2_login_attempts WHERE attempted_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)');
        $db->exec('DELETE FROM ay_v2_handoffs WHERE valid_until < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)');
        $tokens = $db->exec('DELETE FROM ay_v2_tokens WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY) OR revoked_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)');
        $db->commit();
        fwrite(STDOUT, "Removed {$attempts} expired login attempts and {$tokens} expired/revoked tokens. Audit events were not changed.\n");
        exit(0);
    }
    fwrite(STDERR, "Usage: php bin/admin-v2.php archive|verify [archive-id]|cleanup-auth\n");
    exit(2);
} catch (Throwable $error) {
    if (isset($jobDb) && !$jobDb->inTransaction() && ($command === 'archive' || !isset($argv[2]))) {
        recordJob($jobDb, $command, false, 0);
    }
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Command failed: ' . $error->getMessage() . "\n");
    exit(1);
}

/** Diagnostic failure cannot turn a successful retention run into a retry. */
function recordJob(PDO $db, string $job, bool $ok, int $count): void
{
    try {
        $db->prepare('INSERT INTO ay_v2_job_receipts(job,finished_at,succeeded,files_checked) VALUES(?,UTC_TIMESTAMP(6),?,?)')
            ->execute([$job,(int)$ok,$count]);
    } catch (Throwable) {
        fwrite(STDERR,"Archive job receipt unavailable; verify migration and insert privileges.\n");
    }
}
