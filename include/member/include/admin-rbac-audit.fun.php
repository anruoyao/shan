<?php

declare(strict_types=1);

require_once __DIR__ . '/admin-audit.fun.php';

function sh_admin_audit_rbac_rows(object $model, string $sql): array
{
    // 用原模型的主库连接读取，避免从库延迟或读不到同连接尚未提交的修改。
    $result = $model->query($sql, 'master', null, true);
    if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
        throw new RuntimeException('旧后台权限审计快照查询未返回结果集。');
    }
    try {
        $rows = array();
        while (true) {
            $row = $result->fetch_assoc();
            if ($row === null || $row === false) {
                break;
            }
            if (!is_array($row)) {
                throw new RuntimeException('旧后台权限审计快照读取结果无效。');
            }
            $rows[] = $row;
        }
        return $rows;
    } finally {
        $result->free();
    }
}

function sh_admin_audit_rbac_codes(object $model, string $sql, string $column): array
{
    $values = array_unique(array_map('strval', array_column(sh_admin_audit_rbac_rows($model, $sql), $column)));
    sort($values, SORT_STRING);
    return $values;
}

function sh_admin_audit_rbac_snapshot(object $model, string $type, string $code): ?array
{
    // 编码只允许安全字符，与 get(..., 'var') 的常见编码格式一致。
    if (!preg_match('/\A[a-zA-Z0-9_.-]+\z/', $code)) {
        return null;
    }
    try {
        // 仅 mysqli 支持下面的主库结果集与可捕获错误参数。
        if (\core\basic\Config::get('database.type') !== 'mysqli') {
            return null;
        }
        if ($type === 'legacy_role') {
            $row = sh_admin_audit_rbac_rows($model, "SELECT id,rcode,name FROM ay_role WHERE rcode='$code' LIMIT 1")[0] ?? null;
            if ($row === null) {
                return null;
            }
            return array(
                'id' => (string) $row['id'],
                'rcode' => (string) $row['rcode'],
                'name' => (string) $row['name'],
                'acodes' => sh_admin_audit_rbac_codes($model, "SELECT acode FROM ay_role_area WHERE rcode='$code'", 'acode'),
                'levels' => sh_admin_audit_rbac_codes($model, "SELECT `level` FROM ay_role_level WHERE rcode='$code'", 'level')
            );
        }
        if ($type === 'legacy_admin_account') {
            // 不读取登录名、真实姓名或凭据字段。
            $row = sh_admin_audit_rbac_rows($model, "SELECT id,ucode,status FROM ay_user WHERE ucode='$code' LIMIT 1")[0] ?? null;
            if ($row === null) {
                return null;
            }
            return array(
                'id' => (string) $row['id'],
                'ucode' => (string) $row['ucode'],
                'status' => $row['status'] === null ? null : (int) $row['status'],
                'roles' => sh_admin_audit_rbac_codes($model, "SELECT rcode FROM ay_user_role WHERE ucode='$code'", 'rcode')
            );
        }
    } catch (Throwable $exception) {
        error_log('旧后台角色/管理员审计：主库快照读取失败。');
    }
    return null;
}

function sh_admin_audit_rbac_event(string $action, string $type, string $code, ?array $before, ?array $after, string $description): array
{
    $identity = $after ?? $before ?? array();
    $codeField = $type === 'legacy_role' ? 'rcode' : 'ucode';
    $label = $type === 'legacy_role' ? '旧后台角色#' : '旧后台管理员#';
    $operation = strrchr($action, '.');
    $detail = array('snapshot_read' => array(
        'before' => $before !== null ? 'available' : ($operation === '.created' ? 'not_applicable' : 'unavailable'),
        'after' => $after !== null ? 'available' : ($operation === '.deleted' ? 'not_applicable' : 'unavailable')
    ));
    if ($before !== null && $after !== null) {
        $detail['changed_fields'] = array();
        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $detail['changed_fields'][] = $field;
            }
        }
    }
    return array(
        'action' => $action,
        'object_type' => $type,
        // 降级使用的业务编码不能与另一条记录的数字主键混淆。
        'object_id' => $identity['id'] ?? ($codeField . ':' . $code),
        'object_label' => $label . ($identity[$codeField] ?? $code),
        'before' => $before,
        'after' => $after,
        'description' => $description,
        'detail' => $detail
    );
}
