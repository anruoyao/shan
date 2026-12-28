<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation, MemberDesk, CommentDesk, AuthorDesk, LegacyReadModel, Catalog};

require __DIR__.'/linked-operator.php';
$actor = linkedOperator(['/Sort/index','/admin/Member/index','/Member/mod','/Member/order','/Member/tx','/MemberComment/index',
    '/MemberComment/mod','/MemberComment/re','/admin/Member/author','/admin/MemberGroup/index','/MemberGroup/mod'],
    ['books.read','members.read','members.status','members.group','orders.read','members.profile','schema.read','groups.manage',
    'comments.read','comments.manage','comments.replies','authors.read','authors.review','authors.message','chapters.read','members.benefits.read','withdrawals.read']);
$op = new ConsoleOperation($db,$rbac,$audit);
$desk = new MemberDesk($legacy,$rbac,$op);
$comments = new CommentDesk($legacy,$rbac,$op);
$id = random_int(200000,900000);
$uid = $id+2000000;
$book = $id+4000000;
$input = static fn()=>['confirm'=>true,'operationId'=>bin2hex(random_bytes(16))];
$filter = ['keyword'=>(string)$uid];
$member = static fn()=>$desk->members($actor, $filter)['records'][0];
$row = static fn(string $type)=>$comments->page($actor,$type,['keyword'=>(string)$book])['records'][0];
$change = static fn(string $type, int $status)=>$input()+['book'=>$book,'status'=>$status,'version'=>$row($type)['version']];
$ding = '10002222'.$id;
$tables = ['ay_member_group'=>'id','ay_content'=>'id','ay_member'=>'id','ay_member_comment'=>'id',
    'ay_member_comment_re'=>'reid','ay_member_money'=>'uid','ay_member_xidcmt_report'=>'book_id','ay_article'=>'id'];
