<?php
declare(strict_types=1);

namespace core\basic {
    class Config
    {
        public static function get($key)
        {
            return $key === 'database.type' ? 'mysqli' : ($GLOBALS['legacyAdminTransaction'] ?? false);
        }
    }

    class Controller
    {
        protected function config($key)
        {
            $config = $GLOBALS['legacyAdminAuthConfig'] ?? array();
            return array_key_exists($key, $config) ? $config[$key] : null;
        }

        protected function log($message)
        {
            $GLOBALS['legacyAdminAuthLogs'][] = $message;
        }

        protected function display($template)
        {
            $GLOBALS['legacyAdminAuthTemplate'] = $template;
        }
    }
}

namespace app\admin\model {
    class IndexModel
    {
        public function login($where)
        {
            $GLOBALS['legacyAdminAuthModelCalls'][] = 'login';
            return $GLOBALS['legacyAdminAuthLoginResult'] ?? false;
        }

        public function checkUserPwd($value) { return true; }
        public function modUserInfo($data) { return true; }
        public function query($sql, $role, $unused, $throw)
        {
            if ($role !== 'master' || !$throw || $sql !== 'SELECT @@SESSION.autocommit') throw new \LogicException();
            return new class {
                public function fetch_row() { return ['1']; }
                public function free() {}
            };
        }

    }
}

namespace app\admin\controller {
    function session($key, $value = null)
    {
        if (func_num_args() > 1) {
            $_SESSION[$key] = $value;
            $GLOBALS['legacyAdminAuthSession'] = $_SESSION;
            return $value;
        }
        return $_SESSION[$key] ?? null;
    }

    function session_id()
    {
        return $GLOBALS['legacyAdminAuthSessionId'];
    }

    function session_regenerate_id($deleteOldSession = true)
    {
        $GLOBALS['legacyAdminAuthSessionId'] = 'fixture-session-' . (++$GLOBALS['legacyAdminAuthSessionGeneration']);
        return true;
    }

    function session_unset()
    {
        $_SESSION = array();
        $GLOBALS['legacyAdminAuthSession'] = $_SESSION;
    }

    function encrypt_string($value)
    {
        return hash('sha256', (string) $value);
    }

