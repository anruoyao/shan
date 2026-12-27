<?php
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('../core/start.php');
}
require_once('include/abc.seo.php');
require_once('include/wap.fun.php');
$x=$_SERVER['HTTP_USER_AGENT'];
$x=strtolower($x);
if(strstr($x,'spider') || strstr($x,'robot')){
	exit;
}
$my=gpvar('my');
if($my=='home_feature'){
	http_response_code(410);
	exit('WAP 首页推荐接口已停用');
}
if($my=='mk'){
	http_response_code(410);
	exit('当前为动态模式，无需生成页面');
}
if($my=='sitemap'){
	$xxx=sitemap(1,1);
}
if($my=='jindu'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=jindu4wap($id,$xid);
}
if($my=='chapte4pg'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=chapte4pg($id,$xid);
}
if($my=='pgsq'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$uid=gpvar('uid');
	$username=gpvar('username');
	$register_time=gpvar('register_time');
	function pgsq_($id=null,$xid=null,$uid=null,$username=null,$register_time=null){
		global $dsql;
		$time=get_datetime();
		if($uid){
			$x=$dsql->one("select ucode,username,register_time from ay_member where ucode=$uid limit 1",1);
			$uid_2=$x['ucode'];
			$username_2=$x['username'];
			$register_time_2=$x['register_time'];
		}
		if(!$uid || $uid!=$uid_2 || $username!=$username_2 || $register_time!=$register_time_2 || !is_numeric($id)){
			return false;
		}
		if($id && !$xid){
			$x=$dsql->one("select id from ay_member_stow where uid=$uid and id=$id limit 1",1);
			$o=$x['id'];
		}else if($id && $xid && is_numeric($xid)){
			$x=$dsql->one("select id from ay_member_stow where uid=$uid and id=$id and xid=$xid limit 1",1);
			$o=$x['id'];
		}
		if($o){
			$xxx='已收藏';
			$dsql->amd("update ay_member_stow set create_time='$time' where uid=$uid and (id=$id or xid=$xid) limit 1");
		}else{
			if($id && !$xid){
				$ok=$dsql->amd("insert into ay_member_stow (uid,id,xid,create_time) values ('$uid','$id','0','$time')");
			}else if($id && $xid && is_numeric($xid)){
				$x=$dsql->one("select id from ay_member_stow where uid='$uid' and id=$id limit 1",1);
				$o=$x['id'];
				if($o){
					$ok=$dsql->amd("update ay_member_stow set xid=$xid,create_time='$time' where id=$id limit 1");
				}else{
					$ok=$dsql->amd("insert into ay_member_stow (uid,id,xid,create_time) values ('$uid','$id','$xid','$time')");
				}
			}			
			if($ok){
				$dsql->amd("update ay_content set visits=visits+5,update_time='$time',score=score+1 where id=$id limit 1");
				$dsql->amd("update ay_member set score=score+2 where ucode=$uid limit 1");
				$xxx='成功';
			}
		}
		return $xxx;
	}
	$xxx=pgsq_($id,$xid,$uid,$username,$register_time);
}
if($my=='ccbox'){
	$id1=gpvar('id1');
	$id2=gpvar('id2');
	$xxx=SbYoU_neT_comments($id1,$id2,10);
}
if($my=='url2disk'){
	$id=gpvar('id');
	$xxx=url2disk($id);
}
if($my=='url2disknext'){
	$id=gpvar('id');
	$xid=gpvar('xid');
	$xxx=url2disknext($id,$xid);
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
		require_once dirname(__DIR__) . '/include/paragraph-comment-web.fun.php';
		sh_paragraph_web_thread($dsql, true);
	}
	require_once dirname(__DIR__) . '/include/book-review-web.fun.php';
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
	$xxx=ajaxcontent($id,$xid,$ajax_content);
	if (getenv('SH_PULSE_ENABLED') === '1') {
		require_once dirname(__DIR__) . '/include/reader-pulse.fun.php';
		sh_pulse_ajax('wap', $id, $xid, $xxx);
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
		$sutodychapter=$x['sutodychapter'];
		$jinbi=$x['jinbi'];
		if(!$xid){
			if($sutodychapter==1){
				$dsql->amd("update ay_member set sutodychapter=0 where ucode=$uid limit 1");
			}else{
				$dsql->amd("update ay_member set sutodychapter=1 where ucode=$uid limit 1");
			}
			$xxx='ok';
		}else{
			$x=$dsql->one("select id,content from ay_article where xid=$xid limit 1",1);
			$id=$x['id'];
			$content=$x['content'];
			$x=dycontent('jb',$id,$xid,'ajax');
			if(strstr($x,'{697}')){
				$xxx=sbyouNet_Body($xid,$content);
				$xxx=str_replace(array('<div id="bodybox">','</div>'),'',$xxx);
				if (getenv('SH_PULSE_ENABLED') === '1') {
					require_once dirname(__DIR__) . '/include/reader-pulse.fun.php';
					sh_pulse_ajax('wap', $id, $xid, $xxx, true);
				}
			    if($sutodychapter){
			        $c=' checked="checked"';
			        $k='已开启';
			        if($tip_){
			            $sutodychapter_js='<script>sutodychapter('.$xid.');</script>';
			        }
			    }else{
			        $c='';
			        $k='已关闭';
			    }
				$xxx.='
			    <p class="sutodychapter">
			        自动连续订阅章节：
			        <label id="sutodychapter" for="ck1" onclick="sutodychapter()"><input id="ck1" type="checkbox" style="position:relative;top:1px"'.$c.'> '.$k.'</label>
			    </p>';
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
	require_once dirname(__DIR__) . '/include/chapter-discussion.fun.php';
	sh_chapter_discussion_page($dsql);
}
if($my=='xidcmt'){
	require_once dirname(__DIR__) . '/include/paragraph-comment-web.fun.php';
	$xxx = sh_paragraph_web_display($dsql, true);
}
if($my=='idxcmt'){
	require_once dirname(__DIR__) . '/include/paragraph-comment-web.fun.php';
	sh_paragraph_web_publish($dsql, true);
}
echo $xxx;
?>
