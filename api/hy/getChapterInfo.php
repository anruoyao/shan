<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
require_once(dirname(__DIR__, 2) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/hy/getChapterInfo.php', '1');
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
$chapterid = isset($_POST['chapterid'])
    ? (is_scalar($_POST['chapterid']) ? gpvar('chapterid') : '')
    : (isset($_GET['chapterid']) && is_scalar($_GET['chapterid']) ? gpvar('chapterid') : '');
$bookid = sh_channel_distribution_positive_int($bookid);
$chapterid = sh_channel_distribution_positive_int($chapterid);
if (!$bookid || !$chapterid) {
    ChannelAudit::reason('invalid_request');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求参数错误']);
    return;
}

ChannelAudit::resolvedChannel($qudao);
$sq = 'sq_' . $qudao;
$book = $dsql->one("select update_time from ay_content where id=$bookid and status=1 and $sq=1 limit 1", 1);
if (!$book) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}

// Read the chapter, optional publication timestamps and pay boundary with the same authorization check.
$freeChapterCount = max(0, (int) $free_chapter);
$chapter = $dsql->one("select a.*, (select p.xid from ay_article p where p.id=a.id and p.status=1
        order by p.xid asc limit $freeChapterCount,1) as first_paid_xid from ay_content b
    left join ay_article a on a.id=b.id and a.status=1 and a.xid=$chapterid
    where b.id=$bookid and b.status=1 and b.$sq=1 limit 1", 1);
if (!$chapter) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}
if (empty($chapter['xtitle'])) {
    ChannelAudit::reason('chapter_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}

$body = sh_channel_distribution_plain_text((string) sbyouNet_Body($chapterid, $chapter['content'] ?? ''));
$firstPaidId = (int) ($chapter['first_paid_xid'] ?? 0);
$publishTime = sh_channel_distribution_millis(
    $chapter['first_published_at'] ?? null,
    $chapter['create_time'] ?? null,
    $chapter['created_at'] ?? null,
    $book['update_time'] ?? null
);

ChannelAudit::returnedItem($chapterid);
sh_channel_distribution_json(['code' => 1, 'data' => [
    'id' => $chapterid,
    'name' => strip_tags((string) $chapter['xtitle']),
    'content' => $body,
    'publishTime' => $publishTime,
    'free' => $firstPaidId && $chapterid >= $firstPaidId ? 0 : 1,
], 'msg' => 'success']);
