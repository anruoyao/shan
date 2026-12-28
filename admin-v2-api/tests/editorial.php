<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,Editorial};

require __DIR__ . '/isolated-console.php';
temporaryFixture($db, 'ay_v2_operations');
$ops = new ConsoleOperation($db, $rbac, $audit);
$edit = new Editorial($legacy, $rbac, $ops);
checkConsole(ConsoleOperation::ready('EDITORIAL'), 'opt into a separate EDITORIAL writer for the offline fixture');
$id = random_int(80000000,90000000);
$xid = $id+1;
checkConsole(!$legacy->query("SELECT 1 FROM ay_article WHERE xid=$xid OR id=$id")->fetchColumn()
    && !$legacy->query("SELECT 1 FROM ay_author_notice WHERE book_id=$id")->fetchColumn()
    && !$legacy->query("SELECT 1 FROM ay_member_add_update WHERE xid=$xid")->fetchColumn(), 'reserved fixture IDs');
$request = static function (string $action, int $child=0, array $changes=[]) use ($super,$id,$edit): array {
    return ['operationId'=>bin2hex(random_bytes(16)), 'action'=>$action, 'changes'=>$changes,'confirm'=>true,
        'version'=>$edit->detail($super,$id,$child)['version']];
};
$commit = static function (array $payload, int $child=0) use ($super,$id,$edit,$ops): void {
    $result = $edit->submit($super,$id,$child,$payload);
    checkConsole($result['state']==='success' && $ops->status($super,$result['operationId'])['state']==='success', $payload['action']);
};
$storedSynopsis = '<p>&ldquo;秋意&#8221;<br>&amp;ldquo;归舟&rdquo;</p>';
$plainSynopsis = "“秋意”\n“归舟”";
fixtureRow($legacy, 'ay_content',['id'=>$id,'title'=>'海棠','author'=>'山河','uid'=>701013,'ucode'=>9013,'acode'=>'cn','status'=>2,'mcode'=>18,
    'description'=>$storedSynopsis,
    'bjlj'=>0,'rdjx'=>0,'hrlz'=>0,'qljz'=>0]);
