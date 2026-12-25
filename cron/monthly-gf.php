<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('IS_INDEX', true);
define('URL_BIND', 'admin');
$_SERVER['SCRIPT_NAME'] = '/admin.php';
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost';
require dirname(__DIR__) . '/core/init.php';
require_once ROOT_PATH . '/include/gf/monthly-job.php';

global $dsql, $rmb2jinbi;
if (!isset($dsql) || !$dsql) {
    $dsql = \core\database\Mysqli::getInstance();
}
$period = gf_monthly_previous_period();
foreach (array_slice($argv, 1) as $argument) {
    if (strpos($argument, '--month=') === 0) {
        $period = substr($argument, 8);
    } else {
        fwrite(STDERR, "用法：php cron/monthly-gf.php [--month=YYYY-MM]\n");
        exit(2);
    }
}

try {
    $count = gf_monthly_run_job($dsql, $period, $rmb2jinbi);
    fwrite(STDOUT, '稿费统计完成，月份 ' . $period . '，作品数 ' . $count . "\n");
} catch (Throwable $exception) {
    fwrite(STDERR, '稿费统计失败：' . $exception->getMessage() . "\n");
    exit(1);
}
