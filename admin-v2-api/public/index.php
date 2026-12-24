<?php
declare(strict_types=1);

use Shan\AdminV2\App;
use Shan\AdminV2\Database;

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

try {
    (new App(Database::connect(), Database::connectLegacy()))->run();
} catch (Throwable $e) {
    error_log('admin-v2 bootstrap failed: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['code' => 503, 'msg' => '后台服务尚未就绪，请检查配置和数据库迁移。', 'data' => null], JSON_UNESCAPED_UNICODE);
}
