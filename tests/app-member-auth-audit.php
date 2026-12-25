<?php
declare(strict_types=1);

define('IS_INDEX', true);

final class AppMemberAuthAuditFixtureStop extends RuntimeException
{
}

final class AppMemberAuthAuditFixtureResult
{
    public $row;
    public $freed = false;

    public function __construct($row)
    {
        $this->row = $row;
    }

    public function fetch_assoc()
    {
        return $this->row;
    }

    public function free(): void
    {
        $this->freed = true;
    }
}

final class AppMemberAuthAuditFixtureDb
{
    public $queryMode;
    public $queryRow;
    public $insertedId;
    public $deleteAffected;
    public $queries = [];
    public $writes = [];
    public $insertIdCalls = 0;
    public $lastResult = null;

    public function __construct(string $queryMode, $queryRow, int $insertedId = 840001, int $deleteAffected = 1)
    {
        $this->queryMode = $queryMode;
        $this->queryRow = $queryRow;
        $this->insertedId = $insertedId;
        $this->deleteAffected = $deleteAffected;
    }

    public function one($sql, $type = null, $dbname = null)
    {
        if (strpos($sql, 'select ucode from ay_member order by id desc') === 0) {
            return ['ucode' => '1000'];
        }
        if (strpos($sql, 'select gcode from ay_member_group') === 0) {
            return ['gcode' => '1'];
        }
        return [];
    }

    public function amd($sql, $dbname = null, $throwOnWriteError = false)
    {
        $this->writes[] = $sql;
        if (strpos($sql, 'delete from ay_app_token') === 0) {
            return $this->deleteAffected;
        }
        if (strpos($sql, 'insert into ay_member') === 0) {
            return 1;
        }
        return 0;
    }

    public function insertId(): int
    {
        $this->insertIdCalls++;
        return $this->insertedId;
    }

    public function query($sql, $type = 'master', $dbname = null, $throwOnWriteError = false)
    {
        $this->queries[] = [
            'sql' => $sql,
            'type' => $type,
            'dbname' => $dbname,
            'throw' => $throwOnWriteError,
        ];
        if ($this->queryMode === 'throw') {
            throw new RuntimeException('synthetic primary read failure');
        }
        $row = $this->queryMode === 'empty' ? false : $this->queryRow;
        $this->lastResult = new AppMemberAuthAuditFixtureResult($row);
        return $this->lastResult;
    }
}

function app_api_require_post(): void
{
}

function app_api_login_open(): bool
{
    return true;
}

function app_api_register_open(): bool
{
    return true;
}

function app_api_site_config($key, $default = null)
{
    $config = $GLOBALS['appMemberAuthAuditConfig'] ?? [];
    return array_key_exists($key, $config) ? $config[$key] : $default;
}

function app_api_str($key): string
{
    $input = $GLOBALS['appMemberAuthAuditInput'] ?? [];
    return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '';
}

function get_auto_code($previous, $step): int
{
    return 1001;
}

function get_datetime(): string
{
    return '2026-12-25 00:00:00';
}

function app_api_token(): string
{
    return 'synthetic-app-token';
}

function app_api_token_hash($token): string
{
    return hash('sha256', (string) $token);
}

function app_api_token_create($user, $device = '')
{
    return 'synthetic-created-token';
}

function app_api_bind_session($user): void
{
}

function app_api_user_payload($user): array
{
    return ['id' => (int) ($user['id'] ?? 0)];
}

function app_api_ok($data, $message): void
{
    $GLOBALS['appMemberAuthAuditResponse'] = ['ok' => true, 'data' => $data, 'message' => $message];
    throw new AppMemberAuthAuditFixtureStop('response completed');
}

function app_api_fail($code, $message): void
{
    $GLOBALS['appMemberAuthAuditResponse'] = ['ok' => false, 'code' => $code, 'message' => $message];
    throw new AppMemberAuthAuditFixtureStop('failure response completed');
}

function sh_member_auth_audit_append($source, $action, $result, $memberId = 0, $ucode = 0, array $detail = []): bool
{
    $GLOBALS['appMemberAuthAuditEvents'][] = [
        'source' => $source,
        'action' => $action,
        'result' => $result,
        'member_id' => $memberId,
        'ucode' => $ucode,
        'detail' => $detail,
    ];
    return true;
}

require dirname(__DIR__) . '/api/v1/app/auth.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    fwrite(STDOUT, "ok - {$message}\n");
};

$runRegistration = static function (string $mode, $row, string $registerVerify = '1') {
    $db = new AppMemberAuthAuditFixtureDb($mode, $row, 840001);
    $GLOBALS['dsql'] = $db;
    $GLOBALS['appMemberAuthAuditConfig'] = [
        'register_type' => '1',
        'register_verify' => $registerVerify,
        'register_score' => 0,
    ];
    $GLOBALS['appMemberAuthAuditInput'] = [
        'username' => 'synthetic-user',
        'nickname' => 'synthetic-nickname',
        'password' => 'synthetic-password',
        'rpassword' => 'synthetic-password',
    ];
    $GLOBALS['appMemberAuthAuditEvents'] = [];
    $GLOBALS['appMemberAuthAuditResponse'] = null;
    try {
        app_api_auth_register();
    } catch (AppMemberAuthAuditFixtureStop $stop) {
    }
    return [
        'db' => $db,
        'events' => $GLOBALS['appMemberAuthAuditEvents'],
        'response' => $GLOBALS['appMemberAuthAuditResponse'],
    ];
};

