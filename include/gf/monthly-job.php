<?php
declare(strict_types=1);

require_once __DIR__ . '/monthly.php';

/** 保留旧计算与抛错行为，只附加系统任务结果。 */
function gf_monthly_run_job($dsql, $period, $coinRate, ?callable $append = null): int
{
    $auditablePeriod = is_string($period) && preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $period) === 1;

    try {
        $processedRows = gf_monthly_generate($dsql, $period, $coinRate);
    } catch (Throwable $error) {
        if ($auditablePeriod) {
            gf_monthly_job_audit($period, null, $append);
        }
        throw $error;
    }

    if ($auditablePeriod) {
        if (gf_monthly_job_autocommit_confirmed($dsql)) {
            gf_monthly_job_audit($period, $processedRows, $append);
        } else {
            error_log('月度稿费任务审计跳过：无法确认旧连接自动提交。');
        }
    }

    return $processedRows;
}

function gf_monthly_job_autocommit_confirmed($dsql): bool
{
    if (!($dsql instanceof \core\database\Mysqli)) {
        return false;
    }

    // 仅核验同一个主连接；绝不替旧驱动提交或回滚事务。
    set_error_handler(static function (): void {
        throw new RuntimeException('无法核验月度稿费连接。');
    }, E_WARNING | E_NOTICE);
    try {
        if (\core\basic\Config::get('database.transaction')) {
            return false;
        }
        $result = $dsql->query('SELECT @@SESSION.autocommit', 'master', null, true);
        if (!$result) {
            return false;
        }
        try {
            $value = $result->fetch_row()[0] ?? null;
            return $value === 1 || $value === '1';
        } finally {
            $result->free();
        }
    } catch (Throwable $error) {
        return false;
    } finally {
        restore_error_handler();
    }
}

/** 处理行数不是影响行数；失败可能已经写入了部分结果。 */
function gf_monthly_job_audit(string $period, ?int $processedRows, ?callable $append): void
{
    $completed = $processedRows !== null;
    $event = [
        'actor_type' => 'system',
        'actor_id' => 'scheduled_monthly_royalty',
        'actor_label' => '月度稿费统计任务',
        'actor_roles' => ['system'],
        'action' => $completed ? 'royalty.monthly.job_completed' : 'royalty.monthly.job_failed',
        'object_type' => 'royalty_month',
        'object_id' => $period,
        'object_label' => '月份 ' . $period,
        'source' => 'system',
        'result' => $completed ? 'success' : 'failed',
        'description' => $completed ? '月度稿费统计任务完成。' : '月度稿费统计任务失败，写入结果未确认。',
        'detail' => $completed ? ['processed_stat_rows' => $processedRows] : ['write_state' => 'unconfirmed'],
    ];
    set_error_handler(static function (): void {
        throw new RuntimeException('月度稿费审计写入出现警告。');
    }, E_WARNING | E_NOTICE);
    try {
        if (($append ?? 'gf_monthly_job_append')($event) === false) {
            throw new RuntimeException('未能写入月度稿费审计。');
        }
    } catch (Throwable $error) {
        error_log('月度稿费任务审计写入失败：' . get_class($error) . '。');
    } finally {
        restore_error_handler();
    }
}

function gf_monthly_job_append(array $event): void
{
    $dsn = getenv('ADMIN_V2_AUDIT_DSN');
    $user = getenv('ADMIN_V2_AUDIT_DB_USER');
    $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
    if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
        throw new RuntimeException('未配置独立月度稿费审计连接。');
    }
    $auditFile = dirname(__DIR__, 2) . '/admin-v2-api/src/Audit.php';
    if (PHP_VERSION_ID < 80300 || !is_readable($auditFile)) {
        throw new RuntimeException('月度稿费审计写入组件不可用。');
    }
    require_once $auditFile;
    $db = new PDO($dsn, $user, is_string($password) ? $password : '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 1,
    ]);
    $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
    (new \Shan\AdminV2\Audit($db))->append($event, false, false);
}
