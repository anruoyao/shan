<?php
require_once(dirname(__DIR__) . '/include/channel-audit.php');
ChannelAudit::begin('api/chapter.php');
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../core/start.php');
}
require_once(dirname(__FILE__).'/base.inc.php');

$sign=isset($_POST['sign'])
    ? (is_scalar($_POST['sign']) ? gpvar('sign') : '')
    : (isset($_GET['sign']) && is_scalar($_GET['sign']) ? gpvar('sign') : '');
$bookId=isset($_POST['bookId'])
    ? (is_scalar($_POST['bookId']) ? gpvar('bookId') : '')
    : (isset($_GET['bookId']) && is_scalar($_GET['bookId']) ? gpvar('bookId') : '');
$xxx='';
$ii=0;

if(!$bookId || !is_numeric($bookId)){
	$xxx='{"code": 302,"content": "","msg": "参数格式错误"}';
}else if($sign!=$secret_){
	$xxx='{"code": 303,"content": "","msg": "签名错误"}';
}else{
	ChannelAudit::resolvedChannel($qudao);
	$x=$dsql->one("select update_time from ay_content where id=$bookId limit 1",1);
	$update_time=is_array($x) ? ($x['update_time'] ?? '') : '';
	$dd=$dsql->all("select xid from ay_article force index(669977_net_six) where status=1 and id=$bookId order by xid asc",1);
	foreach((array)$dd as $xx){
		$xid=is_array($xx) ? ($xx['xid'] ?? 0) : 0;
		if(!$xid){
			continue;
		}
		$ii++;
		$xx=$dsql->one("select xtitle from ay_article where xid=$xid limit 1",1);
		$xtitle=is_array($xx) ? ($xx['xtitle'] ?? '') : '';
		$url=$pcbaseall.'api/article.php?bookId='.$bookId.'&chapterId='.$xid.'&uid='.$uid.'&sign='.$sign;
		$xxx.='{"bookId": '.$bookId.',"chapterId": '.$xid.',"chapterIndex": '.$ii.',"chapterName": "'.$xtitle.'","updateDate": "'.$update_time.'","articleUrl": "'.$url.'"},';
		ChannelAudit::returnedItem($xid, $bookId);
	}
	if(!$xxx){
		$xxx='{"code": 200,"content": "","msg": "内容为空"}';
	}else{
		$xxx=trim($xxx,',');
		$xxx='{"code": 200,"content": [{"bookId": '.$bookId.',"chapterList": ['.$xxx.']}],"msg": "success"}';
	}
}



echo $xxx;
/*
200 成功
302 参数格式错误
303 签名错误
*/
?>
