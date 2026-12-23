<?php
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once(dirname(__FILE__).'/../../core/start.php');
}
require_once __DIR__.'/include/member.fun.php';
$my=$_POST['my'] ?? $_GET['my'] ?? '';
if(!is_string($my)){
	http_response_code(400);
	return;
}
$xxx='';
if(isset(SH_MEMBER_REVIEW_DELETE_ACTIONS[$my]) || $my==='DEL_yc' || $my==='DEL_all_yc'){
	$xxx=memberdel($my,$_POST['id'] ?? null);
}elseif(($my==='DEL_look' || $my==='DEL_all_look') && session('pboot_ucode')){
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !author_csrf_valid()) {
		http_response_code(403);
		exit;
	}
	$xxx=memberdel($my,$_POST['id'] ?? null);
}elseif(in_array($my,array('DEL_look','DEL_all_look','DEL_fav','DEL_all_fav','DEL_good','DEL_all_good','DEL_bad','DEL_all_bad'),true)){
	$xxx=memberdel($my,isset($_POST['id']) || isset($_GET['id']) ? gpvar('id') : null,
		isset($_POST['lc']) || isset($_GET['lc']) ? gpvar('lc') : '');
}elseif($my==='wb'){
	$sid=gpvar('sid');
	$xxx=wb($sid);
}elseif($my==='minlist'){
	$Readed=gpvar('Readed');
	$xxx=min_list($Readed);
	$xxx.=nologbox();
}elseif($my==='biglist'){
	$xxx=nologbox();
	$Readed=gpvar('Readed');
	$page=gpvar('page');
	$xxx.=big_list($Readed,'js');
}else{
	http_response_code(404);
}
echo $xxx;
?>
