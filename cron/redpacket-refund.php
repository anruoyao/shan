<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('IS_INDEX', true);
define('URL_BIND', 'home');
define('PB_FILE', __FILE__);
$_SERVER['SCRIPT_NAME'] = '/redpacket.php';
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost';
require dirname(__DIR__) . '/core/init.php';
require_once ROOT_PATH . '/include/club.fun.php';

try {
    // 定时限量处理，避免单次任务积压。并行运行由红包行锁与退款标记保证不会多退。
    $model = new app\home\model\RedPacketModel(sh_club_database());
    $count = $model->refundExpired(500);
    fwrite(STDOUT, "已退回 {$count} 笔过期红包的未领取本金。\n");
} catch (Throwable $e) {
    fwrite(STDERR, '红包退款失败，请检查数据库和红包流水：' . $e::class . "\n");
    exit(1);
}
