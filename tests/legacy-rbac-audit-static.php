<?php

declare(strict_types=1);

namespace core\basic {
    final class Config
    {
        public static function get(string $key): ?string
        {
            return $key === 'database.type' ? 'mysqli' : null;
        }
    }
}

namespace {
    // 只用内存夹具；不启动应用、不加载数据库配置、不调用审计写入。
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    $root = dirname(__DIR__);
    require_once $root . '/include/member/include/admin-rbac-audit.fun.php';

    function legacy_rbac_audit_check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    final class LegacyRbacAuditFixture
    {
        public array $queries = array();
        public array $tables = array(
            'ay_role' => array(array('id' => 7, 'rcode' => 'R1002', 'name' => '责任编辑')),
            'ay_role_area' => array(array('acode' => '20'), array('acode' => '10')),
            'ay_role_level' => array(array('level' => '/admin/Book/mod'), array('level' => '/admin/Book/index'), array('level' => '/admin/Book/mod')),
            'ay_user' => array(array('id' => 7, 'ucode' => '10002', 'status' => '1',
                'username' => 'login@example.invalid', 'realname' => 'Private name', 'password' => 'fixture-hash', 'token' => 'fixture-token')),
            'ay_user_role' => array(array('rcode' => 'R1003'), array('rcode' => 'R1002'), array('rcode' => 'R1003'))
        );

        public function query(string $sql, string $connection, ?string $database, bool $throwOnError): object
        {
            $this->queries[] = array($sql, $connection, $database, $throwOnError);
            if (!preg_match('/\bFROM (ay_[a-z_]+)/', $sql, $matches) || !isset($this->tables[$matches[1]])) {
                throw new RuntimeException('Unexpected fixture query.');
            }
            return new class($this->tables[$matches[1]]) {
                private array $rows;
                public function __construct(array $rows) { $this->rows = $rows; }
                public function fetch_assoc(): array|false { $row = array_shift($this->rows); return is_array($row) ? $row : false; }
                public function free(): void {}
            };
        }
    }

    $db = new LegacyRbacAuditFixture();
    $role = sh_admin_audit_rbac_snapshot($db, 'legacy_role', 'R1002');
    legacy_rbac_audit_check($role === array(
        'id' => '7', 'rcode' => 'R1002', 'name' => '责任编辑',
        'acodes' => array('10', '20'), 'levels' => array('/admin/Book/index', '/admin/Book/mod')
    ), 'Role snapshot must preserve normalized data-area and menu permission sets.');
    $account = sh_admin_audit_rbac_snapshot($db, 'legacy_admin_account', '10002');
    legacy_rbac_audit_check($account === array('id' => '7', 'ucode' => '10002', 'status' => 1, 'roles' => array('R1002', 'R1003')),
        'Account snapshot must contain only ID, code, status, and assigned roles.');
    foreach ($db->queries as [$sql, $connection, $database, $throwOnError]) {
        legacy_rbac_audit_check($connection === 'master' && $database === null && $throwOnError, 'Snapshot must read the model primary with catchable errors.');
        legacy_rbac_audit_check(strpos($sql, '*') === false && !preg_match('/username|realname|password|token/i', $sql),
            'Snapshot query must not select private account data.');
    }

    $db->tables['ay_user'][0]['status'] = '0';
    $db->tables['ay_user_role'] = array(array('rcode' => 'R1002'));
    $after = sh_admin_audit_rbac_snapshot($db, 'legacy_admin_account', '10002');
    $event = sh_admin_audit_rbac_event('admin_account.updated', 'legacy_admin_account', '10002', $account, $after, 'fixture');
    legacy_rbac_audit_check($event['object_type'] === 'legacy_admin_account' && $event['object_id'] === '7'
        && $event['object_label'] === '旧后台管理员#10002' && $event['before'] === $account && $event['after'] === $after
        && $event['detail']['changed_fields'] === array('status', 'roles'), 'Account event must expose actual role and status changes without a login label.');
    $event = sh_admin_audit_rbac_event('role.deleted', 'legacy_role', 'R1002', $role, null, 'fixture');
    legacy_rbac_audit_check($event['object_type'] === 'legacy_role' && $event['object_id'] === '7' && $event['before'] === $role
        && $event['after'] === null && $event['detail']['snapshot_read']['after'] === 'not_applicable', 'Delete event must preserve the prior role only.');
    $event = sh_admin_audit_rbac_event('admin_account.created', 'legacy_admin_account', '10002', null, null, 'fixture');
    legacy_rbac_audit_check($event['object_id'] === 'ucode:10002' && $event['detail']['snapshot_read'] === array('before' => 'not_applicable', 'after' => 'unavailable'),
        'Unavailable data must not be represented as a confirmed snapshot or numeric row ID.');
    $queryCount = count($db->queries);
    legacy_rbac_audit_check(sh_admin_audit_rbac_snapshot($db, 'legacy_admin_account', 'invalid code') === null && count($db->queries) === $queryCount,
        'Invalid account code must not enter a query.');

    foreach (array(
        'RoleController' => array(array('role.created'), array('role.deleted'), array('role.updated', 'role.permissions.updated')),
        'UserController' => array(array('admin_account.created'), array('admin_account.deleted'), array('admin_account.status_changed'), array('admin_account.updated'))
    ) as $controller => $actionsByBranch) {
        $source = file_get_contents($root . '/apps/admin/controller/system/' . $controller . '.php');
        legacy_rbac_audit_check(is_string($source), 'Could not read legacy controller source.');
        preg_match_all('/if \(\$this->model->(?:add|del|mod)(?:Role|User)\([^\n]*\)\) \{(.*?)^\h*\} else/ms', $source, $branches);
        legacy_rbac_audit_check(count($branches[1]) === count($actionsByBranch), 'Unexpected legacy write branch count: ' . $controller);
        foreach ($actionsByBranch as $index => $actions) {
            $branch = $branches[1][$index];
            legacy_rbac_audit_check(preg_match('/\x5csh_admin_audit_append\((.*?)\);/s', $branch, $call) === 1,
                'Missing object audit inside a successful write branch: ' . $controller);
            foreach ($actions as $action) {
                legacy_rbac_audit_check(strpos($call[1], "'" . $action . "'") !== false, 'Missing audit action: ' . $action);
            }
            legacy_rbac_audit_check(!preg_match('/\$(?:data|field|value|username|realname|password|rpassword|_GET|_POST)\b/', $call[1]),
                'Object audit must not pass raw write data or credential fields: ' . $controller);
        }
    }

    echo "PASS legacy RBAC audit: role/area permissions, account roles/status, successful entrypoints, and credential privacy\n";
}
