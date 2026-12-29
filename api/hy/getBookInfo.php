<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
require_once(dirname(__DIR__, 2) . '/include/book-description.fun.php');
require_once(dirname(__DIR__, 2) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/hy/getBookInfo.php', '1');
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
$book = $dsql->one("select * from ay_content where id=$bookid and status=1 and $sq=1 limit 1", 1);
if (empty($book['id'])) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 500, 'data' => '', 'msg' => '请求数据不存在']);
    return;
}

$cover = (string) ($book['ico'] ?? '');
$coverBase64 = '';
if (!strstr($cover, 'http')) {
    $coverPath = ROOT_PATH . '/' . $cover;
    if (is_file($coverPath) && is_readable($coverPath)) {
        $coverBase64 = base64_encode((string) file_get_contents($coverPath));
    }
}
$category = explode(',', $catarr[$book['scode'] ?? 0] ?? '0,0', 2);
$updateTime = sh_channel_distribution_millis($book['update_time'] ?? null, $book['create_time'] ?? null, $book['date'] ?? null);
$finish = ($book['subtitle'] ?? 0) == 1 ? 1 : 0;
// The legacy book row has no recorded completion date; retain the book time as the compatibility fallback.
$finishTime = $finish ? $updateTime : 0;

ChannelAudit::returnedItem($bookid, $bookid);
sh_channel_distribution_json(['code' => 1, 'data' => [
    'id' => $bookid,
    'name' => strip_tags((string) ($book['title'] ?? '')),
    'author' => strip_tags((string) ($book['author'] ?? '')),
    'authorId' => $bookid,
    'introduce' => sh_book_description_distribution($book['description'] ?? ''),
    'group' => (int) ($category[1] ?? 0),
    'sort' => (int) ($category[0] ?? 0),
    'tags' => strip_tags((string) ($book['tags'] ?? '')),
    'icon' => (string) ico($cover, 1),
    'ico_base64' => $coverBase64,
    'finish' => $finish,
    'isbn' => '',
    'finishTime' => $finishTime,
    'updateTime' => $updateTime,
], 'msg' => 'success']);
