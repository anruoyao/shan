<?php
require_once(dirname(__DIR__) . '/include/channel-audit.php');
require_once(dirname(__DIR__) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/chapter.php');
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../core/start.php');
}
sh_channel_distribution_headers();
require_once(dirname(__FILE__).'/base.inc.php');

$bookId = isset($_POST['bookId'])
    ? (is_scalar($_POST['bookId']) ? gpvar('bookId') : '')
    : (isset($_GET['bookId']) && is_scalar($_GET['bookId']) ? gpvar('bookId') : '');
$bookId = sh_channel_distribution_positive_int($bookId);
if (!$bookId) {
    ChannelAudit::reason('invalid_request');
    sh_channel_distribution_json(['code' => 302, 'content' => '', 'msg' => '参数格式错误']);
    return;
}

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
$book = $dsql->one("select update_time from ay_content where id=$bookId and status=1 and $sq=1 limit 1", 1);
if (!$book) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}

// Missing book yields no rows; an available book without chapters yields a NULL xid.
$rows = $dsql->all("select a.xid,a.xtitle from ay_content b
    left join ay_article a force index(669977_net_six) on a.id=b.id and a.status=1
    where b.id=$bookId and b.status=1 and b.$sq=1 order by a.xid asc", 1);
if (!$rows) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}

$chapters = [];
foreach ((array) $rows as $chapter) {
    $xid = (int) ($chapter['xid'] ?? 0);
    if (!$xid) {
        continue;
    }
    $chapters[] = [
        'bookId' => $bookId,
        'chapterId' => $xid,
        'chapterIndex' => count($chapters) + 1,
        'chapterName' => (string) ($chapter['xtitle'] ?? ''),
        'updateDate' => (string) ($book['update_time'] ?? ''),
        'articleUrl' => $pcbaseall . 'api/article.php?bookId=' . $bookId . '&chapterId=' . $xid . '&uid=' . $uid . '&sign=' . $sign,
    ];
    ChannelAudit::returnedItem($xid, $bookId);
}

if (!$chapters) {
    ChannelAudit::reason('empty_chapters');
}
sh_channel_distribution_json([
    'code' => 200,
    'content' => $chapters ? [['bookId' => $bookId, 'chapterList' => $chapters]] : '',
    'msg' => $chapters ? 'success' : '内容为空',
]);
