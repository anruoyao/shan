<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
ChannelAudit::begin('api/hy/getChapterInfo.php', '1');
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
$chapterid=isset($_POST['chapterid'])
    ? (is_scalar($_POST['chapterid']) ? gpvar('chapterid') : '')
    : (isset($_GET['chapterid']) && is_scalar($_GET['chapterid']) ? gpvar('chapterid') : '');
$xxx='';

if($sign!=$sign_){
	$xxx='{"code": 500,"data": "","msg": "身份验证错误"}';
}else if(!$bookid || !is_numeric($bookid) || !$chapterid || !is_numeric($chapterid)){
	$xxx='{"code": 500,"data": "","msg": "请求参数错误"}';
}else{
	ChannelAudit::resolvedChannel($qudao);
	$x=$dsql->one("select update_time from ay_content where id=$bookid limit 1",1);
	$update_time=is_array($x) ? ($x['update_time'] ?? '') : '';
	if(!$update_time){
		$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
	}else{
		$x=$dsql->one("select xtitle,content from ay_article where xid=$chapterid limit 1",1);
		$xtitle=is_array($x) ? ($x['xtitle'] ?? '') : '';
		$content=is_array($x) ? ($x['content'] ?? '') : '';
		if(!$xtitle){
			$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
		}else{
			$content=sbyouNet_Body($chapterid,$content);
			$content=str_replace(array('<div id="bodybox">','</div>','<p>'),'',$content);
			$content=str_replace('</p>','\r\n',$content);
			$content=str_replace('"','\"',$content);

			$x=$dsql->one("select xid from ay_article where status=1 and id=$bookid order by xid asc limit $free_chapter,1",1);
		$xid=is_array($x) ? ($x['xid'] ?? 0) : 0;
			if($xid && $chapterid>=$xid){
				$is_vip='1';
			}else{
				$is_vip='0';
			}

			$update_time=strtotime($update_time);
			$update_time.=substr($update_time,-3);
			if($is_vip==1){
				$free=0;
			}else{
				$free=1;
			}
			$xxx='{
				"id": '.$chapterid.',
				"name": "'.$xtitle.'",
				"content": "'.$content.'",
				"publishTime": '.$update_time.',
				"free":'.$free.'
			}';
			$xxx='{"code": 1,"data": '.$xxx.',"msg": "success"}';
			ChannelAudit::returnedItem($chapterid);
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
