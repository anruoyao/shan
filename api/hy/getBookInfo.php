<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
ChannelAudit::begin('api/hy/getBookInfo.php', '1');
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

if($sign!=$sign_){
	$xxx='{"code": 500,"data": "","msg": "身份验证错误"}';
}else if(!$bookid || !is_numeric($bookid)){
	$xxx='{"code": 500,"data": "","msg": "请求参数错误"}';
}else{
	ChannelAudit::resolvedChannel($qudao);
	$x=$dsql->one("select * from ay_content where id=$bookid limit 1",1);
	$status=is_array($x) ? ($x['status'] ?? 0) : 0;

	if(!$status){
		$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
	}else{
		$id=$x['id'] ?? 0;
		$title=$x['title'] ?? '';
		$author=$x['author'] ?? '';
		$description=(string)($x['description'] ?? '');
		$subtitle=$x['subtitle'] ?? '';

		$ico=(string)($x['ico'] ?? '');
		$scode=$x['scode'] ?? 0;
		$tags=$x['tags'] ?? '';
		$update_time=$x['update_time'] ?? '';
		$update_time=strtotime($update_time);
		$update_time.=substr($update_time,-3);


		if(!strstr($ico,'http')){
			$ico_=ltrim($ico,'/');
			$ico_=ROOT_PATH.'/'.$ico;
			$ico_base64=(is_file($ico_) && is_readable($ico_)) ? base64_encode((string)file_get_contents($ico_)) : '';
		}else{
			$ico_base64='';
		}

		$category=$catarr[$scode] ?? '0,0';
		$x=explode(',',$category,2);
		$sort=$x[0] ?? 0;
		$group=$x[1] ?? 0;
		
		$description=strip_tags($description);
		$description=str_replace(array(PHP_EOL,"	"," ","　","\t","\n","\r"),"",$description);
		$description=str_replace('"','\"',$description);
		$ico=ico($ico,1);
		if($subtitle!=1){
			$subtitle='0';
		}else{
			$subtitle='1';
		}
		$xxx='{
			"id": '.$id.',
			"name": "'.$title.'",
			"author": "'.$author.'",
			"authorId": '.$id.',
			"introduce": "'.$description.'",
			"group": '.$group.',
			"sort": '.$sort.',
			"tags": "'.$tags.'",
			"icon": "'.$ico.'",
			"ico_base64": "'.$ico_base64.'",
			"finish": '.$subtitle.',
			"isbn": "",
			"finishTime": "'.$update_time.'",
			"updateTime": "'.$update_time.'"
		}';
		$xxx='{"code": 1,"data": '.$xxx.',"msg": "success"}';
		ChannelAudit::returnedItem($id, $id);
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