$targets = ['ay_member_money'=>$uid,'ay_content'=>$book,'ay_member_xidcmt_report'=>$book,'ay_article'=>$book];
foreach ($tables as $table=>$key) {
    $target = $targets[$table] ?? $id;
    checkConsole(!$legacy->query("SELECT 1 FROM $table WHERE $key=$target")->fetchColumn(),'unused fixture id');
}
try {
    fixtureRow($legacy,'ay_member',['id'=>$id,'ucode'=>$uid,'nickname'=>'风声','username'=>'member_'.$uid,'gid'=>'0','status'=>'1','sign'=>0]);
    $group = $id + 1000000;
    fixtureRow($legacy,'ay_member_group',['id'=>$id,'gcode'=>(string)$group,'status'=>'1','gname'=>'验收组']);
    checkConsole(!array_key_exists('username',$member()) && isset($member()['version']), 'minimized member fields');
    $version = $member()['version'];
    rejected(422,fn()=>$desk->change($actor,$id,$input()+['action'=>'status','value'=>0,'version'=>$version,'score'=>1]));
    $desk->change($actor,$id,$input()+['action'=>'status','value'=>0,'version'=>$version]);
    checkConsole($member()['status']==='0','disable ordinary member');
    rejected(409,fn()=>$desk->change($actor,$id,$input()+['action'=>'group','value'=>$group,'version'=>$version]));
    rejected(409,fn()=>$desk->change($actor,$id,$input()+['action'=>'group','value'=>$id,'version'=>$member()['version']]));
    $desk->change($actor,$id,$input()+['action'=>'group','value'=>$group,'version'=>$member()['version']]);
    checkConsole((int)$member()['gid']===$group && $desk->members($actor,$filter+['group'=>(string)$group])['total']===1,'use active gcode, not row ID');
    $catalog=new Catalog($legacy,$rbac,$op);
    $version=$catalog->page($actor,'groups',['keyword'=>(string)$group])['records'][0]['version'];
    $rename=static fn(array $fields)=>$input()+['action'=>'edit','version'=>$version,'fields'=>$fields];
    rejected(422,fn()=>$catalog->submit($actor,'groups',$id,$rename(['lscore'=>'200'])));
    $catalog->submit($actor,'groups',$id,$rename(['gname'=>'会员分组验收']));
    checkConsole($legacy->query("SELECT gname FROM ay_member_group WHERE id=$id")->fetchColumn()==='会员分组验收','display-only group settings');
    $profile=static fn($value)=>$input()+['action'=>'profile','value'=>$value,'version'=>$member()['version']];
    rejected(422,fn()=>$desk->change($actor,$id,$profile('<tag>')));
    $desk->change($actor,$id,$profile('春水桥边'));
    checkConsole($member()['nickname']==='春水桥边','public nickname');
    $legacy->exec("UPDATE ay_member SET mka=1,mka_date='1751300000,1751350000',score=45,jinbi=62 WHERE id=$id");
    $card=$desk->benefits($actor,$id);
    checkConsole(count($card['period'])===2 && $card['score']==45 && $card['jinbi']==62 && !isset($member()['jinbi']),'individual benefits only');
    $legacy->exec("UPDATE ay_member SET sign=1 WHERE id=$id");
    rejected(404,fn()=>$desk->benefits($actor,$id));
    checkConsole($desk->members($actor,$filter)['total']===0, 'author not in member support list');
    rejected(404,fn()=>$desk->change($actor,$id,$input()+['action'=>'status','value'=>1,'version'=>$version]));
    foreach ([1,3,0] as $n=>$pay) {
        fixtureRow($legacy,'ay_member_money',['uid'=>$uid,'ding'=>$ding.$n,'pay'=>$pay,'je'=>'2.01','status'=>1,'lx'=>'2']);
    }
    $orders = $desk->orders($actor,$filter+['lookup'=>'uid']);
    checkConsole($orders['amount']==='6.03' && $orders['paid']==='2.01' && !str_contains(json_encode($orders),$ding),'actual paid and no full order number');
    checkConsole($desk->orders($actor,['keyword'=>$ding.'1','status'=>'review'])['total']===1,'review state');
    foreach ([1,2,0,1] as $n=>$pay) {
        fixtureRow($legacy,'ay_member_money',['uid'=>$uid,'ding'=>$ding.'4'.$n,'pay'=>$pay,'je'=>'2.01','jb'=>6,'status'=>$n<3?1:0,'lx'=>'5','id'=>'private{697}private','tip'=>'secret']);
    }
    $cash=$desk->orders($actor,$filter+['lookup'=>'uid'],true);
    checkConsole($cash['total']==4 && $cash['paid']==='2.01' && !preg_match('/private|secret|'.$ding.'/',json_encode($cash)),'withdrawals exclude account, memo and cancelled amount');
    foreach (['paid','review','pending','cancelled'] as $state) checkConsole($desk->orders($actor,$filter+['lookup'=>'uid','status'=>$state],true)['total']==1,'withdrawal '.$state);
    rejected(422,fn()=>$desk->orders($actor,['method'=>'1'],true));
    $legacy->exec("DELETE FROM ay_role_level WHERE rcode='".$actor['_legacy']['roles'][0]."' AND level='/Member/tx'");
    rejected(403,fn()=>$desk->orders($auth->authenticate(),[],true));
    checkConsole($desk->orders($actor,$filter+['lookup'=>'uid'])['total']==3,'separate recharge permission');
    $digest = str_repeat('ab', 16);
    $cover = "/uploads/thumb/44/697.$digest.jpeg";
    $avatar = "uploads/media/avatars/2026/12/ab/$digest.jpg";
    fixtureRow($legacy,'ay_content',['id'=>$book,'uid'=>$uid,'ucode'=>$actor['legacyUcode'],'title'=>'孤山','mcode'=>18,'acode'=>$actor['_legacy']['areas'][0],'ico'=>$cover]);
    $legacy->prepare('UPDATE ay_member SET status=1,headpic=? WHERE id=?')->execute([$avatar,$id]);
    $authors=new AuthorDesk($legacy,$rbac,$op);
    $read=new LegacyReadModel($legacy,$rbac);
    checkConsole($read->authors($actor,1,20,(string)$uid,['sign'=>'1'])['total']===1,'author filter');
    foreach ([1,2,4] as $state) fixtureRow($legacy,'ay_article',['id'=>$book,'status'=>$state,'writing_words'=>988,'writing_submitted_at'=>'2026-09-21 14:15:16']);
    $view=static fn()=>$authors->profile($actor,(string)$uid,['month'=>'2026-09']);
    $info=$view();
    checkConsole(!isset($info['username'],$info['idcard']) && $info['writing'][0]['words']==='1976' && !$info['canApprove'],'daily writing, draft excluded, no implicit review');
    checkConsole($info['avatar']==='/'.$avatar && !array_key_exists('headpic',$info),'relative avatar normalized, raw field withheld');
    $list = static fn() => $read->books($actor,1,20,(string)$book)['records'];
    $entry = $list()[0];
    checkConsole($entry['cover']===$cover && !array_key_exists('ico',$entry),'legacy cover in scoped book row');
    foreach (["/uploads/thumb/headpic/ico.$digest.webp",'/uploads/empty/37.gif','/static/upload/image/20261227/123.jpg'] as $path) {
        checkConsole(LegacyReadModel::avatarPath($path)===$path,'supported avatar layout');
    }
    foreach (["/uploads/author/2026/12/$digest.png",'/static/upload/image/20261227/123.jpg',"/static/upload/v2-media/$digest.webp"] as $path) {
        checkConsole(LegacyReadModel::coverPath($path)===$path,'supported cover layout');
    }
    foreach ([null,'','//uploads/empty/3.gif','https://outside.invalid/a.jpg','data:image/png,abc','/uploads/contracts/a.png',
        '/static/upload/image/20261227/../b.jpg','/uploads/empty/2.svg','/uploads/empty/2.gif?x=1',"/uploads/empty/3.gif\n"] as $path) {
        checkConsole(LegacyReadModel::avatarPath($path)==='' && LegacyReadModel::coverPath($path)==='','missing or non-public image');
    }
    $legacy->exec("UPDATE ay_member SET headpic='/uploads/empty/1.gif' WHERE id=$id");
    checkConsole($view()['version']===$info['version'],'image display does not change approval preconditions');
    $approve=static fn()=>$authors->approve($actor,(string)$uid,$input()+['version'=>$view()['version'],'action'=>'approve']);
    rejected(403,$approve);
    $message=$input()+['version'=>$info['version'],'action'=>'message','message'=>"你好，风声。\n这是合成单发内容。🖋"];
    $send=static fn($payload)=>$authors->message($actor,(string)$uid,$payload);
    $messageable = static fn()=>$authors->messageable($actor,$read->authors($actor,1,20,(string)$uid)['records']);
    checkConsole(!$view()['canMessage'] && !$messageable(),'read scope alone cannot send');
    rejected(403,fn()=>$send($message));
    $db->exec("INSERT INTO ay_v2_role_scopes (role_id,resource_type,resource_value,created_at) VALUES(2,'authors','$uid',NOW())");
    rejected(422,fn()=>$send($message+['sender'=>'伪造姓名']));
    rejected(422,fn()=>$send(['message'=>"\n\u{200B}"]+$message));
    // 另一连接正在核对作品；发信也只需要共享读锁，不能请求作品写锁。
    $legacy->beginTransaction();
    try {
        $legacy->query("SELECT id FROM ay_content WHERE id=$book LOCK IN SHARE MODE")->fetchColumn();
        checkConsole($view()['canMessage'] && isset($messageable()[$uid]) && $send($message)['state']==='success','explicit send with concurrent shared ownership lock');
    } finally {
        $legacy->rollBack();
    }
    rejected(409,fn()=>$send($message));
    checkConsole($legacy->query("SELECT sender_name,body FROM ay_author_notice WHERE author_uid=$uid AND kind='custom'")->fetchAll()
        ===[['sender_name'=>$actor['_legacy']['name'],'body'=>$message['message']]],'one private message from authenticated editor');
    $sent=$db->query("SELECT * FROM ay_v2_audit_events WHERE action='author.message.sent' AND result='success'")->fetchAll();
    $letter=$legacy->query("SELECT id FROM ay_author_notice WHERE author_uid=$uid AND kind='custom'")->fetchColumn();
    checkConsole(count($sent)===1 && $sent[0]['source']==='admin_v2' && $sent[0]['actor_type']==='admin'
        && $sent[0]['actor_id']===(string)$actor['id'] && $sent[0]['author_id']===(string)$uid && $sent[0]['book_id']===''
        && $sent[0]['object_type']==='author_notice' && $sent[0]['object_id']===(string)$letter
        && json_decode($sent[0]['detail_json'],true)===['operationId'=>$message['operationId']], 'single, traceable delivery, no second success on replay');
    checkConsole($view()['canApprove'] && $approve()['state']==='success' && $view()['sign']===2,'explicit first review');
    rejected(409,$approve);
    rejected(409,fn()=>$send($input()+$message));
    $reviewer=$id+6000000;
    checkConsole(!$legacy->query("SELECT 1 FROM ay_member WHERE id=$reviewer OR ucode=$reviewer")->fetchColumn(),'unused reviewer');
    fixtureRow($legacy,'ay_member',['id'=>$reviewer,'ucode'=>$reviewer,'username'=>'reviewer_'.$reviewer,'status'=>1]);
    $createdReviewer=true;
    $legacy->exec("UPDATE ay_content SET status=1 WHERE id=$book");
    fixtureRow($legacy,'ay_member_comment',['id'=>$id,'contentid'=>$book,'uid'=>$reviewer,'pid'=>0,'puid'=>0,'status'=>'1','comment'=>'测试书评']);
    fixtureRow($legacy,'ay_member_comment_re',['reid'=>$id,'id'=>$id,'status'=>'0','comment'=>'测试回复']);
    fixtureRow($legacy,'ay_member_xidcmt_report',['book_id'=>$book,'comment_id'=>$id,'reason'=>'spam','paragraph'=>8,'comment_text'=>'测试段评']);
    checkConsole($row('report')['reason']==='spam' && !isset($row('report')['reporter_ucode']), 'report snapshot only');
    $stale = $change('reply',1);
    $comments->submit($actor,'review',$id,$change('review',0));
    checkConsole($row('review')['status']==='0','hide comment');
    rejected(409,fn()=>$comments->submit($actor,'reply',$id,$stale));
    rejected(409,fn()=>$comments->submit($actor,'reply',$id,$change('reply',1)));
    $firstApproval=$change('review',1);
    $comments->submit($actor,'review',$id,$firstApproval);
    $comments->submit($actor,'review',$id,$change('review',0));
    $comments->submit($actor,'review',$id,$change('review',1));
    $comments->submit($actor,'reply',$id,$change('reply',1));
    checkConsole($row('reply')['status']==='1','reply restored');
    $delivery=$db->query("SELECT * FROM ay_v2_audit_events WHERE action='author.notice.review'")->fetchAll();
    checkConsole(count($delivery)===1 && $delivery[0]['actor_id']===(string)$actor['id'] && $delivery[0]['actor_type']==='admin'
        && $delivery[0]['author_id']===(string)$uid && $delivery[0]['book_id']===(string)$book
        && json_decode($delivery[0]['detail_json'],true)===['operationId'=>$firstApproval['operationId']], 'only the initial approval triggers a delivery');
    $version = $change('review',0);
    $legacy->exec("UPDATE ay_content SET ucode=0 WHERE id=$book");
    checkConsole(!$view()['canMessage'] && !$messageable(),'unassigned work is read only');
    rejected(404,fn()=>$send($input()+['version'=>$view()['version']]+$message));
    $legacy->exec("UPDATE ay_content SET ucode=777 WHERE id=$book");
    rejected(404,$view);
    rejected(404,fn()=>$send($input()+$message));
    checkConsole(!$list(),'unassigned scope cannot expose cover');
    rejected(404,fn()=>$comments->submit($actor,'review',$id,$version));
    checkConsole($comments->page($actor,'review',['keyword'=>(string)$book])['total']===0, 'out of scope');
    checkConsole((int)$db->query("SELECT COUNT(*) FROM ay_v2_audit_events WHERE object_type='author_notice'")->fetchColumn()===2,
        'failures and intent entries are not deliveries');
    checkConsole(!preg_match('/春水桥边|测试书评|合成单发内容/u',json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE)), 'audit contains no body or nickname');
    echo "Member support, orders, review/reply moderation and report visibility passed.\n";
} finally {
    if (isset($createdReviewer)) $legacy->exec("DELETE FROM ay_member WHERE id=$reviewer AND ucode=$reviewer");
    $legacy->exec("DELETE FROM ay_author_notice WHERE author_uid=$uid AND (kind='custom' OR book_id=$book)");
    foreach (array_reverse($tables) as $table=>$key) {
        $target = $targets[$table] ?? $id;
        $legacy->exec("DELETE FROM $table WHERE $key=$target");
    }
}
