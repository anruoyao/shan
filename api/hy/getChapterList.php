<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
ChannelAudit::begin('api/hy/getChapterList.php', '1');
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../../core/start.php');
}
require_once(dirname(__FILE__).'/base.inc.php');

$sign=isset($_POST['sign'])
    ? (is_scalar($_POST['sign']) ? gpvar('sign') : '')
    : (isset($_GET['sign']) && is_scalar($_GET['sign']) ? gpvar('sign') : '');
$bookid=isset($_POST['bookid'])
    ? (is_scalar($_POST['bookid']) ? gpvar('bookid') : '')
    : (isset($_GET['bookid']) && is_scalar($_GET['bookid']) ? gpvar('bookid') : '');
$xxx='';
$ii=0;

if($sign!=$sign_){
	$xxx='{"code": 500,"data": "","msg": "身份验证错误"}';
}else if(!$bookid || !is_numeric($bookid)){
	$xxx='{"code": 500,"data": "","msg": "请求参数错误"}';
}else{
	ChannelAudit::resolvedChannel($qudao);
	$x=$dsql->one("select status from ay_content where id=$bookid limit 1",1);
	$status=is_array($x) ? ($x['status'] ?? 0) : 0;
	if(!$status){
		$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
	}else{
		$x=$dsql->one("select xid from ay_article where status=1 and id=$bookid limit $free_chapter,1",1);
		$xid_start=is_array($x) ? ($x['xid'] ?? 0) : 0;
		$dd=$dsql->all("select xid from ay_article where status=1 and id=$bookid order by xid asc",1);
		foreach($dd as $xx){
			$xid=is_array($xx) ? ($xx['xid'] ?? 0) : 0;
			if(!$xid){
				continue;
			}
			$ii++;
			if($xid<$xid_start){
				$is_vip=0;
			}else{
				$is_vip=1;
			}
			$xxx.='{
				"chapterId": '.$xid.',
				"chapterNumber": "'.$ii.'"
			},';
			ChannelAudit::returnedItem($xid, $bookid);
		}
		if(!$xxx){
			$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
		}else{
			$xxx=trim($xxx,',');
			$xxx='{
				"volumeId":'.$bookid.',
				"volumeTitle":"正文",
				"volumeNumber":1,
				"chapters":['.$xxx.']
			}';
			$xxx='{"code": 1,"data": {"volumes": ['.$xxx.']},"msg": "success"}';
		}
	}
}



echo $xxx;
/*
1 success
501 请求参数错误
502 身份验证错误
503 请求数据不存在
504 未知错误
*/
?>