$runLogout = static function (string $mode, $row, int $deleted) {
    $db = new AppMemberAuthAuditFixtureDb($mode, $row, 840002, $deleted);
    $GLOBALS['dsql'] = $db;
    $GLOBALS['appMemberAuthAuditEvents'] = [];
    $GLOBALS['appMemberAuthAuditResponse'] = null;
    try {
        app_api_auth_logout();
    } catch (AppMemberAuthAuditFixtureStop $stop) {
    }
    return [
        'db' => $db,
        'events' => $GLOBALS['appMemberAuthAuditEvents'],
        'response' => $GLOBALS['appMemberAuthAuditResponse'],
    ];
};

$previousErrorLog = ini_get('error_log');
ini_set('error_log', '/dev/null');
try {
    $pendingThrow = $runRegistration('throw', null);
    $check(
        ($pendingThrow['response']['ok'] ?? false) === true
            && ($pendingThrow['response']['data'] ?? null) === ['need_verify' => true]
            && $pendingThrow['events'] === []
            && count($pendingThrow['db']->writes) === 1,
        'Pending registration query exceptions do not change the successful need_verify response or emit a fake event.'
    );

    $pendingEmpty = $runRegistration('empty', null);
    $check(
        ($pendingEmpty['response']['ok'] ?? false) === true
            && ($pendingEmpty['response']['data'] ?? null) === ['need_verify' => true]
            && $pendingEmpty['events'] === []
            && count($pendingEmpty['db']->queries) === 1,
        'Pending registration with no readable primary row still succeeds and skips audit.'
    );

    $pendingValid = $runRegistration('row', ['id' => '840001', 'ucode' => '1900000840', 'status' => '0']);
    $registeredEvent = $pendingValid['events'][0] ?? [];
    $registrationQuery = $pendingValid['db']->queries[0] ?? [];
    $check(
        count($pendingValid['events']) === 1
            && ($registeredEvent['action'] ?? null) === 'member.registered'
            && ($registeredEvent['member_id'] ?? null) === 840001
            && ($registeredEvent['ucode'] ?? null) === 1900000840
            && ($registeredEvent['detail'] ?? null) === ['approval_pending' => true]
            && ($registrationQuery['sql'] ?? null) === 'select id,ucode,status from ay_member where id=840001 limit 1'
            && ($registrationQuery['type'] ?? null) === 'master'
            && ($registrationQuery['throw'] ?? null) === true,
        'Pending registration audits the persisted identity selected by the exact inserted ID.'
    );

    $activeValid = $runRegistration('row', ['id' => '840001', 'ucode' => '1900000840', 'status' => '1'], '0');
    $activeQuery = $activeValid['db']->queries[0] ?? [];
    $check(
        ($activeValid['response']['ok'] ?? false) === true
            && ($activeValid['response']['data']['token'] ?? null) === 'synthetic-created-token'
            && count($activeValid['events']) === 2
            && ($activeValid['events'][0]['action'] ?? null) === 'member.registered'
            && ($activeValid['events'][1]['action'] ?? null) === 'auth.login.succeeded'
            && ($activeQuery['sql'] ?? null) === 'select * from ay_member where id=840001 limit 1',
        'Active registration retains the full inserted-member read required for token creation and audits that exact ID.'
    );

    $logoutThrow = $runLogout('throw', null, 1);
    $check(
        ($logoutThrow['response']['ok'] ?? false) === true
            && count($logoutThrow['db']->writes) === 1
            && strpos($logoutThrow['db']->writes[0], 'delete from ay_app_token') === 0
            && $logoutThrow['events'] === [],
        'Logout query exceptions do not prevent token deletion or emit an unauthenticated audit event.'
    );

    $logoutValid = $runLogout('row', ['uid' => '840002', 'ucode' => '1900000841'], 1);
    $logoutEvent = $logoutValid['events'][0] ?? [];
    $check(
        ($logoutValid['response']['ok'] ?? false) === true
            && count($logoutValid['db']->writes) === 1
            && ($logoutEvent['action'] ?? null) === 'auth.logout.succeeded'
            && ($logoutEvent['member_id'] ?? null) === 840002
            && ($logoutEvent['ucode'] ?? null) === 1900000841,
        'Logout appends only after a successful delete and a valid identity snapshot.'
    );

    $logoutNoDelete = $runLogout('row', ['uid' => '840002', 'ucode' => '1900000841'], 0);
    $check(
        ($logoutNoDelete['response']['ok'] ?? false) === true && $logoutNoDelete['events'] === [],
        'A no-op token deletion does not produce a logout audit event.'
    );

    fwrite(STDOUT, "PASS: App member auth audit best-effort DB-free fixture\n");
} finally {
    if (is_string($previousErrorLog)) {
        ini_set('error_log', $previousErrorLog);
    }
}
