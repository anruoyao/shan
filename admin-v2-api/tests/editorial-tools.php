<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,Editorial};
require __DIR__.'/linked-operator.php';
$actor=linkedOperator(['/Sort/index'],['books.read','books.edit','books.review','books.tags','books.retire',
    'chapters.read','chapters.read.body','chapters.review','chapters.retire']);
$edit=new Editorial($legacy,$rbac,new ConsoleOperation($db,$rbac,$audit));
$area=$actor['_legacy']['areas'][0];
$category=random_int(3000000,6000000);
$label='标记'.$category;
$book=0;
$chapter=0;
$tags=[$label.'甲',$label.'乙'];
checkConsole(!$legacy->query("SELECT 1 FROM ay_tagindex WHERE tag LIKE '$label%'")->fetchColumn(),'unused fixture names');
checkConsole(!$legacy->query("SELECT 1 FROM ay_content_sort WHERE scode IN ($category,$category+1)")->fetchColumn(),'unused fixture categories');
try {
    foreach ([$category,$category+1] as $code) fixtureRow($legacy,'ay_content_sort',['scode'=>$code,'name'=>'回收测试','acode'=>$area,'mcode'=>'18','status'=>1]);
    fixtureRow($legacy,'ay_content',['title'=>'待审图书','acode'=>$area,'mcode'=>'18','ucode'=>$actor['legacyUcode'],'scode'=>$category,'status'=>2]);
    $book=(int)$legacy->lastInsertId();
    fixtureRow($legacy,'ay_article',['id'=>$book,'xtitle'=>'第一章','status'=>2,'content'=>'合成文稿']);
    $chapter=(int)$legacy->lastInsertId();
    $current=static fn(int $x=0)=>$edit->detail($actor,$book,$x);
    $write=static fn(string $action,int $x=0,array $extra=[])=>$edit->submit($actor,$book,$x,$extra+['operationId'=>bin2hex(random_bytes(16)),
        'confirm'=>true,'version'=>$current($x)['version'],'action'=>$action]);
    $tag=static fn(string $names,int $code)=>$write('tags',0,['changes'=>['tags'=>$names,'scode'=>$code]]);
    rejected(403,fn()=>$write('retire'));
    rejected(403,fn()=>$tag($label,$category));
    putenv('ADMIN_V2_REVIEW_BIN_ENABLED=1');
    putenv('ADMIN_V2_TAGS_ENABLED=1');
    rejected(422,fn()=>$tag('海,海',$category));
    rejected(422,fn()=>$tag('海',0));
    checkConsole($tag(implode('，',$tags),$category)['state']==='success','add tags');
    $legacy->exec("UPDATE ay_tagindex SET `count`=16 WHERE tag='{$tags[0]}'");
    checkConsole($tag($tags[0],$category+1)['state']==='success','move to other category and remove one');
    checkConsole((int)$legacy->query("SELECT COUNT(*) FROM ay_taglist l JOIN ay_tagindex i ON i.id=l.tid WHERE l.id=$book AND l.scode=$category+1 AND i.total=1 AND i.`count`=16")->fetchColumn()===1,'retained traffic, correct total');
    $legacy->exec("UPDATE ay_taglist SET scode=$category WHERE id=$book");
    rejected(409,fn()=>$tag('',$category));
    $legacy->exec("UPDATE ay_taglist SET scode=$category+1 WHERE id=$book");
    checkConsole($tag('',$category)['state']==='success' && !$legacy->query("SELECT 1 FROM ay_tagindex WHERE tag LIKE '$label%'")->fetchColumn(),'clear last link');
    foreach ([0,$chapter] as $x) {
        $filter=['keyword'=>(string)$book,'kind'=>$x?'chapter':'book'];
        $old=$current($x);
        checkConsole($old['canRetire'] && $write('retire',$x)['state']==='success','retired');
        checkConsole($current($x)['status']===0 && $edit->queue($actor,$filter+['status'=>'0'])['total']===0 && $edit->queue($actor,$filter+['status'=>'5'])['total']===1,'separate queue');
        rejected(409,fn()=>$write('approve',$x));
        rejected(409,fn()=>$write('restore',$x,['version'=>$old['version']]));
        checkConsole($write('restore',$x)['state']==='success' && $current($x)['status']===2 && !$current($x)['removedAt'],'back to review only');
        rejected(409,fn()=>$write('restore',$x));
    }
    $write('approve',$chapter);
    rejected(409,fn()=>$write('retire',$chapter));
    $write('withdraw',$chapter);
    fixtureRow($legacy,'ay_member_add_update',['xid'=>$chapter,'update_time'=>'2030-01-02 13:01:01']);
    rejected(409,fn()=>$write('retire',$chapter));
    checkConsole(!str_contains(json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE),$label),'no tagged text in audit');
    echo "PASS tag membership, category, counters, mismatch, clear, bin, restore and scheduled guard\n";
} finally {
    if ($chapter) $legacy->exec("DELETE FROM ay_member_add_update WHERE xid=$chapter");
    if ($book) {
        $legacy->exec("DELETE FROM ay_taglist WHERE id=$book");
        $legacy->exec("DELETE FROM ay_editorial_bin WHERE book_id=$book");
        $legacy->exec("DELETE FROM ay_article WHERE id=$book");
        $legacy->exec("DELETE FROM ay_content WHERE id=$book AND acode='$area'");
    }
    $legacy->exec("DELETE FROM ay_tagindex WHERE tag IN ('{$tags[0]}','{$tags[1]}')");
    $legacy->exec("DELETE FROM ay_content_sort WHERE acode='$area' AND scode IN ($category,$category+1)");
}