try {
    fixtureRow($legacy, 'ay_article',['xid'=>$xid,'id'=>$id,'xtitle'=>'序章','content'=>'<p>一行文字</p>','status'=>2]);
    $before = $request('approve');
    checkConsole($edit->detail($super,$id,0)['description']===$plainSynopsis,'decode historical synopsis before displaying, with line breaks');
    rejected(422,fn()=>$edit->submit($super,$id,0,$request('edit',0,['subtitle'=>'普通副标题'])));
    $save = $request('edit', 0, ['title'=>'春山海棠','subtitle'=>'1','sorting'=>18,'description'=>$plainSynopsis]);
    $commit($save);
    checkConsole($legacy->query("SELECT description FROM ay_content WHERE id=$id")->fetchColumn()===$storedSynopsis,'changing other fields must not re-encode or overwrite the original synopsis');
    rejected(409,fn()=>$edit->submit($super,$id,0,$save));
    rejected(409,fn()=>$edit->submit($super,$id,0,$before));
    $corrected = "“秋意”\n&A <归舟> &ldquo; 📚";
    $commit($request('edit',0,['description'=>$corrected]));
    $dbSynopsis=$legacy->query("SELECT description FROM ay_content WHERE id=$id")->fetchColumn();
    checkConsole($edit->detail($super,$id,0)['description']===$corrected && !str_contains($dbSynopsis,'<')
        && str_contains($dbSynopsis,'&AMP;ldquo;') && str_contains($dbSynopsis,'&#128218;'),'updated synopsis stores HTML-safe literals and supplementary Unicode compatibly');
    rejected(422,fn()=>$edit->submit($super,$id,0,$request('edit',0,['description'=>"无效\x01字符"])));
    rejected(422,fn()=>$edit->submit($super,$id,0,$request('edit',0,['ucode'=>10])));
    $promote = $request('promote',0,['hrlz'=>1,'qljz'=>1]);
    $commit($promote);
    rejected(409,fn()=>$edit->submit($super,$id,0,$promote));
    rejected(422,fn()=>$edit->submit($super,$id,0,$request('promote',0,['hrlz'=>1])));
    $mixed = $request('promote',0,['bjlj'=>1,'rdjx'=>1,'hrlz'=>0,'qljz'=>1]);
    $commit($mixed);
    $single = $request('promote',0,['rdjx'=>0]);
    $commit($single);
    $legacy->exec("UPDATE ay_content SET uid=4 WHERE id=$id");
    $commit($request('promote',0,['bjlj'=>0]));
    $legacy->exec("UPDATE ay_content SET uid=701013 WHERE id=$id");
    $commit($request('approve'));
    $book = $edit->detail($super,$id,0);
    checkConsole($book['title']==='春山海棠' && $book['status']===1 && $book['qljz']===1, 'book edits');
    $notices = $legacy->query("SELECT author_uid,kind,book_title,sender_name,body,event_key FROM ay_author_notice WHERE book_id=$id ORDER BY id")->fetchAll();
    checkConsole(count($notices)===3,'one notice per promotion; no notices for other edits, replays, unchanged values or reserved authors');
    foreach ([$promote,$mixed,$single] as $i=>$payload) {
        $notice = $notices[$i];
        checkConsole((int)$notice['author_uid']===701013 && $notice['kind']==='placement' && $notice['book_title']==='春山海棠'
            && $notice['sender_name']==='local_test_1' && $notice['event_key']==='v2:'.$payload['operationId'], 'promotion notice recipient and snapshot');
    }
    checkConsole(array_column($notices,'body')===[
        '已开启「火热连载」，已开启「潜力佳作」。',
        '已开启「编辑力荐」，已开启「热读精选」，已撤销「火热连载」。',
        '已撤销「热读精选」。',
    ],'only changed zones are listed, with their applied direction');
    $collision = $request('promote',0,['qljz'=>0]);
    fixtureRow($legacy,'ay_author_notice',['author_uid'=>701013,'book_id'=>$id,'kind'=>'placement','sender_name'=>'fixture',
        'body'=>'已存在的测试通知','event_key'=>'v2:'.$collision['operationId']]);
    rejected(503,fn()=>$edit->submit($super,$id,0,$collision));
    checkConsole($edit->detail($super,$id,0)['qljz']===1 && $ops->status($super,$collision['operationId'])['state']==='failed',
        'notice insert failure rolls back promotion and fails the operation');
    $delivered=$db->query("SELECT detail_json FROM ay_v2_audit_events WHERE action='author.notice.placement'
        AND author_id='701013' AND book_id='$id' AND result='success' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    checkConsole(array_map(fn($json)=>json_decode($json,true)['operationId'],$delivered)===array_column([$promote,$mixed,$single],'operationId'),
        'one receipt per promotion, no receipt for duplicate, reserved author or failed insert');
    $legacy->exec("UPDATE ay_content SET zt=',21,' WHERE id=$id");
    rejected(409,fn()=>$edit->submit($super,$id,0,$request('withdraw')));
    $db->exec("INSERT INTO ay_v2_role_permissions VALUES(2,'books.read',NOW()),(2,'chapters.read',NOW()),(2,'chapters.review',NOW())");
    $db->exec("INSERT INTO ay_v2_role_scopes VALUES(2,'books','$id',NOW())");
    $operator=['id'=>2,'display_name'=>'运营'];
    rejected(403,fn()=>$edit->detail($operator,$id,$xid));
    rejected(404,fn()=>$edit->detail($super,$id,$xid+5));
    $commit($request('edit',$xid,['body'=>"新的一章\n今夜有雪",'xtitle'=>'山城雪']),$xid);
    checkConsole($edit->queue($operator,['keyword'=>(string) $xid])['total']===1, 'scoped queue');
    $old=$request('approve',$xid);
    $legacy->exec("INSERT INTO ay_member_add_update(xid,update_time) VALUES ($xid,UTC_TIMESTAMP()+INTERVAL 2 DAY)");
    rejected(409,fn()=>$edit->submit($super,$id,$xid,$old));
    $commit($request('approve',$xid),$xid);
    $get=static fn()=>$edit->detail($super,$id,$xid);
    checkConsole($get()['status']===3 && $get()['first_published_at']===null,'future appointment');
    $legacy->exec("UPDATE ay_member_add_update SET update_time=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE xid=$xid");
    $commit($request('approve',$xid),$xid);
    checkConsole($get()['status']===1 && $get()['first_published_at']!==null,'due appointment');
    $legacy->exec("UPDATE ay_article SET first_published_at='2025-11-12 03:00:00' WHERE xid=$xid");
    $commit($request('withdraw',$xid),$xid);
    checkConsole($get()['appointments']===[] && $get()['status']===0,'withdraw and clean');
    $commit($request('resubmit',$xid),$xid);
    $commit($request('approve',$xid),$xid);
    checkConsole($get()['first_published_at']==='2025-11-12 03:00:00','no duplicate first publish');
    checkConsole(!$db->query("SELECT 1 FROM ay_v2_audit_events WHERE after_json LIKE '%今夜有雪%'")->fetchColumn(),'private text excluded');
    $pending = $ops->run('EDITORIAL',$super,$request('approve'), 'test.pending','book',(string) $id,(string) $id,['books.read'],
        static function () { throw new RuntimeException('Simulated unconfirmed result'); });
    checkConsole($pending['state']==='pending','unknown result never reported as success');
    rejected(404,fn()=>$ops->status($operator,$pending['operationId']));
    echo "PASS book editing, scope, review, version conflicts, replay, appointment, preservation, privacy and pending result\n";
} finally {
    $legacy->exec("DELETE FROM ay_author_notice WHERE book_id=$id AND kind='placement'");
    $legacy->exec("DELETE FROM ay_member_add_update WHERE xid=$xid");
    $legacy->exec("DELETE FROM ay_article WHERE id=$id AND xid=$xid");
    $legacy->exec("DELETE FROM ay_content WHERE id=$id AND ucode=9013");
}
