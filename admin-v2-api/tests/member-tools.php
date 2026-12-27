<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,MemberDesk,CommentDesk};
require __DIR__.'/linked-operator.php';
$actor=linkedOperator(['/Member/index','/Member/add','/Member/addnew','/Member/mod','/Member/del','/MemberComment/index',
    '/MemberComment/mod','/MemberComment/del','/MemberComment/re','/Sort/index'],['members.read','members.create','members.generate','members.retire',
    'members.status','books.read','comments.read','comments.replies','comments.manage','comments.resolve','comments.delete']);
$ops=new ConsoleOperation($db,$rbac,$audit);
$members=new MemberDesk($legacy,$rbac,$ops);
$comments=new CommentDesk($legacy,$rbac,$ops);
$req=static fn()=>['confirm'=>true,'operationId'=>bin2hex(random_bytes(16))];
$login='mb'.bin2hex(random_bytes(8));
$password='Ux4'.bin2hex(random_bytes(8));
$create=static fn(string $mode)=>$members->enrol($actor,$req()+['action'=>$mode,'login'=>$login,'nickname'=>'读者'.substr($login,-6),'password'=>$password]);
$member=static fn(string $status='')=>$members->members($actor,['keyword'=>$login,'status'=>$status]);
rejected(403,fn()=>$create('create'));
foreach (['MEMBER_ENROL','MEMBER_ARCHIVE','COMMENT_TOOLS'] as $key) putenv("ADMIN_V2_{$key}_ENABLED=1");
$ownGroup=!$legacy->query("SELECT 1 FROM ay_member_group WHERE gcode='1'")->fetchColumn();
$book=$id=$chapter=$comment=$reply=$paragraph=0;
try {
    if ($ownGroup) fixtureRow($legacy,'ay_member_group',['gcode'=>'1','gname'=>'基础验收组','status'=>'1','lscore'=>0]);
    $out=$create('generate');
    checkConsole($out['state']==='success' && $member()['records'][0]['status']==='0','inactive new account');
    $id=(int)$out['objectId'];
    $user=$legacy->query("SELECT password,sign,mka,jinbi,score FROM ay_member WHERE id=$id")->fetch();
    checkConsole(hash_equals($user['password'],md5(md5($password))) && !$user['sign'] && !$user['mka'] && !$user['jinbi'] && !$user['score'],'legacy compatibility, no benefits');
    rejected(409,fn()=>$create('create'));
    rejected(422,fn()=>$members->enrol($actor,$req()+['action'=>'create','login'=>$login,'nickname'=>'读者','password'=>$login]));
    $command=static fn(int $value)=>$members->change($actor,$id,$req()+['action'=>'retire','value'=>$value,'version'=>$member($value?'':'archived')['records'][0]['version']]);
    checkConsole($command(1)['state']==='success' && !$member()['total'] && $member('archived')['total']===1,'archived account');
    rejected(409,fn()=>$members->change($actor,$id,$req()+['action'=>'status','value'=>1,'version'=>$member('archived')['records'][0]['version']]));
    checkConsole($command(0)['state']==='success' && $member()['records'][0]['status']==='0','no implicit activation');
    fixtureRow($legacy,'ay_content',['mcode'=>18,'status'=>1,'ucode'=>$actor['legacyUcode'],'acode'=>$actor['_legacy']['areas'][0]]);
    $book=(int)$legacy->lastInsertId();
    fixtureRow($legacy,'ay_member_comment',['contentid'=>$book,'comment'=>'测试评论','status'=>'0']);
    $comment=(int)$legacy->lastInsertId();
    fixtureRow($legacy,'ay_member_comment_re',['id'=>$comment,'comment'=>'测试回复','status'=>'0']);
    $reply=(int)$legacy->lastInsertId();
    $row=static fn(string $type)=>$comments->page($actor,$type,['keyword'=>(string)$book])['records'][0];
    $submit=static fn(string $type,string $action,array $r)=>$comments->submit($actor,$type,(int)$r['id'],$req()+['book'=>$book,'action'=>$action,'checkedId'=>$r['id'],'version'=>$r['version']]);
    rejected(409,fn()=>$submit('review','delete',$row('review')));
    checkConsole($submit('reply','delete',$row('reply'))['state']==='success','delete hidden child');
    checkConsole($submit('review','delete',$row('review'))['state']==='success','delete hidden parent');
    fixtureRow($legacy,'ay_article',['id'=>$book,'status'=>1]);
    $chapter=(int)$legacy->lastInsertId();
    fixtureRow($legacy,'ay_member_xidcmt',['xid'=>$chapter,'idx'=>7,'comment'=>'段落快照','uid'=>300]);
    $paragraph=(int)$legacy->lastInsertId();
    foreach (['dismiss','resolve','hide'] as $n=>$action) {
        fixtureRow($legacy,'ay_member_xidcmt_report',['book_id'=>$book,'chapter_id'=>$chapter,'paragraph'=>7,'comment_id'=>$paragraph,
            'author_ucode'=>300,'reporter_ucode'=>501+$n,'comment_text'=>'段落快照','reason'=>'spam']);
        $report=$row('report');
        checkConsole($report['canResolve'] && $report['matches'] && !isset($report['original']),'matched minimal snapshot');
        if ($action==='hide') {
            $legacy->exec("UPDATE ay_member_xidcmt SET comment='已改变' WHERE id=$paragraph");
            rejected(409,fn()=>$submit('report','hide',$report));
            rejected(409,fn()=>$submit('report','hide',$row('report')));
            $legacy->exec("UPDATE ay_member_xidcmt SET comment='段落快照' WHERE id=$paragraph");
        }
        checkConsole($submit('report',$action,$report)['state']==='success' && $row('report')['decision']===$action,'report decision');
        rejected(409,fn()=>$submit('report',$action,$report));
    }
    checkConsole((int)$legacy->query("SELECT idx FROM ay_member_xidcmt WHERE id=$paragraph")->fetchColumn()===2147483655,'preserve paragraph bits');
    $data=json_encode([$out,$db->query('SELECT * FROM ay_v2_audit_events')->fetchAll()],JSON_UNESCAPED_UNICODE);
    foreach ([$login,$password,md5(md5($password)),'段落快照'] as $needle) checkConsole(!str_contains($data,$needle),'no sensitive audit fields');
    echo "PASS zero-benefit account, no implicit activation, comment dependency checks, report decisions, stale rejection, privacy\n";
} finally {
    if ($id) {
        $legacy->exec("DELETE FROM ay_member_retirement WHERE member_id=$id");
        $legacy->exec("DELETE FROM ay_member WHERE id=$id AND username='$login'");
    }
    if ($ownGroup) $legacy->exec("DELETE FROM ay_member_group WHERE gcode='1' AND gname='基础验收组'");
    if ($paragraph) {
        $legacy->exec("DELETE FROM ay_paragraph_decision WHERE comment_id=$paragraph");
        $legacy->exec("DELETE FROM ay_member_xidcmt_report WHERE comment_id=$paragraph AND book_id=$book");
        $legacy->exec("DELETE FROM ay_member_xidcmt WHERE id=$paragraph AND xid=$chapter");
    }
    if ($reply) $legacy->exec("DELETE FROM ay_member_comment_re WHERE reid=$reply AND id=$comment");
    if ($comment) $legacy->exec("DELETE FROM ay_member_comment WHERE id=$comment AND contentid=$book");
    if ($chapter) $legacy->exec("DELETE FROM ay_article WHERE xid=$chapter AND id=$book");
    if ($book) $legacy->exec("DELETE FROM ay_content WHERE id=$book");
}
