<?php
declare(strict_types=1);

use Shan\AdminV2\{CommentDesk,ConsoleOperation as Op,Editorial,ReviewMessage};

const TEST_UNIFIED_DIRECTORY = true;
require __DIR__.'/isolated-console.php';
require dirname(__DIR__,2).'/include/member/include/author-inbox.fun.php';
require dirname(__DIR__,2).'/include/member/include/member.fun.php';
function is_mobile(): bool { return false; }
function pbcode($group,$route): string { return "?$group/$route/"; }
temporaryFixture($db,'ay_v2_operations');
$tables=['ay_area','ay_role','ay_role_area','ay_user','ay_user_role','ay_role_level','ay_member','ay_content','ay_article',
    'ay_member_add_update','ay_author_notice','ay_member_comment','ay_jin'];
foreach ($tables as $table) checkConsole(!$legacy->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn(),'empty fixture '.$table);
putenv('ADMIN_V2_BRIDGE_ENABLED=1');
putenv('ADMIN_V2_BRIDGE_ORIGIN=https://console.invalid');
putenv('ADMIN_V2_SCHEDULE_ENABLED=1');
$_SERVER=['HTTPS'=>'on','HTTP_HOST'=>'console.invalid','HTTP_ORIGIN'=>'https://console.invalid','REQUEST_METHOD'=>'POST'];
$login=static function(int $id) use ($db,$identity,$rbac,$auth): array {
    $family=$_COOKIE[ShanAdminHandoff::FAMILY]=bin2hex(random_bytes(32));
    $pass=$_COOKIE[ShanAdminHandoff::PASS]=bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ay_v2_handoffs(family_hash,legacy_id,legacy_ucode,login_count,issued_at,valid_until,pass_hash,pass_until)
        VALUES (?,?,?,3,UTC_TIMESTAMP(6),UTC_TIMESTAMP()+INTERVAL 1 HOUR,?,UTC_TIMESTAMP()+INTERVAL 1 MINUTE)')
        ->execute([hash('sha256',$family),$id,(string) (10900+$id),hash('sha256',$pass)]);
    $_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
    return $auth->authenticate();
};
$ops=new Op($db,$rbac,$audit);
$editor=new Editorial($legacy,$rbac,$ops);
$mail=new ReviewMessage($legacy,$rbac,$ops);
$comments=new CommentDesk($legacy,$rbac,$ops);
$command=static fn(array $p):array=>$p+['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true];
$change=static fn(array $a,int $book,int $chapter,string $act,array $values=[]):array=>$command(
    ['action'=>$act,'version'=>$editor->detail($a,$book,$chapter)['version']]+($values ? ['changes'=>$values] : []));
try {
    foreach (['cn','en'] as $area) fixtureRow($legacy,'ay_area',['acode'=>$area]);
    foreach ([21=>'R101',22=>'R102',24=>'R104',25=>'R105'] as $id=>$rcode) {
        fixtureRow($legacy,'ay_role',['rcode'=>$rcode]);
        fixtureRow($legacy,'ay_role_area',['rcode'=>$rcode,'acode'=>'cn']);
        fixtureRow($legacy,'ay_role_level',['rcode'=>$rcode,'level'=>$id===25?'/admin/Sort/index':'/Sort/index']);
        fixtureRow($legacy,'ay_role_level',['rcode'=>$rcode,'level'=>'/admin/MemberComment/index']);
        fixtureRow($legacy,'ay_user',['id'=>$id,'ucode'=>(string)(10900+$id),'username'=>'隔离编辑'.$id,'status'=>1,'login_count'=>3]);
        fixtureRow($legacy,'ay_user_role',['ucode'=>(string)(10900+$id),'rcode'=>$rcode]);
        if ($id!==24) fixtureRow($legacy,'ay_role_level',['rcode'=>$rcode,'level'=>ShanEditorialAccess::MESSAGE_LEVEL]);
    }
    fixtureRow($legacy,'ay_role_level',['rcode'=>'R102','level'=>'/admin/MemberComment/del']);
    // A grant without the underlying book/review capability does not enable chapter review or cover changes.
    foreach (array_keys(ShanEditorialAccess::WORKBENCH_LEVELS) as $level) fixtureRow($legacy,'ay_role_level',['rcode'=>'R105','level'=>$level]);
    $seed=file_get_contents(dirname(__DIR__,2).'/upgrade/sql/20261228_shared_review_grants.sql');
    $legacy->exec('LOCK TABLES ay_role READ, ay_role_level WRITE, ay_role_level AS prior_grant WRITE');
    try { checkConsole($legacy->exec($seed)===6 && $legacy->exec($seed)===0,'repeat locked seed only inserts six grants for R101/R102'); }
    finally { $legacy->exec('UNLOCK TABLES'); }
    foreach ([81=>['合成作者',1,2],82=>['账号@不展示',1,2],83=>['停用作者',0,2],84=>['非作者',1,0]] as $uid=>[$nick,$status,$sign]) {
        fixtureRow($legacy,'ay_member',['id'=>1000+$uid,'ucode'=>$uid,'nickname'=>$nick,'username'=>'not-returned-'.$uid,'status'=>$status,'sign'=>$sign]);
    }
    foreach ([51=>[0,'cn',81,2],52=>[10922,'cn',82,2],53=>[0,'cn',81,1],54=>[0,'en',81,2],55=>[0,'cn',4,2],
        56=>[0,'cn',83,2],57=>[10921,'cn',81,2],58=>[0,'cn',84,2]] as $id=>[$ucode,$area,$uid,$status]) {
        fixtureRow($legacy,'ay_content',['id'=>$id,'mcode'=>18,'ucode'=>$ucode,'acode'=>$area,'uid'=>$uid,'title'=>'合成 &amp; 作品 '.$id,'status'=>$status]);
    }
    $plain="<div>　　统校第一段</div>\n<div><br /></div>\n<div>第二段 &amp; 校对前</div>";
    $rich='<div style="font-family: 宋体; margin:0; color:rgb(0,0,0); line-height:1.6"><b>印样</b> 原注</div>';
    $long='<div>'.str_repeat('合成旧文',5100).'</div>';
    foreach ([101=>[51,2,$plain],102=>[51,2,$rich],103=>[51,2,$long],104=>[51,2,'{697}1,8'],105=>[51,1,$plain],
        106=>[52,2,$plain],107=>[51,2,'<section><img src="/fixture.png">旧图</section>'],108=>[51,2,'<p>未送审修改</p>'],
        109=>[51,2,'已存外部来源: http://example.invalid']] as $xid=>[$id,$status,$content]) {
        fixtureRow($legacy,'ay_article',['xid'=>$xid,'id'=>$id,'xtitle'=>'章节 '.$xid,'content'=>$content,'status'=>$status,
            'writing_submitted_at'=>'2026-01-02 02:00:00','writing_words'=>741]);
    }
    fixtureRow($legacy,'ay_member_add_update',['xid'=>101,'update_time'=>'2090-02-01 06:30:00']);
    $main=$login(21);
    checkConsole($editor->detail($main,51,0)['canReview'] && $editor->detail($main,51,0)['canEdit'],'main can work on shared pending books');
    checkConsole(!$editor->detail($main,53,0)['canEdit'] && !$editor->detail($main,51,105)['canReview'],'unassigned published items remain read-only');
    checkConsole(!$editor->detail($main,51,0)['canPromote'] && !$editor->detail($main,51,0)['canRetire'],'no new display or retire scope');
    rejected(404,fn()=>$editor->detail($main,52,0));
    rejected(404,fn()=>$editor->detail($main,54,0));
    rejected(403,fn()=>$editor->submit($main,53,0,$change($main,53,0,'withdraw')));
    $a=$editor->detail($main,51,101);
    checkConsole($a['plain'] && $a['body']==="　　统校第一段\n\n\n第二段 & 校对前" && !isset($a['content']),'div reading projection, blank paragraph and indentation');
    $wrong=$change($main,51,101,'edit',['body'=>'此值不可保存','status'=>1]);
    rejected(422,fn()=>$editor->submit($main,51,101,$wrong));
    $correction="　　私稿校对后 <符号>\n\n第二段 {697} http://example.invalid 697img";
    $payload=$change($main,51,101,'edit',['body'=>$correction]);
    $check=$editor->submit($main,51,101,$payload);
    checkConsole($check['state']==='success','main saves plain legacy div chapter');
    $saved=$legacy->query('SELECT * FROM ay_article WHERE xid=101')->fetch();
    checkConsole($saved['id']===51 && $saved['status']===2 && $saved['first_published_at']===null && (int)$saved['writing_words']===741
        && str_contains($saved['content'],'&lt;符号&gt;') && !str_contains($saved['content'],'{697}') && !str_contains($saved['content'],'http')
        && !str_contains($saved['content'],'697img') && $editor->detail($main,51,101)['body']===$correction
        && $legacy->query('SELECT update_time FROM ay_member_add_update WHERE xid=101')->fetchColumn()==='2090-02-01 06:30:00',
        'preserve status, appointment, publishing facts and escape template/legacy source markers');
    rejected(409,fn()=>$editor->submit($main,51,101,$payload));
    $b=$editor->detail($main,51,102);
    checkConsole(!$b['plain'] && array_column($b['proofSegments'],'text')===['印样',' 原注'],'styled markup exposed as plain spans only');
    $slot=$b['proofSegments'][0]['index'];
    rejected(422,fn()=>$editor->submit($main,51,102,$change($main,51,102,'edit',['segments'=>[1=>'tag overridden']])));
    checkConsole($editor->submit($main,51,102,$change($main,51,102,'edit',['segments'=>[$slot=>'印样修正 <b>']]))['state']==='success'
        && $legacy->query('SELECT content FROM ay_article WHERE xid=102')->fetchColumn()===str_replace('印样','印样修正 &lt;b&gt;',$rich),
        'save only modified text, preserving exact rich layout');
    checkConsole($editor->submit($main,51,103,$change($main,51,103,'edit',['body'=>str_repeat('长章补正',5200)]))['state']==='success','long native chapter >48,000 bytes');
    foreach ([104,107,109] as $xid) {
        $blocked=$editor->detail($main,51,$xid);
        checkConsole(!$blocked['plain'] && !$blocked['proofSegments'] && $blocked['proofReason'],'format fallback '.$xid);
        rejected(422,fn()=>$editor->submit($main,51,$xid,$change($main,51,$xid,'edit',['body'=>'替换被拒绝'])));
    }
    fixtureRow($legacy,'ay_jin',['key'=>'专用替换测试词']);
    rejected(409,fn()=>$editor->submit($main,51,108,$change($main,51,108,'edit',['body'=>'含有专用替换测试词'])));
    $stale=$change($main,51,108,'edit',['body'=>'过时的正文']);
    $legacy->exec("UPDATE ay_article SET content='<p>作者刚改</p>' WHERE xid=108");
    rejected(409,fn()=>$editor->submit($main,51,108,$stale));

    $chapter=$mail->preview($main,51,101);
    $book=$mail->preview($main,51,0);
    checkConsole($chapter['authorId']==='81' && $chapter['chapterId']===101 && $book['bookTitle']==='合成 & 作品 51'
        && $book['chapterId']===null && !isset($chapter['body'],$chapter['username']), 'only verifiable context is returned');
    $msg=$command(['message'=>"合成修稿意见\n保密措辞 🌊",'version'=>$chapter['version']]);
    rejected(422,fn()=>$mail->send($main,51,101,$msg+['recipient'=>'82']));
    rejected(404,fn()=>$mail->preview($main,51,106));
    rejected(404,fn()=>$mail->preview($main,52,106));
    foreach ([55,56,58] as $id) rejected(409,fn()=>$mail->preview($main,$id,0));
    $legacy->exec("UPDATE ay_article SET xtitle='作者改题' WHERE xid=101");
    rejected(409,fn()=>$mail->send($main,51,101,$msg));
    $legacy->exec("UPDATE ay_article SET xtitle='章节 101' WHERE xid=101");
    $legacy->exec('UPDATE ay_content SET uid=82 WHERE id=51');
    rejected(409,fn()=>$mail->send($main,51,101,$msg));
    $legacy->exec('UPDATE ay_content SET uid=81 WHERE id=51');
    checkConsole($mail->send($main,51,101,$msg)['state']==='success','locked chapter send');
    rejected(409,fn()=>$mail->send($main,51,101,$msg));
    checkConsole($mail->send($main,51,0,$command(['message'=>'作品简介请补充','version'=>$book['version']]))['state']==='success','work context send');
    $inbox=sh_inbox_data($legacy,81,'editor',false);
    checkConsole($inbox['counts']['editor']===2 && str_contains($inbox['items'][1]['body'],'章节 #101')
        && !str_contains($inbox['items'][1]['body'],'私稿校对后') && !str_contains($inbox['items'][0]['body'],'关联章节'), 'two messages, no draft body and no duplicate');
    checkConsole(sh_inbox_target($inbox['items'][0])===['打开作品管理',author_book_url('yc_chapter',51)],'owned inbox work link');
    $legacy->exec('UPDATE ay_content SET uid=82 WHERE id=51');
    checkConsole(!sh_inbox_target(sh_inbox_data($legacy,81,'editor',false)['items'][0]) && !sh_inbox_data($legacy,82,'editor',false)['items'],'transfer removes link and does not transfer mail');
    $legacy->exec('UPDATE ay_content SET uid=81 WHERE id=51');
    checkConsole(!str_contains(json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE),'保密措辞'),'no notice text in audit');
    $takeover=$change($main,51,108,'edit',['body'=>'归属变化测试']);
    $legacy->exec('UPDATE ay_content SET ucode=10922 WHERE id=51');
    rejected(404,fn()=>$editor->submit($main,51,108,$takeover));
    $legacy->exec('UPDATE ay_content SET ucode=0 WHERE id=51');

    $responsible=$login(22);
    foreach (['chapters.review','books.review','chapters.schedule','media.read','comments.manage','comments.resolve','comments.replies'] as $code) {
        checkConsole($rbac->allows((int)$responsible['id'],$code),'responsible has '.$code);
    }
    foreach (['accounts.manage','roles.manage','books.assign','media.upload','comments.delete','royalties.ledger.manage','contracts.cancel'] as $code) {
        checkConsole(!$rbac->allows((int)$responsible['id'],$code),'no extra sensitive '.$code);
    }
    checkConsole($editor->submit($responsible,51,101,$change($responsible,51,101,'approve'))['state']==='success'
        && $editor->detail($responsible,51,101)['status']===3,'shared review retains future appointment');
    checkConsole($editor->detail($responsible,51,101)['canSchedule'] && !$editor->detail($responsible,51,101)['canEdit'],'may adjust pending scheduled time but cannot edit already approved prose');
    checkConsole($editor->submit($responsible,51,0,$change($responsible,51,0,'approve'))['state']==='success'
        && $editor->detail($responsible,51,0)['status']===1,'shared pending novel can be approved');
    fixtureRow($legacy,'ay_member_comment',['contentid'=>52,'uid'=>1082,'status'=>'0','comment'=>'模拟书评']);
    $ownId=(int)$legacy->lastInsertId();
    fixtureRow($legacy,'ay_member_comment',['contentid'=>51,'uid'=>1081,'status'=>'0','comment'=>'未分配书评']);
    $rows=array_column($comments->page($responsible,'review',[])['records'],null,'book');
    checkConsole($rows[52]['manageable'] && !$rows[52]['canRemove'] && !$rows[51]['manageable'],'comment moderation is limited to assigned works and excludes delete');
    checkConsole($comments->submit($responsible,'review',$ownId,$command(['book'=>52,'status'=>1,'version'=>$rows[52]['version']]))['state']==='success','assigned comment may be approved');
    $sharedGrant=ShanEditorialAccess::SHARED_REVIEW_LEVEL;
    $legacy->exec("DELETE FROM ay_role_level WHERE BINARY level='$sharedGrant' AND rcode='R102'");
    $responsible=$auth->authenticate();
    checkConsole(!$editor->detail($responsible,51,108)['canReview'] && $editor->detail($responsible,52,106)['canReview'],'live scope revocation leaves own-review grant unchanged');
    $sendGrant=ShanEditorialAccess::MESSAGE_LEVEL;
    $legacy->exec("DELETE FROM ay_role_level WHERE BINARY level='$sendGrant' AND rcode='R102'");
    $responsible=$auth->authenticate();
    rejected(403,fn()=>$mail->preview($responsible,52,0));
    $intern=$login(24);
    checkConsole(!$editor->detail($intern,51,108)['canReview'] && !$editor->detail($intern,51,108)['canMessage'],'old Sort alone cannot write shared queue or send mail');
    $browse=$login(25);
    checkConsole(!$editor->detail($browse,51,0)['canEdit'] && !$rbac->allows((int)$browse['id'],'media.read'),'grant alone without workbench base cannot edit or read media');
    rejected(403,fn()=>$mail->preview($browse,51,101));
} finally {
    foreach (array_reverse($tables) as $table) $legacy->exec("DELETE FROM $table");
}
echo "PASS shared review and revocation, plain/styled/long proofreading, safe work/chapter mail, scope conflicts and assigned comment moderation\n";
