<?php

namespace app\admin\model {
    class IndexModel
    {
        public function getUserLevel($ucode)
        {
            if ($ucode !== 20001) {
                throw new \UnexpectedValueException('Expected the current editor account code.');
            }
            return $GLOBALS['currentLevels'];
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function session($key)
    {
        return $GLOBALS['fixtureSession'][$key] ?? null;
    }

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
    require $root . '/apps/common/AdminController.php';

    $controller = new ReflectionClass(\app\common\AdminController::class);
    $instance = $controller->newInstanceWithoutConstructor();
    $gate = $controller->getMethod('checkLevel');
    $gate->setAccessible(true);

    // An already-signed-in editor sees a new grant immediately.
    $fixtureSession = array('id' => 25, 'ucode' => '20001', 'levels' => array('/Sort/index'));
    $currentLevels = array('/Sort/index', '/BookContract/index');
    if ($gate->invoke($instance) !== true) {
        throw new RuntimeException('A live grant should allow workbench access with stale session levels.');
    }

    // A cached grant must not allow access after revocation. Sort access alone is insufficient.
    $fixtureSession['levels'][] = '/BookContract/index';
    $currentLevels = array('/Sort/index');
    try {
        $gate->invoke($instance);
        throw new RuntimeException('A revoked grant must not allow workbench access.');
    } catch (DomainException $e) {
        if ($e->getMessage() !== '您的账号权限不足，您无法执行该操作！') {
            throw $e;
        }
    }

    $fixtureSession = array('id' => 1);
    if ($gate->invoke($instance) !== true) {
        throw new RuntimeException('The superuser should retain workbench access.');
    }

    echo "PASS: current workbench grants, revocation with stale session, and superuser access\n";
}
