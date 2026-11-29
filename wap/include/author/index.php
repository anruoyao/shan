<?php
$pbstr='template,author,page';
$pbstr=explode(',',$pbstr);
foreach($pbstr as $v){
	if(!isset($$v)){
		global $$v;
	}
}
$author=$path[2] ?? '';
$page=$path[3] ?? 1;
$author=strip_tags($author);
$author=urldecode($author);
require_once dirname(__DIR__) . '/reader-ui.fun.php';
$sh_reader_profile = sh_reader_profile('author', 0, $author, $page);
$template='author.html';
require_once(dirname(__FILE__)."/../../template/".$template);
?>
