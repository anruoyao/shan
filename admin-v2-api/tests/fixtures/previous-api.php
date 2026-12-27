<?php
declare(strict_types=1);

// Exercise historical standalone-token fixtures only in the owned 13306 schemas.
// Not included in the release. The public entry always uses the source directory.
if (!in_array(PHP_SAPI, ['cli','cli-server'], true)
    || !preg_match('~^mysql:host=127\.0\.0\.1;port=13306;dbname=shan_admin_v2_test[a-z0-9_]*;charset=utf8mb4$~D', (string)getenv('ADMIN_V2_DSN'))) {
    throw new RuntimeException('Only the local isolated HTTP fixtures may load the previous account provider.');
}
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Shan\\AdminV2\\')) {
        require_once dirname(__DIR__,2).'/src/'.substr($class,strlen('Shan\\AdminV2\\')).'.php';
    }
});
(new Shan\AdminV2\App(Shan\AdminV2\Database::connect(), Shan\AdminV2\Database::connectLegacy(), false))->run();