    function sh_legacy_admin_auth_audit_append($action, $result, $adminId = null, $roles = [], $reason = '')
    {
        $GLOBALS['legacyAdminAuthEvents'][] = array(
            'action' => $action,
            'result' => $result,
            'admin_id' => $adminId,
            'roles' => $roles,
            'reason' => $reason,
            'session' => $GLOBALS['legacyAdminAuthSession'],
            'model_calls' => $GLOBALS['legacyAdminAuthModelCalls'],
        );
        return true;
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    define('ROOT_PATH', dirname(__DIR__));
    $temporaryDirectory = realpath(sys_get_temp_dir());
    if ($temporaryDirectory === false) {
        throw new RuntimeException('Could not resolve the fixture parent directory.');
    }
    $fixtureRoot = $temporaryDirectory . '/legacy-admin-auth-audit-' . bin2hex(random_bytes(12));
    if (!mkdir($fixtureRoot, 0700) || realpath($fixtureRoot) !== $fixtureRoot) {
        throw new RuntimeException('Could not create an owned authentication fixture directory.');
    }
    define('RUN_PATH', $fixtureRoot);
    define('M', 'admin');
    register_shutdown_function(static function (): void {
        if (realpath(RUN_PATH) !== RUN_PATH) {
            return;
        }
        $directory = RUN_PATH . '/data';
        $lockFile = $directory . '/' . md5('login_black') . '.php';
        if (realpath($lockFile) === $lockFile && is_file($lockFile)) {
            unlink($lockFile);
        }
        if (realpath($directory) === $directory && is_dir($directory)) {
            rmdir($directory);
        }
        rmdir(RUN_PATH);
    });

    putenv('ADMIN_V2_AUDIT_DSN=');
    putenv('ADMIN_V2_AUDIT_DB_USER=');
    putenv('ADMIN_V2_AUDIT_DB_PASSWORD=');
    putenv('ADMIN_V2_BRIDGE_ENABLED=0');
    require ROOT_PATH . '/include/member/include/admin-auth-audit.fun.php';
    require ROOT_PATH . '/apps/admin/controller/IndexController.php';

    final class LegacyAdminAuthFixtureStop extends \RuntimeException
    {
    }

    function post($key)
    {
        return $GLOBALS['legacyAdminAuthPost'][$key] ?? '';
    }

    function json($code, $message)
    {
        $GLOBALS['legacyAdminAuthResponse'] = array('code' => $code, 'message' => $message);
        throw new LegacyAdminAuthFixtureStop('json response completed');
    }

    function success($message, $back)
    {
        $GLOBALS['legacyAdminAuthResponse'] = array('message' => $message, 'back' => $back);
        throw new LegacyAdminAuthFixtureStop('success response completed');
    }

    function alert_back($message)
    {
        throw new LegacyAdminAuthFixtureStop($message);
    }

    function alert_location($message, $back)
    {
        throw new LegacyAdminAuthFixtureStop($message);
    }

    function location($url)
    {
        $GLOBALS['legacyAdminAuthLocation'] = $url;
        throw new LegacyAdminAuthFixtureStop('location completed');
    }

    function url($path)
    {
        return '/fixture/' . $path;
    }

    function get_db_type()
    {
        return 'mysql';
    }

    function checksid($model, $allowLoggedOut)
    {
        if (!empty($_SESSION['sid']) || !($GLOBALS['legacyAdminAuthCompatAccepted'] ?? false)) {
            return;
        }
        // Simulate only the authenticated outcome of the unchanged compatibility entry.
        \app\admin\controller\session_regenerate_id();
        \app\admin\controller\session('id', 942);
        \app\admin\controller\session('M', 'admin');
        \app\admin\controller\session('rcodes', ['fixture_editor']);
        \app\admin\controller\session('sid', \app\admin\controller\encrypt_string(\app\admin\controller\session_id() . '942'));
    }

    function get_user_ip()
    {
        return '127.0.0.1';
    }

    function check_file($path, $create = false)
    {
        if ($create && !is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
    }

    $check = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
        fwrite(STDOUT, "ok - {$message}\n");
    };

    $run = static function ($controller, array $post): array {
        $GLOBALS['legacyAdminAuthPost'] = $post;
        $_POST = $post;
        $GLOBALS['legacyAdminAuthResponse'] = null;
        try {
            $controller->login();
        } catch (LegacyAdminAuthFixtureStop $stop) {
        }
        return array(
            'response' => $GLOBALS['legacyAdminAuthResponse'],
            'events' => $GLOBALS['legacyAdminAuthEvents'],
            'model_calls' => $GLOBALS['legacyAdminAuthModelCalls'],
            'session' => $GLOBALS['legacyAdminAuthSession'],
        );
    };

    $GLOBALS['legacyAdminAuthConfig'] = array('lock_time' => 900, 'lock_count' => 1);
    $GLOBALS['legacyAdminAuthSession'] = array();
    $_SESSION = array();
    $GLOBALS['legacyAdminAuthSessionId'] = 'fixture-session-0';
    $GLOBALS['legacyAdminAuthSessionGeneration'] = 0;
    $GLOBALS['legacyAdminAuthEvents'] = array();
    $GLOBALS['legacyAdminAuthModelCalls'] = array();
    $GLOBALS['legacyAdminAuthLogs'] = array();
    $controller = new \app\admin\controller\IndexController();

    $invalidUser = $run($controller, array('username' => 'synthetic!admin', 'password' => 'synthetic-password'));
    $check(
        ($invalidUser['response']['code'] ?? null) === 0
            && ($invalidUser['events'][0]['reason'] ?? null) === 'username_invalid'
            && $invalidUser['model_calls'] === array(),
        'Invalid usernames keep the legacy response and emit an anonymous fixed-reason denial before lookup.'
    );

    $missingUser = $run($controller, array('username' => '', 'password' => 'synthetic-password'));
    $check(
        ($missingUser['response']['code'] ?? null) === 0
            && ($missingUser['events'][1]['reason'] ?? null) === 'username_missing'
            && $missingUser['model_calls'] === array(),
        'Missing username keeps the legacy response and emits an anonymous fixed-reason denial before lookup.'
    );

    $missingPassword = $run($controller, array('username' => 'synthetic-admin', 'password' => ''));
    $check(
        ($missingPassword['response']['code'] ?? null) === 0
            && ($missingPassword['events'][2]['reason'] ?? null) === 'password_missing'
            && $missingPassword['model_calls'] === array(),
        'Missing password keeps the legacy response and does not query the admin model.'
    );

    $GLOBALS['legacyAdminAuthLoginResult'] = (object) array(
        'id' => 941,
        'ucode' => 1900000941,
        'username' => 'synthetic-admin',
        'realname' => 'Synthetic Admin',
        'acodes' => array('1001'),
        'rcodes' => array('fixture_editor'),
        'levels' => array(),
        'menus' => array(),
        'area_map' => array(),
        'area_tree' => array(),
    );
    $loginSuccess = $run($controller, array('username' => 'synthetic-admin', 'password' => 'synthetic-password'));
    $loginEvent = $loginSuccess['events'][3] ?? array();
    $check(
        ($loginSuccess['response']['code'] ?? null) === 1
            && ($loginEvent['action'] ?? null) === 'auth.login.succeeded'
            && ($loginEvent['admin_id'] ?? null) === '941'
            && ($loginEvent['roles'] ?? null) === ['fixture_editor']
            && ($loginEvent['session']['id'] ?? null) === 941
            && ($loginEvent['session']['sid'] ?? null) === hash('sha256', $GLOBALS['legacyAdminAuthSessionId'] . '941'),
        'Successful login audits only after the authenticated session fields are initialized.'
    );

    try {
        $controller->loginOut();
    } catch (LegacyAdminAuthFixtureStop $stop) {
    }
    $logoutEvent = $GLOBALS['legacyAdminAuthEvents'][4] ?? array();
    $check(
        ($logoutEvent['action'] ?? null) === 'auth.logout.succeeded'
            && ($logoutEvent['admin_id'] ?? null) === '941'
            && ($logoutEvent['roles'] ?? null) === ['fixture_editor']
            && ($logoutEvent['session'] ?? null) === array()
            && $GLOBALS['legacyAdminAuthSession'] === array(),
        'Logout snapshots a valid server session identity, clears it, then audits the logout.'
    );

    $eventCount = count($GLOBALS['legacyAdminAuthEvents']);
    $GLOBALS['legacyAdminAuthSession'] = array('M' => 'admin', 'id' => 941, 'ucode' => 1900000941, 'sid' => 'invalid');
    $_SESSION = $GLOBALS['legacyAdminAuthSession'];
    try {
        $controller->loginOut();
    } catch (LegacyAdminAuthFixtureStop $stop) {
    }
    $check(
        count($GLOBALS['legacyAdminAuthEvents']) === $eventCount,
        'Logout does not audit an unverified or malformed session.'
    );

    $GLOBALS['legacyAdminAuthLoginResult'] = false;
    $badCredentials = $run($controller, array('username' => 'synthetic-admin', 'password' => 'wrong-synthetic-password'));
    $credentialsEvent = $badCredentials['events'][$eventCount] ?? array();
    $check(
        ($badCredentials['response']['code'] ?? null) === 0
            && ($credentialsEvent['reason'] ?? null) === 'credentials_rejected'
            && array_key_exists('admin_id', $credentialsEvent) && $credentialsEvent['admin_id'] === null,
        'Rejected credentials retain legacy lockout handling and audit only an anonymous reason.'
    );

    $locked = $run($controller, array('username' => 'synthetic-admin', 'password' => 'synthetic-password'));
    $lockEvent = $locked['events'][$eventCount + 1] ?? array();
    $check(
        ($lockEvent['reason'] ?? null) === 'locked'
            && count($locked['model_calls']) === count($badCredentials['model_calls']),
        'Locked attempts are audited without calling the legacy admin lookup.'
    );

    $_POST = $_GET = [];
    $before = count($GLOBALS['legacyAdminAuthEvents']);
    $controller->index();
    $check(count($GLOBALS['legacyAdminAuthEvents']) === $before && $GLOBALS['legacyAdminAuthTemplate'] === 'index.html',
        'Viewing the login page is not an authentication attempt.');
    $_GET = ['my_u' => 'synthetic-compatibility-user'];
    $controller->index();
    $denied = $GLOBALS['legacyAdminAuthEvents'][$before] ?? [];
    $check(($denied['reason'] ?? null) === 'credentials_rejected' && $denied['admin_id'] === null,
        'A rejected compatibility attempt is anonymous.');
    $GLOBALS['legacyAdminAuthCompatAccepted'] = true;
    foreach ([0, 1] as $_iteration) {
        try {
            $controller->index();
        } catch (LegacyAdminAuthFixtureStop $stop) {
        }
    }
    $compat = $GLOBALS['legacyAdminAuthEvents'][$before + 1] ?? [];
    $check(count($GLOBALS['legacyAdminAuthEvents']) === $before + 2 && ($compat['admin_id'] ?? null) === '942'
        && ($compat['action'] ?? null) === 'auth.login.succeeded', 'A new compatibility login is audited once, not every redirect.');

    $before = count($GLOBALS['legacyAdminAuthEvents']);
    foreach (['' => 'admin_account.self_updated', 'synthetic-new-value' => 'auth.password.changed'] as $new => $action) {
        $GLOBALS['legacyAdminAuthPost'] = $_POST = ['username'=>'local-admin','realname'=>'合成',
            'cpassword'=>'synthetic-current','password'=>$new,'rpassword'=>$new];
        try { $controller->ucenter(); } catch (LegacyAdminAuthFixtureStop $stop) {}
        $event = $GLOBALS['legacyAdminAuthEvents'][$before++] ?? [];
        $check(($event['action'] ?? '') === $action && $event['admin_id'] === '942' && $event['reason'] === '',
            'Self-service action observes the committed write without recording private profile data.');
    }
    $GLOBALS['legacyAdminTransaction'] = true;
    $check(!sh_legacy_admin_write_committed(new \app\admin\model\IndexModel()), 'Ambiguous legacy transactions are not reported as committed.');
    $events = sh_legacy_admin_content_receipts([['source'=>23,'id'=>74,'model'=>18,'content'=>'private'],
        ['id'=>75,'source'=>0], ['source'=>101,'id'=>92,'model'=>1]]);
    $check(array_column($events,'object_id')===['74','92'] && array_column($events,'book_id')===['74','']
        && strpos(json_encode($events),'private')===false, 'Copies report only actual IDs and distinguish pages from books.');
    $batch = sh_legacy_admin_content_receipts([['id'=>17]],9);
    $check(count($batch)===1 && $batch[0]['detail']===['submitted'=>9,'confirmed_ids'=>1], 'Batch receipts never infer extra IDs.');

    $check(
        sh_legacy_admin_auth_audit_detail('locked') === array('reason' => 'locked')
            && sh_legacy_admin_auth_audit_detail('synthetic-admin') === array(),
        'Audit detail accepts only a fixed reason enum and rejects arbitrary identity values.'
    );
    $previousErrorLog = ini_get('error_log');
    ini_set('error_log', '/dev/null');
    try {
        $check(
            sh_legacy_admin_auth_audit_append('auth.login.succeeded', 'success', '941', ['fixture_editor']) === false,
            'Unavailable independent audit configuration fails open without a database connection.'
        );
    } finally {
        if (is_string($previousErrorLog)) {
            ini_set('error_log', $previousErrorLog);
        }
    }

    fwrite(STDOUT, "PASS: legacy administrator authentication audit fixture\n");
}
