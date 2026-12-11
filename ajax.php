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
	require_once __DIR__ . '/include/paragraph-comment.fun.php';
	$id=gpvar('id');
	$recom=gpvar('recom');
	$re=gpvar('re');
	$go=gpvar('go');
	$pp=gpvar('pp');

	function hf_($id=null,$re=null,$go=null,$recom=null,$pp=null){
		global $dsql,$pcbaseall;
		if(!$id){
			return;
		}
		if($pp){
			$id=filter_var($id,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
			if($id===false){
				return 'reload';
			}
			$visible=sh_paragraph_comment_visible_sql();
		}
		$rei_d='rei'.'d';
		$uidc=session('pboot_ucode');
		if($uidc){
			$x=$dsql->one("select id from ay_member where ucode=$uidc limit 1",1);
			$uidc=$x[id];
		}
		if($go=='go'){
			if(!$re || !is_numeric($re)){
				return false;
			}
			if($re==$id){
				$re='0';
			}
			$recom=strip_tags($recom);
			$recom=str_replace(array('&','|','&gt;','&lt;','script'),'',$recom);
			$recon=str_replace("'",'\'',$recom);
			$recom_=substr_both($recom,0,255);
			if($recom!=$recom_){
				$recom=$recom_.'...';
			}
			$time=date('Y-m-d H:i:s');
			if($pp){
				$uidc_=intval(session('pboot_ucode'));
				$replyTo=intval($re);
				$replyHex=bin2hex(stripslashes($recom));
				$added=$dsql->amd("insert into ay_member_xidcmt_re (id,re_id,comment,uid,status,update_time)
					select id,$replyTo,X'$replyHex',$uidc_,1,'$time' from ay_member_xidcmt where id=$id and $visible");
				if(!$added){
					return 'reload';
				}
			}else{
				$x1="id,re_id,comment,uid,likes,oppose,status,update_time";
				$x2="'$id','$re','$recom','$uidc',0,0,1,'$time'";
				$dsql->amd("insert into ay_member_comment_re ($x1) values ($x2)");
			}
			$xxx='ok';
			return $xxx;
		}else if($go=='del'){
			if($id && $id==$re){
				$dsql->amd("delete from ay_member_comment where id=$re limit 1");
				$dsql->amd("delete from ay_member_comment_re where id=$re");
				$xxx='reload';
			}else{
				$dsql->amd("delete from ay_member_comment_re where $rei_d=$re limit 1");
				$xxx='ok';
			}
			return $xxx;
		}
		if($pp){
			$x=$dsql->one("select * from ay_member_xidcmt where id=$id and $visible limit 1",1);
			if(!$x){
				return 'reload';
			}
			$comment=$x[comment];
			$uid=$x[uid];
			$update_time=$x[update_time];
			$x=explode(' ',$update_time);
			$update_time=$x[0];
			if($uid){
				$x=$dsql->one("select headpic,nickname,username from ay_member where ucode=$uid limit 1",1);
				$headpic=$x[headpic];
				$nickname=$x[nickname];
				if($headpic){
					$headpic=ico($headpic,1);
				}
				if(!$nickname){
					$nickname=$x[username];
				}
			}
			if(!$headpic){
				$x=rand(1,100);
				$headpic=$pcbaseall."uploads/empty/".$x.".gif";
			}
			if(!$nickname){
				$nickname='游客';
			}
			$nickname0=$nickname;
			$xxx='
			<li>
				<div class="pic"><img src="'.$headpic.'"></div>
				<div class="info"><span id="re_name'.$id.'">'.$nickname.'</span>&nbsp;&nbsp;'.$update_time.'</div>
				<div class="words">
					<p>'.$comment.'</p>
				</div>
			</li>';
			$dd=$dsql->all("select * from ay_member_xidcmt_re where status=1 and id=$id order by $rei_d desc",1);
			foreach($dd as $xx){
				$rei_d_=$xx[ $rei_d ];
				$comment=$xx[comment];
				$uid=$xx[uid];
				$update_time=$xx[update_time];
				$re_id=$xx[re_id];
				$ii++;
				$x=explode(' ',$update_time);
				$update_time=$x[0];
				if($uid){
					$x=$dsql->one("select nickname,headpic,username from ay_member where ucode=$uid limit 1",1);
					$nickname=$x[nickname];
					$headpic=$x[headpic];
					$headpic=ico($headpic,1);
					if(!$nickname){
						$nickname=$x[username];
					}
					$dis='';
				}else{
					$x=rand(1,100);
					$headpic=$pcbaseall."uploads/empty/".$x.".gif";
					$nickname='游客';
					$dis=' style="display:none"';
				}
				if($re_id){
					$x=$dsql->one("select * from ay_member_xidcmt_re where $rei_d=$re_id limit 1",1);
					$comment_=$x[comment];
					$uid_=$x[uid];
					if($uid_){
						$x=$dsql->one("select username,nickname from ay_member where ucode=$uid_ limit 1",1);
						$nickname_=$x[nickname];
						if(!$nickname_){
							$nickname_=$x[username];
						}
						$recom_='<span>@'.$nickname_.'：'.$comment_.'</span>';
					}else{
						$recom_='<span>原回复已删除</span>';
					}
				}else{
					$recom_='';
				}
				if($uidc && $uidc==$uid){
					$del='<div class="redel" id="redel'.$rei_d_.'" onclick="hf('.$id.','.$rei_d_.',\'del\')">x</div>';
				}else{
					$del='';
				}
				$list.='
				<li>
					<div class="pic"><img src="'.$headpic.'"></div>
					<div class="info"><span id="re_name'.$rei_d_.'">'.$nickname.'</span>&nbsp;&nbsp;'.$update_time.'</div>
					<div class="words">
						<p>'.$recom_.$comment.'</p>
					</div>
					<div class="cbtn"'.$dis.'>
						<div class="hf" onclick="hf('.$id.','.$rei_d_.')">回复 &gt;</div>
						'.$del.'
					</div>
				</li>';
			}
			if($ii){
				$ret=$ii.'条回复';
				$allre='
				<style>#ulrec li:nth-child(3),#ulrec li:nth-child(4){border:none}</style>
				<li class="allrec">全部回复</li>';
			}else{
				$ret='暂无回复';
				$allre='<li class="norec">暂无回复</li>';
			}
			$list=$xxx.$allre.$list;
			if(!$uidc){
				$btn='未登录';
			}else{
				$btn='提交回复';
			}
			$xxx='
			<div class="reh">
				<div class="rex" onclick="hf()">x</div>
				<div id="ret">'.$ret.'</div>
			</div>
			<ul class="ulc" id="ulrec">'.$list.'</ul>
			<div class="ulc_bg" id="ulc_bg" onclick="hf('.$id.','.$id.')"></div>
			<div class="recbox" id="recbox">
				<input type="hidden" id="re_id" value="'.$id.'">
				<textarea class="recom" id="recom" placeholder="回复 '.$nickname0.'"></textarea>
				<input type="button" class="recombtn" id="recombtn" value="'.$btn.'" onclick="hf('.$id.',\'\',\'go\')">
			</div>';
			return $xxx;
		}else{
			$id = (int) $id;
			$x=$dsql->one("select * from ay_member_comment where id=$id and status=1 limit 1",1);
			if (!$x) {
				return 'reload';
			}
			$name=$x[name];
			$comment=$x[comment];
			$uid=$x[uid];
			$update_time=$x[update_time];
			$x=explode(' ',$update_time);
			$update_time=$x[0];
			if($uid){
				$x=$dsql->one("select headpic,nickname,username from ay_member where id=$uid limit 1",1);
				$headpic=$x[headpic];
				$nickname=$x[nickname];
				$headpic=ico($headpic,1);
				if(!$nickname){
					$nickname=$x[username];
				}
			}else{
				$x=rand(1,100);
				$headpic=$pcbaseall."uploads/empty/".$x.".gif";
			}
			if(!$nickname){
				$nickname=$name;
			}
			if(!$nickname){
				$xxx='reload';
				return $xxx;
			}
			$nickname0=$nickname;
			$xxx='
			<li>
				<div class="pic"><img src="'.$headpic.'"></div>
				<div class="info"><span id="re_name'.$id.'">'.$nickname.'</span>&nbsp;&nbsp;'.$update_time.'</div>
				<div class="words">
					<p>'.$comment.'</p>
				</div>
			</li>';
			$dd=$dsql->all("select * from ay_member_comment_re where status=1 and id=$id order by $rei_d desc",1);
			foreach($dd as $xx){
				$rei_d_=$xx[ $rei_d ];
				$comment=$xx[comment];
				$uid=$xx[uid];
				$update_time=$xx[update_time];
				$re_id=$xx[re_id];
				$ii++;
				$x=explode(' ',$update_time);
				$update_time=$x[0];
				if($uid){
					$x=$dsql->one("select nickname,headpic,username from ay_member where id=$uid limit 1",1);
					$nickname=$x[nickname];
					$headpic=$x[headpic];
					$headpic=ico($headpic,1);
					if(!$nickname){
						$nickname=$x[username];
					}
					$dis='';
				}else{
					$x=rand(1,100);
					$headpic=$pcbaseall."uploads/empty/".$x.".gif";
					$nickname='游客';
					$dis=' style="display:none"';
				}
				if($re_id){
					$x=$dsql->one("select * from ay_member_comment_re where $rei_d=$re_id limit 1",1);
					$comment_=$x[comment];
					$uid_=$x[uid];
					if($uid_){
						$x=$dsql->one("select username,nickname from ay_member where id=$uid_ limit 1",1);
						$nickname_=$x[nickname];
						if(!$nickname_){
							$nickname_=$x[username];
						}
						$recom_='<span>@'.$nickname_.'：'.$comment_.'</span>';
					}else{
						$recom_='<span>原回复已删除</span>';
					}
				}else{
					$recom_='';
				}
				if($uidc && $uidc==$uid){
					$del='<div class="redel" id="redel'.$rei_d_.'" onclick="hf('.$id.','.$rei_d_.',\'del\')">x</div>';
				}else{
					$del='';
				}
				$list.='
				<li>
					<div class="pic"><img src="'.$headpic.'"></div>
					<div class="info"><span id="re_name'.$rei_d_.'">'.$nickname.'</span>&nbsp;&nbsp;'.$update_time.'</div>
					<div class="words">
						<p>'.$recom_.$comment.'</p>
					</div>
					<div class="cbtn"'.$dis.'>
						<div class="hf" onclick="hf('.$id.','.$rei_d_.')">回复 &gt;</div>
						'.$del.'
					</div>
				</li>';
			}
			if($ii){
				$ret=$ii.'条回复';
				$allre='
				<style>#ulrec li:nth-child(3),#ulrec li:nth-child(4){border:none}</style>
				<li class="allrec">全部回复</li>';
			}else{
				$ret='暂无回复';
				$allre='<li class="norec">暂无回复</li>';
			}
			$list=$xxx.$allre.$list;
			if(!$uidc){
				$btn='未登录';
			}else{
				$btn='提交回复';
			}
			$xxx='
			<div class="reh">
				<div class="rex" onclick="hf()">x</div>
				<div id="ret">'.$ret.'</div>
			</div>
			<ul class="ulc" id="ulrec">'.$list.'</ul>
			<div class="ulc_bg" id="ulc_bg" onclick="hf('.$id.','.$id.')"></div>
			<div class="recbox" id="recbox">
				<input type="hidden" id="re_id" value="'.$id.'">
				<textarea class="recom" id="recom" placeholder="回复 '.$nickname0.'"></textarea>
				<input type="button" class="recombtn" id="recombtn" value="'.$btn.'" onclick="hf('.$id.',\'\',\'go\')">
			</div>';
			return $xxx;
		}
	}

	$xxx=hf_($id,$re,$go,$recom,$pp);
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
		$sutodychapter=$x[sutodychapter];
		$jinbi=$x[jinbi];
		if(!$xid){
			if($sutodychapter==1){
				$dsql->amd("update ay_member set sutodychapter=0 where ucode=$uid limit 1");
			}else{
				$dsql->amd("update ay_member set sutodychapter=1 where ucode=$uid limit 1");
			}
			$xxx='ok';
		}else{
			$x=$dsql->one("select id,content from ay_article where xid=$xid limit 1",1);
			$id=$x[id];
			$content=$x[content];
			$x=dycontent('jb',$id,$xid,'ajax');
			if(strstr($x,'{697}')){
				$xxx=sbyouNet_Body($xid,$content);
				$xxx=str_replace(array('<div id="bodybox">','</div>'),'',$xxx);
				if (gpvar('pc_paragraph_comments')) {
					require_once __DIR__ . '/include/paragraph-comment.fun.php';
					$xxx = sh_pc_paragraph_comment_markers($xxx, $xid, $dsql);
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
	require_once __DIR__ . '/include/paragraph-comment.fun.php';
	$visible=sh_paragraph_comment_visible_sql();
	$xid = (int) gpvar('xid');
	$idx = (int) gpvar('idx');
	if ($xid < 1 || $idx < 1 || $idx >= SH_PARAGRAPH_COMMENT_DELETED_BIT) {
		http_response_code(400);
		exit;
	}
	require_once __DIR__ . '/include/reader.fun.php';
	$dd=$dsql->all("select * from ay_member_xidcmt where xid=$xid and idx=$idx and $visible order by id desc",1);
	foreach($dd as $xx){
		$id_=$xx[id];
		$comment=$xx[comment];
		$uid=$xx[uid];
		$update_time=$xx[update_time];
		$x=explode(' ',$update_time);
		$update_time=$x[0];
		if($update_time=='0000-00-00'){
			continue;
		}
		$x=$dsql->one("select nickname,headpic from ay_member where ucode=$uid limit 1",1);
		$nickname=trim((string) ($x['nickname'] ?? ''));
		$headpic=$x[headpic];
		$headpic=ico($headpic,1);
		if (!$nickname || filter_var($nickname, FILTER_VALIDATE_EMAIL)) {
			$nickname='读者';
		}
		$comment=strip_tags($comment);
		$comment=str_replace(array(PHP_EOL,"	"," ","　","\t","\n","\r"),"",$comment);



		$recom_='';
		$nickname_='';
		$x=$dsql->one("select count(*) from ay_member_xidcmt_re where status=1 and id=$id_",1);
		$count=$x['count(*)'];
		if(!$count){
			$count='';
		}else{
			$x=$dsql->one("select * from ay_member_xidcmt_re where status=1 and id=$id_ and re_id=0 order by reid desc limit 1",1);
			$comment_=$x[comment];
			$uid_=$x[uid];
			if($uid_){
				$x=$dsql->one("select nickname from ay_member where ucode=$uid_ limit 1",1);
				$nickname_=trim((string) ($x['nickname'] ?? ''));
			}
			if (!$nickname_ || filter_var($nickname_, FILTER_VALIDATE_EMAIL)) {
				$nickname_='读者';
			}
			if($count>1){
				$ck='<button type="button" class="f2" onclick="hf('.(int) $id_.')">查看全部'.$count.'条回复</button>';
			}else{
				$ck='';
			}
			if ($comment_ !== null && $comment_ !== '') {
				$recom_='<div class="words words2"><p><span><font>'.sh_e($nickname_).'</font>：'.sh_e(html_entity_decode($comment_, ENT_QUOTES | ENT_HTML5, 'UTF-8')).$ck.'</span></p></div>';
			}
		}




		$xxx.='
        <li>
            <div class="pic"><img src="'.sh_e($headpic).'" alt="" loading="lazy"></div>
            <div class="info">
	            '.sh_e($nickname).'
                <time datetime="'.sh_e($update_time).'">'.sh_e($update_time).'</time>
            </div>
            <div class="words">
                <p>'.sh_e(html_entity_decode($comment, ENT_QUOTES | ENT_HTML5, 'UTF-8')).'</p>
            </div>
			<div class="cbtn">
			  <button type="button" class="hf" onclick="hf('.(int) $id_.')">'.$count.'回复</button>
			</div>
			'.$recom_.'
        </li>';
	}
	$xxx = $xxx ? '<ul class="ulc">'.$xxx.'</ul>' : '<p class="sh-paracomment-message">这一段还没有评论</p>';
}
if($my=='idxcmt'){
require_once __DIR__ . '/include/paragraph-comment.fun.php';
	$uid=session('pboot_ucode');
	$xid=gpvar('xid');
	$idx=filter_var(gpvar('idx'),FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1,'max_range'=>SH_PARAGRAPH_COMMENT_DELETED_BIT-1)));
	$comment=gpvar('comment');
	$checkcode=gpvar('checkcode');
	$url=pbcode('article',$xid).'#xidcmt_'.$xid.'_'.$idx;
	if(!$uid){
		$x='抱歉，登录会员才能评论哦！';
		error($x,$url,3);
	}
	if(!$xid || !$idx){
		$x='参数有误！';
		error($x,$url,3);
	}
	if(!$comment){
		$x='请输入你要评论的内容！';
		error($x,$url,3);
	}
	$c=session('xidcmt_'.$xid.'_'.$idx);
	$today=date('Ymd');
	if($c==$today){
		// $x='这个段落今天您已经评论过啦！<br>';
		// success($x,$url,3);
	}
	$comment=strip_tags($comment);
	$comment=str_replace(array(PHP_EOL,"	"," ","　","\t","\n","\r"),"",$comment);
	$update_time=get_datetime();
	$x01="xid,idx,comment,uid,update_time";
	$x02="'$xid','$idx','$comment','$uid','$update_time'";
	$o=$dsql->amd("insert into ay_member_xidcmt ($x01) values ($x02)");
	if($o){
		session('xidcmt_'.$xid.'_'.$idx,$today);
		$x='恭喜，已经成功评论啦！';
		success($x,$url,3);
	}else{
		$x='抱歉，评论失败！';
		error($x,$url,3);
	}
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
