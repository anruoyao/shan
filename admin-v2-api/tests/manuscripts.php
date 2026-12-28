<?php
declare(strict_types=1);

use Shan\AdminV2\{Manuscripts,ConsoleOperation,Editorial,LegacyReadModel};
require __DIR__.'/linked-operator.php';
$actor=linkedOperator(['/Sort/index','/admin/Content/mod','/File/index'],['books.read','books.create','books.edit','books.app.manage','books.review',
    'media.read','chapters.read','chapters.read.body','chapters.create','chapters.review','chapters.schedule',
    'books.topics.manage','books.assign'],'',getenv('SH_TEST_FOUNDER')==='1');
temporaryFixture($db,'ay_v2_media');
$media=bin2hex(random_bytes(16));
fixtureRow($db,'ay_v2_media',['file_key'=>$media,'ready'=>1]);
$area='zone'.$actor['legacyUserId'];
$code=random_int(1000000,5000000);
$ops=new ConsoleOperation($db,$rbac,$audit);
$desk=new Manuscripts($legacy,$rbac,$ops);
$edit=new Editorial($legacy,$rbac,$ops);
$read=new LegacyReadModel($legacy,$rbac);
$request=static fn(array $o): array=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true,'version'=>$o['version']];
$book=$xid=0;
$operator=(int)$actor['legacyUcode'];
foreach (['TOPICS','SCHEDULE','ASSIGN'] as $feature) putenv("ADMIN_V2_{$feature}_ENABLED=1");
checkConsole(!$legacy->query("SELECT 1 FROM ay_zt WHERE scode IN ($code,$code+1)")->fetchColumn(),'unused synthetic topics');
try {
    foreach ([$code,$code+1] as $c) fixtureRow($legacy,'ay_content_sort',['scode'=>$c,'name'=>'奇谭','acode'=>$area,'mcode'=>'18','status'=>1]);
    $options=$desk->options($actor,0);
    checkConsole(!$options['writable'] && count(array_filter($options['categories'],static fn($item)=>$item['acode']===$area))===2,'accessible categories, opt in required');
    rejected(403,fn()=>$desk->options($super,0));
    putenv('ADMIN_V2_MANUSCRIPTS_ENABLED=1');
    $values=['category'=>$code,'title'=>'待审新书'.$code,'body'=>"“书的内容”\n符号 &ldquo;",'filename'=>'demo-'.$code,'author'=>'测试署名'];
    rejected(422,fn()=>$desk->create($actor,0,$request($options)+$values+['uid'=>8]));
    rejected(422,fn()=>$desk->create($actor,0,$request($options)+$values+['cover'=>'/static/other.jpg']));
    $added=$desk->create($actor,0,$request($options)+$values);
    checkConsole($added['state']==='success','create draft book');
    $book=(int)$added['objectId'];
    checkConsole($ops->status($actor,$added['operationId'])['objectId']===(string)$book,'created number tracked');
    rejected(409,fn()=>$desk->create($actor,0,$request($options)+$values));
    $info=$edit->detail($actor,$book,0);
    checkConsole($info['status']===2 && !$info['uid'] && $info['canChannel'],'no author reassignment or bypass of review');
    checkConsole($info['description']===$values['body'],'new synopsis treats its source as plain text');
    checkConsole($edit->submit($actor,$book,0,$request($info)+['action'=>'edit','changes'=>['cover'=>'/static/upload/v2-media/'.$media.'.webp',
        'body'=>'新简介','description'=>'新摘要','scode'=>$code+1]])['state']==='success','category and media');
    $edit->submit($actor,$book,0,$request($edit->detail($actor,$book,0))+['action'=>'app','changes'=>['app_channel'=>2]]);
    $filter=['order'=>'update_time','editor'=>$actor['legacyUcode'],'ownership'=>'desk','app'=>'2','category'=>(string)($code+1)];
    checkConsole($read->books($actor,1,25,'',$filter)['total']===1,'App and category filters');
    $ch=$desk->options($actor,$book);
    $parts=['title'=>'第一章','body'=>"开篇\n风起"];
    rejected(422,fn()=>$desk->create($actor,$book,$request($ch)+$parts+['appointment'=>'2021-02-29 00:00']));
    $future=gmdate('Y-m-d H:i:s',time()+172800);
    $result=$desk->create($actor,$book,$request($ch)+$parts+['appointment'=>$future]);
    checkConsole($result['state']==='success','create chapter');
    $xid=(int)$result['objectId'];
    rejected(409,fn()=>$desk->create($actor,$book,$request($ch)+$parts));
    $chapter=$edit->detail($actor,$book,$xid);
    checkConsole($chapter['status']===2 && $chapter['first_published_at']===null && $chapter['appointments'][0]['update_time']===$future,'not published');
    $edit->submit($actor,$book,$xid,$request($chapter)+['action'=>'approve']);
    checkConsole($edit->detail($actor,$book,$xid)['status']===3 && $legacy->query("SELECT subscode FROM ay_content WHERE id=$book")->fetchColumn()==='4','scheduled; count synchronised');
    $scheduled=$edit->detail($actor,$book,$xid);
    checkConsole($scheduled['canSchedule'],'may adjust future time');
    $reschedule=static fn($when)=>$request($scheduled)+['action'=>'schedule','changes'=>['schedule'=>$when]];
    rejected(422,fn()=>$edit->submit($actor,$book,$xid,$reschedule('2021-02-13 00:00:00')));
    $later=gmdate('Y-m-d H:i:s',time()+259200);
    $edit->submit($actor,$book,$xid,$reschedule($later));
    checkConsole($edit->detail($actor,$book,$xid)['appointments'][0]['update_time']===$later,'rescheduled without publication');
    rejected(409,fn()=>$edit->submit($actor,$book,$xid,$reschedule($future)));
    $edit->submit($actor,$book,0,$request($edit->detail($actor,$book,0))+['action'=>'approve']);
    foreach ([$code,$code+1] as $t) fixtureRow($legacy,'ay_zt',['scode'=>$t,'name'=>'测试专题','status'=>1]);
    $placement=static function(array $codes) use ($request,$edit,$actor,$book) {
        $row=$edit->detail($actor,$book,0);
        return $request($row)+['action'=>'topics','changes'=>['topics'=>$codes,'topicsVersion'=>$row['topicsVersion']]];
    };
    $selection=$placement([$code]);
    $legacy->exec("UPDATE ay_zt SET status=0 WHERE scode=$code");
    rejected(409,fn()=>$edit->submit($actor,$book,0,$selection));
    rejected(422,fn()=>$edit->submit($actor,$book,0,$placement([$code])));
    $legacy->exec("UPDATE ay_zt SET status=1 WHERE scode=$code");
    foreach ([[$code],[$code,$code+1],[]] as $wanted) {
        $response=$edit->submit($actor,$book,0,$placement($wanted));
        checkConsole($response['state']==='success' && $edit->detail($actor,$book,0)['topics']===$wanted,'synchronised index and book');
        checkConsole($read->books($actor,1,20,'',['topic'=>(string)$code])['total']===($wanted?1:0),'topic scope');
        if (count($wanted)===2) {
            $review=static fn($action)=>$edit->submit($actor,$book,0,$request($edit->detail($actor,$book,0))+['action'=>$action]);
            putenv('ADMIN_V2_TOPICS_ENABLED=0');
            rejected(409,fn()=>$review('withdraw'));
            putenv('ADMIN_V2_TOPICS_ENABLED=1');
            $legacy->exec("UPDATE ay_ztlist SET zt=',$code,' WHERE id=$book");
            rejected(409,fn()=>$review('withdraw'));
            $legacy->exec("UPDATE ay_ztlist SET zt=',".implode(',',$wanted).",' WHERE id=$book");
            checkConsole($review('withdraw')['state']==='success' && !$legacy->query("SELECT 1 FROM ay_ztlist WHERE id=$book")->fetchColumn()
                && $edit->detail($actor,$book,0)['topics']===$wanted,'withdraw retains associations but removes public index');
            $legacy->exec("UPDATE ay_zt SET status=0 WHERE scode=$code");
            rejected(409,fn()=>$review('approve'));
            $legacy->exec("UPDATE ay_zt SET status=1 WHERE scode=$code");
            checkConsole($review('approve')['state']==='success' && $legacy->query("SELECT zt FROM ay_ztlist WHERE id=$book")->fetchColumn()===','.implode(',',$wanted).',','republish index');
        }
    }
    $assignment=static fn($value)=>$request($edit->detail($actor,$book,0))+['action'=>'assign','changes'=>['assign'=>$value]];
    if ($actor['_legacy']['founder']) {
        $legacy->exec("UPDATE ay_content SET ucode=0 WHERE id=$book");
        rejected(422,fn()=>$edit->submit($actor,$book,0,$assignment(-1)));
        $before=$assignment($operator);
        checkConsole($edit->submit($actor,$book,0,$before)['state']==='success' && (int)$edit->detail($actor,$book,0)['ucode']===$operator,'editor assignment is founder only');
    } else {
        rejected(403,fn()=>$edit->submit($actor,$book,0,$assignment(10001)));
    }
    checkConsole(!str_contains(json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE),'开篇'),'no manuscript in audit');
    echo "PASS staged book, editorial filters, category, artwork, app channel, appointment, text count and permissions\n";
} finally {
    if ($xid) $legacy->exec("DELETE FROM ay_member_add_update WHERE xid=$xid");
    if ($book) {
        $legacy->exec("DELETE FROM ay_ztlist WHERE id=$book");
        $legacy->exec("DELETE FROM ay_article WHERE id=$book");
        $legacy->exec("DELETE FROM ay_content WHERE id=$book AND acode='$area'");
    }
    $legacy->exec("DELETE FROM ay_zt WHERE name='测试专题' AND scode IN ($code,$code+1)");
    $legacy->exec("DELETE FROM ay_content_sort WHERE acode='$area' AND scode IN ($code,".($code+1).')');
}
