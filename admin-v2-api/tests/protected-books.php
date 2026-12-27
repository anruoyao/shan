<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,Distribution,RoyaltyDesk};

require __DIR__ . '/linked-operator.php';
$actor=linkedOperator(['/Sort/index'],['books.read','channels.read','channels.manage','royalties.read','royalties.manage','royalties.ledger.manage'],'R103');
$ops=new ConsoleOperation($db,$rbac,$audit);
$channels=new Distribution($legacy,$rbac,$ops);
$royalties=new RoyaltyDesk($legacy,$rbac,$ops);
$book=random_int(50000000,60000000);
$uid=random_int(3000000,4000000);
$period='2026-05';
$code=$actor['legacyUcode'];
$area=$actor['_legacy']['areas'][0];
$base=['ucode'=>$code,'uid'=>$uid,'acode'=>$area,'author'=>'海燕','title'=>'海风','status'=>1,'mcode'=>18];
$date=$period.'-12 00:00:00';
$meta=['ucode'=>$uid,'book_id'=>$book,'created_at'=>$date,'request_id'=>bin2hex(random_bytes(16))];
$input=static fn()=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true];
$row=static fn()=>$channels->page($actor,['keyword'=>(string)$book])['records'][0];
$grant=static fn($action,$ids)=>$input()+['action'=>$action,'channels'=>$ids,'version'=>$row()['version']];
$detail=static fn()=>$royalties->detail($actor,$book,$period);
$fee=static fn($action,$data=[])=>$input()+['period'=>$period,'action'=>$action,'version'=>$detail()['version']]+$data;
$save=static function($action,$data=[]) use ($actor,$book,$royalties,$fee) {
    $outcome=$royalties->submit($actor,$book,$fee($action,$data));
    checkConsole($outcome['state']==='success','fee:'.$action);
};
checkConsole(getenv('ADMIN_V2_ROYALTIES_COIN_RATE')==='100' && getenv('ADMIN_V2_CHANNEL_MAP')==='1-隔离甲,2-隔离乙,6-独立渠道','use test-only mapping and rate');
foreach (['ay_member_buy'=>'id','ay_gf'=>'id','ay_gf_monthly_stat'=>'book_id','ay_gf_subscription_event'=>'book_id','ay_reader_tip_event'=>'book_id','ay_score_ticket_event'=>'book_id'] as $table=>$key) {
    checkConsole(!$legacy->query("SELECT 1 FROM $table WHERE $key=$book")->fetchColumn(),'empty reserved book');
}
fixtureRow($legacy,'ay_content',$base+['id'=>$book,'sq_1'=>1,'sq_3'=>1,'sq_6'=>1]);
try {
    checkConsole($row()['grants']===[1,6] && $row()['manageable'],'mapping hides inactive sq_3');
    $stale=$grant('replace',[1]);
    rejected(422,fn()=>$channels->submit($actor,$book,$grant('grant',[3])));
    rejected(403,fn()=>$channels->submit($super,$book,$stale));
    $channels->submit($actor,$book,$grant('grant',[2]));
    checkConsole($row()['grants']===[1,2,6],'grant retains other values');
    rejected(409,fn()=>$channels->submit($actor,$book,$stale));
    $channels->submit($actor,$book,$grant('revoke',[6]));
    checkConsole($row()['grants']===[1,2],'batch revoke targets only');
    $channels->submit($actor,$book,$grant('replace',[6]));
    checkConsole($row()['grants']===[6] && (int)$legacy->query("SELECT sq_3 FROM ay_content WHERE id=$book")->fetchColumn()===1,'replace configured set only');
    $legacy->exec("UPDATE ay_content SET sq_3=0 WHERE id=$book");
    checkConsole(!$detail()['channel'],'monthly channel logic stays at legacy 1..5');
    $channels->submit($actor,$book,$grant('grant',[2]));
    fixtureRow($legacy,'ay_member_buy',['uid'=>$uid,'id'=>$book,'xid'=>9,'lx'=>'1','jz'=>123,'create_time'=>$date]);
    fixtureRow($legacy,'ay_member_buy',['uid'=>3386,'id'=>$book,'xid'=>10,'lx'=>'1','jz'=>10000,'create_time'=>$date]);
    fixtureRow($legacy,'ay_reader_tip_event',$meta+['author_uid'=>$uid,'gross_fen'=>100]);
    fixtureRow($legacy,'ay_score_ticket_event',$meta+['action'=>'vote','ticket_type'=>'monthly']);
    $save('calculate');
    $d=$detail();
    checkConsole($d['stat']['dy']==='5.78' && $d['stat']['qd']===null,'round combined once, include votes, exclude channel buyer');
    rejected(422,fn()=>$royalties->submit($actor,$book,$fee('save_qd',['qd'=>'1.111'])));
    $stale=$fee('save_qd',['qd'=>'12.34']);
    $save('save_qd',['qd'=>'0.00']);
    checkConsole($detail()['stat']['dy_manual']===0 && $detail()['stat']['qd']==='0.00','zero distinct from blank');
    rejected(409,fn()=>$royalties->submit($actor,$book,$stale));
    $save('save',['dy'=>'13.01','qd'=>'23.19']);
    $save('calculate');
    checkConsole($detail()['stat']['dy']==='13.01' && $detail()['stat']['qd']==='23.19','manual amounts survive recalculation');
    $save('reset_dy');
    checkConsole($detail()['stat']['dy']==='5.78','restore automatic');
    $channels->submit($actor,$book,$grant('replace',[]));
    rejected(409,fn()=>$royalties->submit($actor,$book,$fee('save_qd',['qd'=>'0'])));
    $save('save',['dy'=>'5.80','qd'=>'']);
    checkConsole($detail()['stat']['qd']==='23.19','retain historical channel bill');
    $record=['yf'=>$period,'mc'=>'测试账单','je'=>'123.01','dy'=>'','qd'=>'','pt'=>'1','update_time'=>$date];
    $notices=static fn()=>$legacy->query("SELECT kind,sender_name,body FROM ay_author_notice WHERE book_id=$book AND author_uid=$uid")->fetchAll();
    checkConsole(!$notices(),'monthly estimates are not statements');
    $save('add',['record'=>$record]);
    checkConsole(count($notices())===1 && $notices()[0]['kind']==='royalty' && $notices()[0]['sender_name']===$actor['_legacy']['name']
        && str_contains($notices()[0]['body'],$period) && !str_contains($notices()[0]['body'],$record['je']),'formal statement, sender, no amounts');
    $entry=$detail()['records'][0];
    checkConsole((int)$entry['author_uid']===$uid,'formal owner snapshot');
    $record['je']='124.02';
    $save('edit',['idx'=>$entry['idx'],'record'=>$record]);
    $save('delete',['idx'=>$entry['idx']]);
    checkConsole(!$detail()['records'],'confirmed removal');
    checkConsole(count($notices())===1,'no duplicate on edit or deletion');
    $delivered=$db->query("SELECT object_id FROM ay_v2_audit_events WHERE action='author.notice.royalty' AND result='success'
        AND author_id='$uid' AND book_id='$book'")->fetchAll(PDO::FETCH_COLUMN);
    checkConsole($delivered===[(string)$legacy->query("SELECT id FROM ay_author_notice WHERE book_id=$book AND author_uid=$uid")->fetchColumn()],
        'receipt uses the notice ID, not a bill ID, and only on the formal addition');
    checkConsole(!$db->query("SELECT 1 FROM ay_v2_audit_events WHERE CONCAT(after_json,before_json,detail_json) LIKE '%23.19%'")->fetchColumn(),'no amounts in general audit');
    $legacy->exec("UPDATE ay_content SET ucode=999 WHERE id=$book");
    checkConsole($channels->page($actor,['keyword'=>(string)$book])['total']===0,'editor transfer');
    rejected(404,$detail);
    echo "PASS active map, grant, revoke, replace, conflict, transfer, monthly formula, overrides, bill and formal ledger\n";
} finally {
    foreach (['ay_gf_monthly_stat','ay_gf_subscription_event','ay_reader_tip_event','ay_score_ticket_event','ay_author_notice'] as $table) {
        $legacy->exec("DELETE FROM $table WHERE book_id=$book");
    }
    $legacy->exec("DELETE FROM ay_member_buy WHERE id=$book");
    $legacy->exec("DELETE FROM ay_gf WHERE id=$book AND author_uid=$uid");
    $legacy->exec("DELETE FROM ay_content WHERE id=$book AND uid=$uid");
}
