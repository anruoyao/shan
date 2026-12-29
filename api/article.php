<?php
require_once(dirname(__DIR__) . '/include/channel-audit.php');
require_once(dirname(__DIR__) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/article.php');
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
$chapterId = isset($_POST['chapterId'])
    ? (is_scalar($_POST['chapterId']) ? gpvar('chapterId') : '')
    : (isset($_GET['chapterId']) && is_scalar($_GET['chapterId']) ? gpvar('chapterId') : '');
$bookId = sh_channel_distribution_positive_int($bookId);
$chapterId = sh_channel_distribution_positive_int($chapterId);
if (!$bookId || !$chapterId) {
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
if (empty($book['update_time'])) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}

$chapter = $dsql->one("select a.xtitle,a.content from ay_content b
    left join ay_article a on a.id=b.id and a.status=1 and a.xid=$chapterId
    where b.id=$bookId and b.status=1 and b.$sq=1 limit 1", 1);
if (!$chapter) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}
if (empty($chapter['xtitle'])) {
    ChannelAudit::reason('chapter_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}

$body = (string) sbyouNet_Body($chapterId, $chapter['content'] ?? '');
$body = str_replace(['<div id="bodybox">', '</div>', '<p>', '</p>'], ['', '', '', "\r\n"], $body);
ChannelAudit::returnedItem($chapterId);
sh_channel_distribution_json(['code' => 200, 'content' => [
    'chapterName' => (string) $chapter['xtitle'],
    'chapterContent' => $body,
    'updateDate' => (string) $book['update_time'],
], 'msg' => 'success']);
