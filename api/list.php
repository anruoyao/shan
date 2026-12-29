<?php
require_once(dirname(__DIR__) . '/include/channel-audit.php');
require_once(dirname(__DIR__) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/list.php');
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../core/start.php');
}
sh_channel_distribution_headers();
require_once(dirname(__FILE__).'/base.inc.php');

$sign = isset($_POST['sign'])
    ? (is_scalar($_POST['sign']) ? gpvar('sign') : '')
    : (isset($_GET['sign']) && is_scalar($_GET['sign']) ? gpvar('sign') : '');
if ($sign != $secret_) {
    ChannelAudit::reason('authentication_failed');
    sh_channel_distribution_json(['code' => 303, 'content' => '', 'msg' => '签名错误']);
    return;
}

ChannelAudit::resolvedChannel($qudao);
$sq = 'sq_' . $qudao;
$page = isset($_POST['page'])
    ? (is_scalar($_POST['page']) ? gpvar('page') : '')
    : (isset($_GET['page']) && is_scalar($_GET['page']) ? gpvar('page') : '');
$limit = '';
if ($page && is_numeric($page)) {
    $pageNumber = sh_channel_distribution_positive_int($page);
    $pageSize = (int) $onepagenum;
    if ($pageNumber === 0 || $pageSize <= 0 || $pageNumber - 1 > intdiv(PHP_INT_MAX, $pageSize)) {
        sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
        return;
    }
    $offset = ($pageNumber - 1) * $pageSize;
    $limit = "limit $offset,$pageSize";
}

$books = [];
$rows = $dsql->all("select id,title from ay_content force index(669977_net_suis) where status=1 and $sq=1 order by update_time desc $limit", 1);
foreach ((array) $rows as $book) {
    $id = (int) ($book['id'] ?? 0);
    if (!$id) {
        continue;
    }
    $books[] = [
        'bookId' => $id,
        'bookName' => (string) ($book['title'] ?? ''),
        'bookUrl' => $pcbaseall . 'api/book.php?bookId=' . $id . '&uid=' . $uid . '&sign=' . $sign,
    ];
    ChannelAudit::returnedItem($id);
}

sh_channel_distribution_json(['code' => 200, 'content' => $books ?: '', 'msg' => $books ? 'success' : '内容为空']);
