<?php
require_once(dirname(__DIR__) . '/include/channel-audit.php');
require_once(dirname(__DIR__) . '/include/book-description.fun.php');
require_once(dirname(__DIR__) . '/include/channel-distribution.fun.php');
ChannelAudit::begin('api/book.php');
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
$book = $dsql->one("select * from ay_content where id=$bookId and status=1 and $sq=1 limit 1", 1);
if (empty($book['id'])) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
    return;
}

$chapter = $dsql->one("select a.xid,a.xtitle from ay_content b
    left join ay_article a on a.id=b.id and a.status=1
    where b.id=$bookId and b.status=1 and b.$sq=1 order by a.xid desc limit 1", 1);
if (!$chapter) {
    ChannelAudit::reason('book_unavailable');
    sh_channel_distribution_json(['code' => 200, 'content' => '', 'msg' => '内容为空']);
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
$scode = (int) ($book['scode'] ?? 0);
$category = $dsql->one("select name from ay_content_sort where scode=$scode limit 1", 1);
$chapterUrl = $pcbaseall . 'api/chapter.php?bookId=' . $bookId . '&uid=' . $uid . '&sign=' . $sign;

ChannelAudit::returnedItem($bookId, $bookId);
sh_channel_distribution_json(['code' => 200, 'content' => [
    'authorPename' => (string) ($book['author'] ?? ''),
    'bookId' => $bookId,
    'bookName' => (string) ($book['title'] ?? ''),
    'bookStatus' => empty($book['subtitle']) ? 0 : 1,
    'categoryId' => $scode,
    'categoryName' => (string) ($category['name'] ?? ''),
    'coverImageUrl' => (string) ico($cover, 1),
    'coverImageBase64' => $coverBase64,
    'introduction' => sh_book_description_distribution($book['description'] ?? ''),
    'keyWord' => (string) ($book['tags'] ?? ''),
    'lastUpdateChapterName' => (string) ($chapter['xtitle'] ?? ''),
    'lastUpdateChapterDate' => (string) ($book['update_time'] ?? ''),
    'wordCount' => (int) ($book['subscode'] ?? 0),
    'chapterUrl' => $chapterUrl,
], 'msg' => 'success']);
