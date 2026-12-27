<?php

// Best-effort bridge for safe legacy administrator authentication facts.
// Keep PHP 7.4 parser compatibility; Admin V2's Audit class loads only on PHP 8.3+.
function sh_legacy_admin_auth_audit_detail($reason)
{
    $allowedReasons = array(
        'username_invalid',
        'username_missing',
        'password_missing',
        'locked',
        'credentials_rejected',
    );

    return is_string($reason) && in_array($reason, $allowedReasons, true)
        ? array('reason' => $reason)
        : array();
}

/** Use only the ID and role codes supplied by the existing authenticated server session. */
function sh_legacy_admin_auth_audit_append($action, $result, $adminId = null, $roles = [], $reason = ''): bool
{
    $handlerInstalled = false;
    try {
        set_error_handler(static function (): void {
            throw new RuntimeException('后台认证审计写入出现警告。');
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        $handlerInstalled = true;

        $allowedActions = array(
            'auth.login.succeeded',
            'auth.login.denied',
            'auth.logout.succeeded',
            'admin_account.self_updated',
            'auth.password.changed',
        );
        if (!is_string($action) || !in_array($action, $allowedActions, true)) {
            throw new RuntimeException('后台认证审计事件参数无效。');
        }

        $isDeniedLogin = $action === 'auth.login.denied';
        if ($isDeniedLogin) {
            if ($result !== 'denied' || $adminId !== null || $roles !== []
                || sh_legacy_admin_auth_audit_detail($reason) === array()) {
                throw new RuntimeException('后台认证审计拒绝事件参数无效。');
            }
            $detail = sh_legacy_admin_auth_audit_detail($reason);
            $isAdmin = false;
        } else {
            if ($result !== 'success' || sh_legacy_admin_auth_id($adminId) === null || $reason !== '') {
                throw new RuntimeException('后台认证审计身份参数无效。');
            }
            $detail = array();
            $isAdmin = true;
        }

        $roleCodes = [];
        if ($isAdmin && is_array($roles)) {
            foreach (array_slice($roles, 0, 64) as $role) {
                if ((is_string($role) || is_int($role)) && preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/D', (string) $role)) {
                    $roleCodes[] = (string) $role;
                }
            }
            $roleCodes = array_values(array_unique($roleCodes));
        }
        $descriptions = array(
            'auth.login.succeeded' => '后台管理员登录成功。',
            'auth.login.denied' => '后台管理员登录被拒绝。',
            'auth.logout.succeeded' => '后台管理员退出登录。',
            'admin_account.self_updated' => '旧后台管理员修改了本人资料。',
            'auth.password.changed' => '旧后台管理员保存了包含密码的本人资料变更。',
        );
        $adminLabel = $isAdmin ? '管理员#' . $adminId : '';
        $event = array(
            'actor_type' => $isAdmin ? 'admin' : 'anonymous',
            'actor_id' => $isAdmin ? (string) $adminId : '',
            'actor_label' => $isAdmin ? $adminLabel : '匿名用户',
            'actor_roles' => $roleCodes,
            'action' => $action,
            'object_type' => $isAdmin ? 'legacy_admin_account' : '',
            'object_id' => $isAdmin ? (string) $adminId : '',
            'object_label' => $adminLabel,
            'source' => 'legacy_admin',
            'result' => $result,
            'description' => $descriptions[$action],
            'detail' => $detail,
        );

        $dsn = getenv('ADMIN_V2_AUDIT_DSN');
        $user = getenv('ADMIN_V2_AUDIT_DB_USER');
        $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
            throw new RuntimeException('未配置独立后台认证审计连接。');
        }

        $auditFile = dirname(__DIR__, 3) . '/admin-v2-api/src/Audit.php';
        if (PHP_VERSION_ID < 80300 || !is_readable($auditFile)) {
            throw new RuntimeException('后台认证审计写入组件不可用。');
        }
        require_once $auditFile;

        $db = new PDO($dsn, $user, is_string($password) ? $password : '', array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 1,
        ));
        $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $eventId = (new \Shan\AdminV2\Audit($db))->append($event, false, true);
        if ($eventId <= 0) {
            throw new RuntimeException('后台认证审计事件没有获得有效编号。');
        }
        return true;
    } catch (Throwable $error) {
        try {
            error_log('后台认证审计写入失败：' . get_class($error) . '。');
        } catch (Throwable $ignored) {
        }
        return false;
    } finally {
        if ($handlerInstalled) {
            restore_error_handler();
        }
    }
}

function sh_legacy_admin_auth_id($id): ?string
{
    return (is_string($id) || is_int($id)) && preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $id) ? (string) $id : null;
}
