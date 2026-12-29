<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
require_once(dirname(__DIR__, 2) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/hy/getBookList.php', '1');
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../../core/start.php');
}
sh_channel_distribution_headers();
require_once(dirname(__FILE__).'/base.inc.php');

$sign = isset($_POST['sign'])
    ? (is_scalar($_POST['sign']) ? gpvar('sign') : '')
    : (isset($_GET['sign']) && is_scalar($_GET['sign']) ? gpvar('sign') : '');
if ($sign != $sign_) {
    ChannelAudit::reason('authentication_failed');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '身份验证错误']);
    return;
}

ChannelAudit::resolvedChannel($qudao);
$sq = 'sq_' . $qudao;
$books = [];
$rows = $dsql->all("select id from ay_content where status=1 and $sq=1 order by id desc", 1);
foreach ((array) $rows as $book) {
    $id = (int) ($book['id'] ?? 0);
    if (!$id) {
        continue;
    }
    $books[] = ['id' => $id];
    ChannelAudit::returnedItem($id);
}

if (!$books) {
    ChannelAudit::reason('empty_catalog');
}
sh_channel_distribution_json(['code' => 1, 'data' => ['books' => $books], 'msg' => 'success']);
