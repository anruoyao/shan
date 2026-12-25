<?php
require_once(dirname(__DIR__, 2) . '/include/channel-audit.php');
ChannelAudit::begin('api/hy/getBookList.php', '1');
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
$xxx='';

if($sign!=$sign_){
	$xxx='{"code": 500,"data": "","msg": "身份验证错误"}';
}else{
	ChannelAudit::resolvedChannel($qudao);
	$sq='sq_'.$qudao;
	$dd=$dsql->all("select id from ay_content where status=1 and $sq=1 order by id desc",1);
	foreach($dd as $xx){
		$id=is_array($xx) ? ($xx['id'] ?? 0) : 0;
		if(!$id){
			continue;
		}
		$xxx.='{"id":'.$id.'},';
		ChannelAudit::returnedItem($id);
	}
	if(!$xxx){
		$xxx='{"code": 500,"data": "","msg": "请求数据不存在"}';
	}else{
		$xxx=trim($xxx,',');
		$xxx='{"code": 1,"data": {"books":['.$xxx.']},"msg": "success"}';
	}
}




echo $xxx;
/*
1 success
500 失败
*/
?>
