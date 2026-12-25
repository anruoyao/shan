<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/apps/home/model/ClubException.php';
require_once dirname(__DIR__) . '/apps/home/model/ClubModel.php';
require_once dirname(__DIR__) . '/include/club-audit.php';

function clubAuditCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Exercise the real model transaction boundary without opening a connection. */
final class ClubAuditTransactionPdo extends PDO
{
    public bool $active = false;
    public bool $commitSucceeds = true;
    public int $commits = 0;
    public int $rollbacks = 0;

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        $this->active = true;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function commit(): bool
    {
        if ($this->commitSucceeds) {
            $this->active = false;
            $this->commits++;
        }
        return $this->commitSucceeds;
    }

    public function rollBack(): bool
    {
        $this->active = false;
        $this->rollbacks++;
        return true;
    }
}

$db = new ClubAuditTransactionPdo();
$model = new ClubModel($db);
$transaction = new ReflectionMethod(ClubModel::class, 'transaction');
$queue = new ReflectionMethod(ClubModel::class, 'queueAudit');
$events = [];
$model->setAuditObserver(static function (array $event) use (&$events, $db): void {
    clubAuditCheck(!$db->inTransaction() && $db->commits > 0, 'Observer ran before the business commit.');
    $events[] = $event;
});
$enqueue = static function () use ($queue, $model): void {
    $queue->invoke($model, ['id' => 7, 'ucode' => 9007], 'created', 'topic', 21, [], [
        'status' => 'visible', 'version' => 1,
    ], ['topic_id' => 21]);
};
$result = $transaction->invoke($model, static function () use ($enqueue, &$events): int {
    $enqueue();
    clubAuditCheck($events === [], 'An uncommitted event escaped the queue.');
    return 21;
});
clubAuditCheck($result === 21 && count($events) === 1, 'Committed business result or observer event was lost.');
clubAuditCheck($events[0]['actor_id'] === '9007' && $events[0]['detail']['actor_member_id'] === 7,
    'The persisted member code and primary ID must remain distinct.');

foreach (['operation_failure', 'commit_failure'] as $failure) {
    $count = count($events);
    $db->commitSucceeds = $failure !== 'commit_failure';
    try {
        $transaction->invoke($model, static function () use ($enqueue, $failure): void {
            $enqueue();
            if ($failure === 'operation_failure') {
                throw new ClubException('synthetic operation failure', 409);
            }
        });
        throw new RuntimeException('Expected a failed business operation.');
    } catch (ClubException) {
        clubAuditCheck(count($events) === $count && !$db->inTransaction(), 'Rolled-back work emitted an audit event.');
    }
}
$db->commitSucceeds = true;
$transaction->invoke($model, static fn (): int => 22);
clubAuditCheck(count($events) === 1 && $db->rollbacks === 2, 'An old rolled-back event leaked into a later commit.');

$originalErrorLog = ini_get('error_log');
ini_set('error_log', '/dev/null');
try {
    $model->setAuditObserver(static function (): void {
        throw new RuntimeException('synthetic observer failure');
    });
    clubAuditCheck($transaction->invoke($model, static function () use ($enqueue): int {
        $enqueue();
        return 23;
    }) === 23 && !$db->inTransaction(), 'Observer failure changed the committed business response.');

    $originalDsn = getenv('ADMIN_V2_AUDIT_DSN');
    putenv('ADMIN_V2_AUDIT_DSN=');
    try {
        sh_club_audit_observer('legacy_member_web')($events[0]);
    } finally {
        $originalDsn === false ? putenv('ADMIN_V2_AUDIT_DSN') : putenv('ADMIN_V2_AUDIT_DSN=' . $originalDsn);
    }
} finally {
    ini_set('error_log', is_string($originalErrorLog) ? $originalErrorLog : '');
}

$unsafe = $events[0];
$unsafe['actor_label'] = 'private actor';
$unsafe['object_label'] = 'private title';
$unsafe['before'] = ['status' => 'visible', 'version' => 1, 'body' => 'private body', 'request_key' => 'private key'];
$unsafe['after'] = ['status' => 'hidden', 'version' => 2, 'nickname' => 'private contact'];
$unsafe['detail'] += ['note' => 'private note', 'reason' => 'private reason', 'image_path' => 'private path'];
$safe = sh_club_audit_event($unsafe, 'legacy_member_app');
clubAuditCheck(!str_contains(json_encode($safe, JSON_THROW_ON_ERROR), 'private'), 'Sensitive model fields passed the event allowlist.');
clubAuditCheck($safe['source'] === 'legacy_member_app' && $safe['object_type'] === 'club_topic', 'Member event projection or source is incorrect.');
$admin = sh_club_audit_event(array_replace($events[0], [
    'actor_type' => 'legacy_admin', 'actor_id' => '1', 'action' => 'club.content.moderated',
]), 'legacy_member_web');
clubAuditCheck($admin['source'] === 'legacy_admin' && $admin['actor_label'] === '旧后台账号#1', 'Moderation identity was recorded as a member.');
foreach ([['actor_id' => '0'], ['object_type' => 'arbitrary'], ['action' => 'unknown'], ['actor_type' => 'legacy_admin']] as $invalid) {
    try {
        sh_club_audit_event(array_replace($events[0], $invalid), 'legacy_member_web');
        throw new RuntimeException('Invalid event was accepted.');
    } catch (InvalidArgumentException) {
    }
}

$model->setAuditObserver(null);
clubAuditCheck($transaction->invoke($model, static function () use ($enqueue): int {
    $enqueue();
    return 24;
}) === 24, 'Existing observer-free model calls changed behavior.');

echo "PASS club audit commit boundary, rollback, observer failure, identity, and privacy checks\n";
