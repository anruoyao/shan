<?php

namespace app\admin\model {
    class IndexModel
    {
        public function activeAuthorization(string $id, string $ucode): ?array
        {
            if ($ucode !== '20001' || $id !== '25') {
                throw new \UnexpectedValueException('Expected the current editor account code.');
            }
            return ['full'=>$GLOBALS['currentFull'],'levels'=>$GLOBALS['currentLevels'],'roles'=>[]];
        }
        public function getUserMenu($ucode, bool $full) { return []; }
        public function getUserAcode($ucode, bool $full) { return ['cn']; }
        public function getUserAreaTree(...$args) { return []; }
        public function getAreas() { return []; }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function session($key, $value = null)
    {
        if ($value !== null) $GLOBALS['fixtureSession'][$key] = $value;
        return $GLOBALS['fixtureSession'][$key] ?? null;
    }
    function get_mapping(...$args) { return []; }
    function get_tree(...$args) { return []; }

    function error($message)
    {
        throw new DomainException($message);
    }

    define('M', 'admin');
    define('C', 'BookContract');
    define('F', 'index');
    define('URL', '/BookContract/index');

    $root = dirname(__DIR__);
    require $root . '/core/basic/Controller.php';
    require $root . '/apps/common/function.php';
    require $root . '/apps/common/AdminController.php';

    $controller = new ReflectionClass(\app\common\AdminController::class);
    $instance = $controller->newInstanceWithoutConstructor();
    $gate = $controller->getMethod('checkLevel');
    $gate->setAccessible(true);
    $refresh = $controller->getMethod('refreshPermissions');
    $refresh->setAccessible(true);
    $model = new \app\admin\model\IndexModel();

    // An already-signed-in editor sees a new grant immediately.
    $fixtureSession = array('id' => 25, 'ucode' => '20001', 'levels' => array('/Sort/index'));
    $currentLevels = array('/Sort/index', '/BookContract/index');
    $currentFull = false;
    $refresh->invoke($instance,$model);
    if ($gate->invoke($instance) !== true) {
        throw new RuntimeException('A live grant should allow workbench access with stale session levels.');
    }

    // A cached grant must not allow access after revocation. Sort access alone is insufficient.
    $fixtureSession['levels'][] = '/BookContract/index';
    $currentLevels = array('/Sort/index');
    $refresh->invoke($instance,$model);
    try {
        $gate->invoke($instance);
        throw new RuntimeException('A revoked grant must not allow workbench access.');
    } catch (DomainException $e) {
        if ($e->getMessage() !== '您的账号权限不足，您无法执行该操作！') {
            throw $e;
        }
    }

    $currentFull = true;
    $refresh->invoke($instance,$model);
    if ($gate->invoke($instance) !== true) {
        throw new RuntimeException('The superuser should retain workbench access.');
    }

    $currentFull = false;
    $refresh->invoke($instance,$model);
    if (sh_admin_has_full_access()) throw new RuntimeException('Revoked chief session must no longer be trusted.');
    require $root . '/core/view/Parser.php';
    $templates = $root . '/apps/admin/view/default';
    foreach (['system/role.html','system/bookcontract.html','system/syslog.html','content/form.html','content/message.html'] as $name) {
        $compiled = \core\view\Parser::compile($templates, $templates . '/' . $name);
        token_get_all($compiled, TOKEN_PARSE);
        if ($name==='system/role.html' && (substr_count($compiled, 'title="给作者发送站内信"')!==2
            || !str_contains($compiled, "getVar('author_message_allowed')") || substr_count($compiled,"getVar('workbench_levels')")!==2)) {
            throw new RuntimeException('Both role forms need the notice and scoped workbench controls.');
        }
    }
    echo "PASS: live old workbench grants, chief revocation and changed old templates\n";
}
