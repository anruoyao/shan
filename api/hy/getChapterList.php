<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
require_once(dirname(__DIR__, 2) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/hy/getChapterList.php', '1');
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

$bookid = isset($_POST['bookid'])
    ? (is_scalar($_POST['bookid']) ? gpvar('bookid') : '')
    : (isset($_GET['bookid']) && is_scalar($_GET['bookid']) ? gpvar('bookid') : '');
$bookid = sh_channel_distribution_positive_int($bookid);
if (!$bookid) {
    ChannelAudit::reason('invalid_request');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求参数错误']);
    return;
}

ChannelAudit::resolvedChannel($qudao);
$sq = 'sq_' . $qudao;
$book = $dsql->one("select status from ay_content where id=$bookid and status=1 and $sq=1 limit 1", 1);
if (!$book) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}

// Only a still-authorized book can produce the NULL xid used for an empty catalog.
$rows = $dsql->all("select a.xid from ay_content b
    left join ay_article a on a.id=b.id and a.status=1
    where b.id=$bookid and b.status=1 and b.$sq=1 order by a.xid asc", 1);
if (!$rows) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}

$chapters = [];
foreach ((array) $rows as $chapter) {
    $xid = (int) ($chapter['xid'] ?? 0);
    if (!$xid) {
        continue;
    }
    $chapters[] = ['chapterId' => $xid, 'chapterNumber' => count($chapters) + 1];
    ChannelAudit::returnedItem($xid, $bookid);
}

$volumes = [];
if ($chapters) {
    $volumes[] = ['volumeId' => $bookid, 'volumeTitle' => '正文', 'volumeNumber' => 1, 'chapters' => $chapters];
} else {
    ChannelAudit::reason('empty_chapters');
}
sh_channel_distribution_json(['code' => 1, 'data' => ['volumes' => $volumes], 'msg' => 'success']);
