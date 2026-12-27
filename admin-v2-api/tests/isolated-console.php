<?php
declare(strict_types=1);

// Integration helpers. Opt-in Unix socket only, on an offline server. The legacy
// fixture has the deployed schema but is NOT the snapshot schema. No secrets here.
use Shan\AdminV2\{Audit,Auth,Database,HttpException,LegacyIdentity,Rbac};

if (PHP_SAPI !== 'cli' || getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || !preg_match('~^(mysql:unix_socket=/[^;]+;charset=utf8mb4;dbname=)shan_admin_v2_test$~D', (string) getenv('ADMIN_V2_DSN'), $match)
    || getenv('ADMIN_V2_LEGACY_DSN') !== $match[1] . 'shan_v2_legacy_fixture') {
    throw new RuntimeException('Only an explicitly opted-in offline fixture pair is allowed.');
}
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Shan\\AdminV2\\')) {
        require_once dirname(__DIR__) . '/src/' . substr($class, strlen('Shan\\AdminV2\\')) . '.php';
    }
});
$db = Database::connect();
$legacy = Database::connectLegacy();
foreach ([$db, $legacy] as $i => $pdo) {
    if (!$pdo || !$pdo->query('SELECT @@skip_networking')->fetchColumn()
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== ['shan_admin_v2_test','shan_v2_legacy_fixture'][$i]) {
        throw new RuntimeException('Isolation precondition not met.');
    }
}
function temporaryFixture(PDO $db, string ...$tables): void
{
    foreach ($tables as $table) {
        if (!preg_match('/^ay_[a-z0-9_]+$/D', $table)) throw new LogicException();
        $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetchColumn(1);
        $ddl = preg_replace('/,\n\s*CONSTRAINT [^\n]*(?:\n\s*CONSTRAINT [^\n]*)*/', '', $ddl);
        $db->exec(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $ddl));
    }
}
function fixtureRow(PDO $db, string $table, array $row): void
{
    foreach ($db->query("SHOW COLUMNS FROM `$table`") as $f) {
        if ($f['Null'] !== 'NO' || $f['Default'] !== null || str_contains($f['Extra'], 'auto_increment')) continue;
        $row[$f['Field']] ??= match (true) {
            str_contains($f['Type'], 'date') => '2026-01-02 03:04:05',
            (bool) preg_match('/int|decimal|float|double/', $f['Type']) => 0,
            default => '',
        };
    }
    $db->prepare("INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}
function checkConsole(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('Failed: ' . $label);
}
function rejected(int $code, callable $call): void
{
    try { $call(); } catch (HttpException $e) {
        if ($e->status !== $code) throw $e;
        return;
    }
    throw new RuntimeException("Expected $code");
}
temporaryFixture($db, 'ay_v2_users','ay_v2_roles','ay_v2_user_roles','ay_v2_tokens','ay_v2_role_permissions',
    'ay_v2_role_scopes','ay_v2_audit_chain','ay_v2_audit_events','ay_v2_admin_links','ay_v2_handoffs',
    'ay_v2_linked_role_scopes','ay_v2_login_attempts');
$db->exec("INSERT INTO ay_v2_audit_chain(id,updated_at) VALUES (1,NOW());");
$pass = bin2hex(random_bytes(16));
foreach ([1,2,3] as $n) {
    fixtureRow($db,'ay_v2_users',['id'=>$n,'username'=>'local_test_' . $n,'display_name'=>'隔离验收员' . $n, 'password_hash'=>Auth::hashPassword($pass)]);
    fixtureRow($db,'ay_v2_user_roles',['user_id'=>$n, 'role_id'=>$n]);
}
$db->exec("INSERT INTO ay_v2_roles(id,code,name,data_scope,created_at,updated_at) VALUES
 (1,'super_admin','Admin','all',UTC_TIMESTAMP(),UTC_TIMESTAMP()),(2,'reviewer','Reviewer','assigned',NOW(),NOW()),(3,'staff','Staff','self',NOW(),NOW())");
$audit = new Audit($db);
// Historical tests exercise the pre-cutover grants explicitly. The public entry
// never selects that adapter; unified-identity uses the deployed defaults.
$identity = new LegacyIdentity($db, $legacy, $audit, defined('TEST_UNIFIED_DIRECTORY'));
$rbac = new Rbac($db, $audit, $identity);
$auth = new Auth($db, $audit, $rbac);
$super = ['id'=>1, 'display_name'=>'验收', 'roles'=>['super_admin']];
