<?php
declare(strict_types=1);

/** Record only the chapter IDs returned by the publication job's successful status CAS. */
function sh_chapter_audit_publications(array $published, bool $autocommit, ?callable $appendBatch = null): void
{
    if (!$published) {
        return;
    }
    if (!$autocommit) {
        error_log('定时章节发布审计跳过：旧连接未确认自动提交。');
        return;
    }

    try {
        foreach (array_chunk($published, 50) as $ids) {
            $events = [];
            foreach ($ids as $xid) {
                if (!is_int($xid) || $xid <= 0) {
                    continue;
                }
                $events[] = [
                    'actor_type' => 'system',
                    'actor_id' => 'scheduled_chapter_publisher',
                    'actor_label' => '章节定时发布任务',
                    'actor_roles' => ['system'],
                    'action' => 'chapter.scheduled_published',
                    'object_type' => 'chapter',
                    'object_id' => (string) $xid,
                    'object_label' => '章节#' . $xid,
                    'source' => 'system',
                    'result' => 'success',
                    'description' => '定时发布任务公开了已审核的预约章节。',
                    'before' => ['status' => 3],
                    'after' => ['status' => 1],
                ];
            }
            if ($events) {
                $appendBatch ??= sh_chapter_publish_audit_writer();
                $appendBatch($events);
            }
        }
    } catch (Throwable $error) {
        // The legacy update has already completed. Do not retry an uncertain audit write.
        error_log('定时章节发布审计写入失败：' . get_class($error) . '。');
    }
}

function sh_chapter_publish_audit_writer(): Closure
{
    $dsn = getenv('ADMIN_V2_AUDIT_DSN');
    $user = getenv('ADMIN_V2_AUDIT_DB_USER');
    $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
    if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
        throw new RuntimeException('未配置独立审计连接。');
    }
    require_once dirname(__DIR__) . '/admin-v2-api/src/Audit.php';
    $db = new PDO($dsn, $user, is_string($password) ? $password : '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 1,
    ]);
    $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $audit = new \Shan\AdminV2\Audit($db);

    return static function (array $events) use ($db, $audit): void {
        if (!$db->beginTransaction()) {
            throw new RuntimeException('无法开启发布审计事务。');
        }
        try {
            foreach ($events as $event) {
                $audit->append($event, captureRequestHeaders: false, capturePeerAddress: false);
            }
            if (!$db->commit()) {
                throw new RuntimeException('无法确认发布审计事务已提交。');
            }
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    };
}
