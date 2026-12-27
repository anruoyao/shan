<?php
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('core/start.php');
}
$x=$_SERVER['HTTP_USER_AGENT'];
$x=strtolower($x);
if(strstr($x,'spider') || strstr($x,'robot')){
	exit;
}
$my=gpvar('my');
if($my=='mk'){
	http_response_code(410);
	exit('当前为动态模式，无需生成页面');
}
if($my=='sitemap'){
	sitemap(1);
}
if($my=='bwjp' || $my=='randBOX'){
	$id1=gpvar('id1');
	$id2=gpvar('id2');
	$xxx=SByou_Net_rand($my,$id1,$id2);
}
if($my=='NewAdmin'){
	$num=gpvar('id1');
	$xxx=sbyou_NET_newList(10);
}
if($my=='SingleMid' || $my=='SingleCookie'){
	$cookie=gpvar('cookie');
	$uid=gpvar('uid');
	$username=gpvar('username');
	$register_time=gpvar('register_time');
	$xxx=xxx_SingleReaded($my,$cookie,$uid,$username,$register_time);
}
if($my=='MoreMid' || $my=='MoreCookie'){
	$cookie=gpvar('cookie');
	$uid=gpvar('uid');
	$username=gpvar('username');
	$register_time=gpvar('register_time');
	$xxx=xxx_MoreReaded($my,$cookie,$uid,$username,$register_time);
}
if($my=='NumCoMain'){
	$nid=gpvar('nid');
	$mcodeid=gpvar('mcodeid');
	$obj=gpvar('obj');
	$xxx=SByou_Net_NumCoMain($nid,$mcodeid,$obj);
}
if($my=='jindu'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=jindu($id,$xid);
}
if($my=='ccbox'){
	$id1=(int) gpvar('id1');
	$id2=max(1, (int) gpvar('id2'));
	$xxx=SbYoU_neT_comments($id1,$id2,10,true);
}
if($my=='commentRand'){
	$id=gpvar('id');
	$num=gpvar('num');
	$xxx=insertComment($id,$num);
}
if($my=='url2disk'){
	$xid=gpvar('xid');
	$xxx=url2disk($xid);
	if (gpvar('pc_paragraph_comments') && !strstr($xxx, 'class="tip_"')) {
		require_once __DIR__ . '/include/paragraph-comment.fun.php';
		$xxx = sh_pc_paragraph_comment_markers($xxx, $xid, $dsql);
	}
}
if($my=='url2disknext'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=url2disknext($id,$xid);
}
if($my=='maketxt'){
	$scode=gpvar('scode');
	$id=gpvar('id');
	$txtid=gpvar('txtid');
	$total=gpvar('total');
	$filename=gpvar('filename');
	$xxx=maketxt($scode,$id,$txtid,$total,$filename);
}
if($my=='v' || $my=='l' || $my=='o' || $my=='f'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$uid=gpvar('uid');
	$username=gpvar('username');
	$register_time=gpvar('register_time');
	$xxx_cookie=gpvar('xxx_cookie');
	if($id && $xid!='no'){
		$xxx=vlof($my,$id,$xid,$xxx_cookie,$uid,$username,$register_time);
	}else if($xid=='no'){
		$xxx=true;
	}
	if($my=='v' && $xxx_cookie!='1' && $xxx_cookie!='2'){
		insertComment($id,1);
	}
}
if($my=='axd_free'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=axd_session($id,$xid);
}
if($my=='hf'){
	if (($_GET['pp'] ?? $_POST['pp'] ?? '') === '1') {
		require_once __DIR__ . '/include/paragraph-comment-web.fun.php';
		sh_paragraph_web_thread($dsql, false);
	}
	require_once __DIR__ . '/include/book-review-web.fun.php';
	sh_book_review_web_dispatch($dsql);
}
if($my=='read_xxx'){
	$xid=gpvar('xid');
	$xxx=read_xxx($xid);
}
if($my=='xxxaxd'){
	$id=gpvar('id');
	$hash=gpvar('hash');
	$more=gpvar('more');
	$xxx=xxxaxd($id,$hash,$more);
}
if($my=='ajaxcontent'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$ajax_content=gpvar('ajax_content');
	$xxx=ajaxcontent($id,$xid,$ajax_content,gpvar('pc_paragraph_comments') == '1');
	if (getenv('SH_PULSE_ENABLED') === '1') {
		require_once __DIR__ . '/include/reader-pulse.fun.php';
		sh_pulse_ajax('pc', $id, $xid, $xxx);
	}
}
if($my=='lastread'){
	$id=gpvar('id');
	$cookie=gpvar('cookie');
	$uid=gpvar('uid');
	$username=gpvar('username');
	$register_time=gpvar('register_time');
	$xxx=lastread($id,$cookie,$uid,$username,$register_time);
}
if($my=='sutodychapter'){
	$xid=gpvar('xid');
	$uid=session('pboot_ucode');
	if(!$uid){
		$xxx='login';
	}else{
		$x=$dsql->one("select sutodychapter,jinbi from ay_member where ucode=$uid limit 1",1);
		$sutodychapter=$x['sutodychapter'] ?? 0;
		$jinbi=$x['jinbi'] ?? 0;
		if(!$xid){
			if($sutodychapter==1){
				$dsql->amd("update ay_member set sutodychapter=0 where ucode=$uid limit 1");
			}else{
				$dsql->amd("update ay_member set sutodychapter=1 where ucode=$uid limit 1");
			}
			$xxx='ok';
		}else{
			$x=$dsql->one("select id,content from ay_article where xid=$xid limit 1",1);
			$id=$x['id'] ?? 0;
			$content=$x['content'] ?? '';
			$x=dycontent('jb',$id,$xid,'ajax');
			if(strstr($x,'{697}')){
				$xxx=sbyouNet_Body($xid,$content);
				$xxx=str_replace(array('<div id="bodybox">','</div>'),'',$xxx);
				if (gpvar('pc_paragraph_comments')) {
					require_once __DIR__ . '/include/paragraph-comment.fun.php';
					$xxx = sh_pc_paragraph_comment_markers($xxx, $xid, $dsql);
				}
				if (getenv('SH_PULSE_ENABLED') === '1') {
					require_once __DIR__ . '/include/reader-pulse.fun.php';
					sh_pulse_ajax('pc', $id, $xid, $xxx, true);
				}
			}else if($x=='login'){
				$xxx=$x;
			}else if($x=='pay'){
				$xxx=$x;
				$url=pbcode('member','pay','content_'.$id.'_'.$xid,'all');
				$xxx.=','.$url;
			}else{
				$xxx='';
			}
		}
	}
}
if($my=='chapter_discussion'){
	require_once __DIR__ . '/include/chapter-discussion.fun.php';
	sh_chapter_discussion_page($dsql);
}
if($my=='xidcmt'){
	require_once __DIR__ . '/include/paragraph-comment-web.fun.php';
	$xxx = sh_paragraph_web_display($dsql, false);
}
if($my=='idxcmt'){
	require_once __DIR__ . '/include/paragraph-comment-web.fun.php';
	sh_paragraph_web_publish($dsql, false);
}
if($my=='lang'){
	$lang_xx=gpvar('lang_xx');
	$href=gpvar('href');
	$xxx=langbtn($lang_xx,$href);
}else{
	if($lang!='cn'){
		$xxx=lang_content($xxx,$lang);
	}
}
echo $xxx;
?>
