<?php
declare(strict_types=1);

use Shan\AdminV2\Archive;
use Shan\AdminV2\Audit;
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
        bootstrapAdmin();
        exit(0);
    }

    if ($command === 'archive') {
        $archive = new Archive(Database::connectArchive());
        $results = [];
        while (($result = $archive->archiveExpired()) !== null) {
            $results[] = $result;
        }
        fwrite(STDOUT, $results ? json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n" : "No audit events are due for archival.\n");
        exit(0);
    }
    if ($command === 'verify') {
        $id = isset($argv[2]) ? (int) $argv[2] : null;
        $results = (new Archive(Database::connectArchive()))->verify($id);
        fwrite(STDOUT, json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        exit(0);
    }
    if ($command === 'cleanup-auth') {
        $db = Database::connect();
        $db->beginTransaction();
        $attempts = $db->exec('DELETE FROM ay_v2_login_attempts WHERE attempted_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)');
        $tokens = $db->exec('DELETE FROM ay_v2_tokens WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY) OR revoked_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)');
        $db->commit();
        fwrite(STDOUT, "Removed {$attempts} expired login attempts and {$tokens} expired/revoked tokens. Audit events were not changed.\n");
        exit(0);
    }
    fwrite(STDERR, "Usage: php bin/admin-v2.php bootstrap-admin|archive|verify [archive-id]|cleanup-auth\n");
    exit(2);
} catch (Throwable $error) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Command failed: ' . $error->getMessage() . "\n");
    exit(1);
}

function bootstrapAdmin(): void
{
    if (!stream_isatty(STDIN)) {
        throw new RuntimeException('bootstrap-admin requires an interactive terminal so the password can be entered without echo.');
    }
    $db = Database::connect();
    fwrite(STDOUT, "管理员登录名（3-64 位字母/数字/._-）: ");
    $username = trim((string) fgets(STDIN));
    if (!preg_match('/\A[a-zA-Z0-9._-]{3,64}\z/D', $username)) {
        throw new RuntimeException('Invalid username format.');
    }
    fwrite(STDOUT, "显示名称: ");
    $displayName = trim((string) fgets(STDIN));
    if ($displayName === '' || mb_strlen($displayName, 'UTF-8') > 120) {
        throw new RuntimeException('Display name must contain 1-120 characters.');
    }
    $password = readHidden('设置密码（至少 14 字符）: ');
    $confirmation = readHidden('再次输入密码: ');
    if ($password !== $confirmation || strlen($password) < 14 || strlen($password) > 1024) {
        throw new RuntimeException('Passwords do not match or do not meet the 14-1024 byte requirement.');
    }

    $db->beginTransaction();
    try {
        $roleQuery = $db->query("SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1 LIMIT 1 FOR UPDATE");
        $roleId = (int) $roleQuery->fetchColumn();
        if ($roleId < 1) {
            throw new RuntimeException('The super_admin seed role is missing; apply the schema first.');
        }
        $assigned = $db->prepare('SELECT COUNT(*) FROM ay_v2_user_roles WHERE role_id = :role_id');
        $assigned->execute(['role_id' => $roleId]);
        if ((int) $assigned->fetchColumn() > 0) {
            throw new RuntimeException('A super_admin is already assigned; bootstrap is one-time and refuses to add another account.');
        }
        $insert = $db->prepare(
            'INSERT INTO ay_v2_users (username, display_name, email, password_hash, active, created_at, updated_at)
             VALUES (:username, :display_name, \'\', :password_hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $insert->execute(['username' => $username, 'display_name' => $displayName, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int) $db->lastInsertId();
        $assign = $db->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))');
        $assign->execute(['user_id' => $userId, 'role_id' => $roleId]);
        (new Audit($db))->append([
            'actor_type' => 'admin', 'actor_id' => (string) $userId, 'actor_label' => $displayName,
            'actor_roles' => ['super_admin'], 'action' => 'auth.admin.bootstrapped',
            'object_type' => 'admin_account', 'object_id' => (string) $userId, 'object_label' => $displayName,
            'source' => 'admin_v2_cli', 'result' => 'success',
            'description' => '通过本机一次性 CLI 创建首个独立后台超级管理员。',
        ]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    } finally {
        $password = '';
        $confirmation = '';
    }
    fwrite(STDOUT, "Super administrator created. Store the credentials safely; this command will not provision a second super_admin.\n");
}

function readHidden(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $state = trim((string) shell_exec('stty -g 2>/dev/null'));
    if ($state === '') {
        throw new RuntimeException('Cannot disable terminal echo; refusing to read the password visibly.');
    }
    $output = [];
    $status = 1;
    exec('stty -echo 2>/dev/null', $output, $status);
    if ($status !== 0) {
        exec('stty ' . escapeshellarg($state) . ' 2>/dev/null');
        throw new RuntimeException('Cannot disable terminal echo; refusing to read the password visibly.');
    }
    try {
        $value = trim((string) fgets(STDIN));
    } finally {
        shell_exec('stty ' . escapeshellarg($state) . ' 2>/dev/null');
        fwrite(STDOUT, "\n");
    }
    return $value;
}
