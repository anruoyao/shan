<?php
declare(strict_types=1);

use Shan\AdminV2\{ClubDesk,ConsoleOperation};
use app\home\model\ClubModel;
use app\home\model\ClubException;

require __DIR__ . '/linked-operator.php';
$operator=linkedOperator(['/admin/ClubModeration/index'],['club.read','club.reports.manage','club.content.manage','club.flags.manage','club.logs.read']);
$club=new ClubDesk($legacy,$rbac,new ConsoleOperation($db,$rbac,$audit));
$public=new ClubModel($legacy);
checkConsole($club->overview($operator)['writable'],'enable offline fixture CLUB writer');
$target=random_int(70000000,79999999);
$id=(string) $target;
$second=$target+1;
$image='uploads/club/202612/'.bin2hex(random_bytes(16)).'.webp';
$admin=(int) $operator['legacyUserId'];
$reader=0;
$model=['author_id'=>$target,'request_key'=>bin2hex(random_bytes(16)),'body'=>'版务测试私有文本'];
foreach (['reply','repost','repost_reply','report','topic'] as $suffix) {
    checkConsole(!$legacy->query("SELECT 1 FROM ay_club_$suffix WHERE id IN ($id,$second)")->fetchColumn(),'reserved fixture ids');
}
$payload=static fn($a,$v)=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true,'version'=>$v,'action'=>$a,'reason'=>'受限处置说明'];
$submit=static function ($type,$action,$version) use ($club,$operator,$id,$payload) {
    $result=$club->submit($operator,$type,$id,$payload($action,$version));
    checkConsole($result['state']==='success',$type.':'.$action);
};
fixtureRow($legacy,'ay_club_topic',$model+['type'=>'discussion','title'=>'测试讨论','id'=>$target]);
try {
    fixtureRow($legacy,'ay_club_topic_image',['topic_id'=>$target,'position'=>1,'image_path'=>$image]);
    fixtureRow($legacy,'ay_club_reply',$model+['id'=>$target,'topic_id'=>$target]);
    fixtureRow($legacy,'ay_club_repost',$model+['id'=>$target,'source_topic_id'=>$target]);
    fixtureRow($legacy,'ay_club_repost_reply',$model+['id'=>$target,'repost_id'=>$target]);
    foreach ([$target,$second] as $report) {
        fixtureRow($legacy,'ay_club_report',['id'=>$report,'reporter_id'=>$report,'target_type'=>'topic','target_id'=>$target,'target_version'=>1,'reason'=>'spam']);
    }
    checkConsole($public->visibleTopicImagePath($image)===$image && $public->publicRepostReply($target)!==null,'visible before hide');
    rejected(403,fn()=>$club->page(['id'=>3],['tab'=>'report']));
    rejected(403,fn()=>$club->submit($super,'topic',$id,$payload('hide',1)));
    $submit('topic','pin',1);
    $submit('topic','feature',2);
    rejected(409,fn()=>$club->submit($operator,'report',$id,$payload('hide',1)));
    rejected(409,fn()=>$club->submit($operator,'report',$id,$payload('dismiss',1)));
    $related=$club->detail($operator,'repost_reply',$id);
    checkConsole(array_column($related['context'],'kind')===['topic','repost'] && count($related['images'])===1
        && str_starts_with($related['images'][0],'/club/media/'),'only approved media endpoint and parent chain');
    checkConsole($club->page($operator,['tab'=>'repost_reply','topic'=>$id,'keyword'=>'版务测试'])['total']===1,'search by topic');
    $detail=$club->detail($operator,'report',$id);
    checkConsole($detail['pending']===2 && count($detail['history'])===2,'report count and related logs');
    checkConsole($detail['target']['version']===3 && !isset($detail['report']['reporter_id']) && !isset($detail['target']['request_key']),'project private fields');
    $submit('report','hide',3);
    checkConsole(!$club->detail($operator,'topic',$id)['images'],'hidden attachments not linked in inspector');
    checkConsole($public->topic($target)===null && $public->visibleTopicImagePath($image)===null && $public->publicRepostReply($target)===null,'hidden parent protects images and descendants');
    rejected(409,fn()=>$club->submit($operator,'report',$id,$payload('resolve',4)));
    checkConsole($club->detail($operator,'report',(string)$second)['report']['status']==='open','only current report closes');
    $submit('topic','restore',4);
    checkConsole($club->detail($operator,'report',$id)['report']['status']==='resolved','restoration keeps resolution');
    $club->submit($operator,'report',(string)$second,$payload('dismiss',5));
    $submit('reply','hide',1);
    $submit('reply','restore',2);
    $submit('repost_reply','hide',1);
    $submit('repost_reply','restore',2);
    $submit('repost','hide',1);
    checkConsole($public->publicRepostReply($target)===null && $public->topic($target)!==null,'hidden repost only');
    $submit('repost','restore',2);
    $logs=$club->page($operator,['tab'=>'log','admin'=>(string)$admin]);
    checkConsole($club->page($operator,['tab'=>'log','action'=>'hide','reason'=>'spam','target'=>$id])['total']===1,'report reason and action');
    checkConsole($logs['total']===11 && $logs['records'][0]['reason']==='受限处置说明','local transaction and no duplicate');
    checkConsole(!$db->query("SELECT 1 FROM ay_v2_audit_events WHERE CONCAT(after_json,detail_json) LIKE '%受限处置说明%'")->fetchColumn(),'restricted reason excluded');
    checkConsole((int)$db->query("SELECT COUNT(*) FROM ay_v2_audit_events WHERE action LIKE 'club.%' AND result='success' AND JSON_EXTRACT(after_json,'$.logId') IS NOT NULL")->fetchColumn()===11,'correlate audit entries');
    fixtureRow($legacy,'ay_member',['ucode'=>random_int(8000001,8999999),'username'=>'fixture_'.bin2hex(random_bytes(5)),'status'=>'1','autologin'=>'']);
    $reader=(int)$legacy->lastInsertId();
    $take=static fn($kind)=>$public->report($reader,$kind,$target,'spam','私有举报内容');
    $deny=static function (int $code,callable $call) {
        try {$call();} catch (ClubException $e) {checkConsole($code===$e->getCode(),'expected public status '.$code);return;}
        throw new RuntimeException('public report should not have succeeded');
    };
    putenv('SH_CLUB_REPOST_REPORTS_ENABLED=0');
    $deny(422,fn()=>$take('repost'));
    putenv('SH_CLUB_REPOST_REPORTS_ENABLED=1');
    checkConsole($take('repost_reply') && !$take('repost_reply'),'deduplicated repost reply report');
    $deny(429,fn()=>$take('repost'));
    $legacy->exec("UPDATE ay_club_rate_limit SET next_allowed_at=NOW() WHERE member_id=$reader AND action='report'");
    checkConsole($take('repost'),'repost report');
    $reports=$legacy->query("SELECT target_type,id FROM ay_club_report WHERE reporter_id=$reader AND target_id=$id")->fetchAll(PDO::FETCH_KEY_PAIR);
    checkConsole(count($reports)===2 && $public->reportDetails((int)$reports['repost'])===null
        && !$public->moderationList('reports','open',1,null,$target)['items'],'legacy cannot map repost ids to ordinary replies');
    $parentId=(string)$reports['repost'];
    $childId=(string)$reports['repost_reply'];
    checkConsole($club->detail($operator,'report',$parentId)['kind']==='repost' && $club->detail($operator,'report',$childId)['kind']==='repost_reply','type-safe report projection');
    checkConsole($club->submit($operator,'report',$parentId,$payload('hide',3))['state']==='success','hide reported repost');
    $deny(404,fn()=>$take('repost_reply'));
    putenv('SH_CLUB_REPOST_REPORTS_ENABLED=0');
    checkConsole(!$club->detail($operator,'report',$childId)['visible'] && $club->submit($operator,'report',$childId,$payload('resolve',3))['state']==='success','close-only after hide and intake shutdown');
    $submit('repost','restore',4);
    checkConsole($public->publicRepostReply($target)!==null && $club->detail($operator,'report',$childId)['report']['status']==='resolved','restore does not re-open reports');
    $db->exec("DELETE FROM ay_v2_role_permissions WHERE role_id=2 AND permission_code IN ('club.logs.read','club.flags.manage')");
    rejected(403,fn()=>$club->page($operator,['tab'=>'log']));
    checkConsole($club->detail($operator,'topic',$id)['history']===null,'no embedded history after revocation');
    rejected(403,fn()=>$club->submit($operator,'topic',$id,$payload('unpin',5)));
    echo "PASS report closure, version conflict, restore, flags, repost visibility, image visibility, logs, audit and revocation\n";
} finally {
    $legacy->exec("DELETE FROM ay_club_moderation_log WHERE admin_id=$admin AND target_id=$target");
    if ($reader) {
        $legacy->exec("DELETE FROM ay_club_rate_limit WHERE member_id=$reader AND action='report'");
        $legacy->exec("DELETE FROM ay_club_report WHERE reporter_id=$reader AND target_id=$target");
        $legacy->exec("DELETE FROM ay_member WHERE id=$reader");
    }
    $legacy->exec("DELETE FROM ay_club_report WHERE id IN ($id,$second) AND target_id=$id");
    $legacy->exec("DELETE FROM ay_club_topic_image WHERE topic_id=$id");
    foreach (['repost_reply','repost','reply','topic'] as $suffix) {
        $legacy->exec("DELETE FROM ay_club_$suffix WHERE id=$target AND author_id=$target");
    }
}
