<?php
declare(strict_types=1);

use Shan\AdminV2\{AuditView,ConsoleOperation,SystemDesk,PageCache};
require __DIR__.'/isolated-console.php';
temporaryFixture($db,'ay_v2_operations','ay_v2_operation_checks','ay_v2_job_receipts');
temporaryFixture($legacy,'ay_content');
fixtureRow($legacy,'ay_content',['id'=>412,'title'=>'授权书','mcode'=>18]);
fixtureRow($legacy,'ay_content',['id'=>414,'title'=>'其他作品','mcode'=>18]);
$db->exec("INSERT INTO ay_v2_role_permissions VALUES (2,'audit.read',NOW()),(2,'books.read',NOW()),(2,'chapters.read',NOW()),(2,'audit.books.read',NOW())");
$db->exec("INSERT INTO ay_v2_role_scopes VALUES (2,'books','412',NOW())");
$id = bin2hex(random_bytes(16));
$user = ['id'=>2,'display_name'=>'校对员'];
$event = ['actor_id'=>'2','action'=>'proof','actor_label'=>'不返回此姓名','description'=>'不返回详情',
    'detail'=>['operationId'=>$id,'unrelated'=>'不可见'],'before'=>['status'=>2,'body'=>'不可见']];
foreach ([['admin','admin_v2','book','414'],['author','legacy_author','book','414'],
          ['admin','legacy_admin','chapter','412'],['author','channel_api','book','412']] as [$actor,$source,$type,$book]) {
    $audit->append($event+['actor_type'=>$actor,'source'=>$source,'object_type'=>$type,'book_id'=>$book]);
}
$get = static function() use ($rbac,$db,$legacy,$user):array {
    $view = new AuditView($rbac,$legacy,$user);
    $params = [];
    $where = $view->where($params);
    $rows = ConsoleOperation::query($db,'SELECT '.$view->columns().' FROM ay_v2_audit_events WHERE '.$where.' ORDER BY id',$params)->fetchAll();
    return array_map($view->project(...),$rows);
};
$rows = $get();
checkConsole(count($rows)===2 && !isset($rows[0]['ip_address'],$rows[0]['before_json']) && !str_contains(json_encode($rows,256),'不返回'),'scope, own activity and private labels');
$db->exec("INSERT INTO ay_v2_role_permissions VALUES (2,'audit.fields.read',NOW())");
$rows=$get();
checkConsole($rows[0]['before_json']===['status'=>2] && $rows[0]['detail_json']===['operationId'=>$id], 'field allowlist');
$db->exec('DELETE FROM ay_v2_role_scopes WHERE role_id=2');
checkConsole(count($get())===1,'scope changes take effect');
$desk=new SystemDesk($db,$legacy,$rbac,$audit);
rejected(403,fn()=>$desk->health($user));
$insert=static fn(string $op,int $actor)=>ConsoleOperation::query($db,"INSERT INTO ay_v2_operations(operation_id,actor,action,object_type,object_id,created_at)
    VALUES(?,?,'test','chapter','12',UTC_TIMESTAMP()-INTERVAL 11 MINUTE)",[$op,$actor]);
$insert($id,2);
$other=bin2hex(random_bytes(16));
$insert($other,1);
$in=['workOrder'=>'OPS-100','confirm'=>true,'conclusion'=>'applied'];
rejected(403,fn()=>$desk->check($super,$other,$in));
rejected(422,fn()=>$desk->check($super,$id,['workOrder'=>'隐私']+$in));
$health=$desk->health($super);
checkConsole($health['pending']===2 && $health['head']==='matched','queue and head');
$desk->check($super,$id,$in);
rejected(409,fn()=>$desk->check($super,$id,$in));
$ops=new ConsoleOperation($db,$rbac,$audit);
checkConsole($desk->health($super)['pending']===1 && $ops->status($user,$id)['state']==='success'
    && $db->query("SELECT state FROM ay_v2_operations WHERE operation_id='$id'")->fetchColumn()==='pending','immutable intent and checked outcome');
checkConsole($db->query("SELECT COUNT(*) FROM ay_v2_audit_events WHERE operation_key='$id' AND action='operation.checked'")->fetchColumn()===1,'indexed attestation');
putenv('ADMIN_V2_CACHE_ENABLED=0');
rejected(403,fn()=>PageCache::refresh($ops,$super,[]));
$root=sys_get_temp_dir().'/sh-cache-'.bin2hex(random_bytes(8));
if (!mkdir($root,0700) || realpath($root)!==$root) throw new RuntimeException();
$path=$root.'/runtime';
mkdir($path,0700);
foreach (['cache','complile','session'] as $dir) mkdir($path.'/'.$dir,0700);
$files=['cache/'.str_repeat('a',32).'.html','complile/'.str_repeat('b',32).'.php','session/keep','cache/keep','cache/'.str_repeat('c',32).'.html'];
try {
    foreach(array_slice($files,0,4) as $file) file_put_contents($path.'/'.$file,'fixture');
    symlink($path.'/session/keep',$path.'/'.$files[4]);
    putenv('ADMIN_V2_CACHE_ENABLED=1');
    putenv('ADMIN_V2_CACHE_RUNTIME='.$path);
    $preview=$desk->health($super)['cache'];
    checkConsole($preview['pages']===1 && $preview['templates']===1,'discrete cache scope');
    $request=['version'=>$preview['version'],'operationId'=>bin2hex(random_bytes(16)),'confirm'=>true];
    rejected(403,fn()=>PageCache::refresh($ops,$user,$request));
    rejected(422,fn()=>PageCache::refresh($ops,$super,$request+['path'=>'other']));
    rejected(409,fn()=>PageCache::refresh($ops,$super,['version'=>'stale','operationId'=>bin2hex(random_bytes(16))]+$request));
    checkConsole(PageCache::refresh($ops,$super,$request)['state']==='success','cache refresh');
    rejected(409,fn()=>PageCache::refresh($ops,$super,$request));
    foreach($files as $i=>$file) checkConsole(file_exists($path.'/'.$file)===($i>1),'no symlinks, unknown files or sessions removed');
} finally {
    if (realpath($path)===$root.'/runtime') {
        foreach(array_reverse($files) as $file) if(is_link($path.'/'.$file) || realpath($path.'/'.$file)===$path.'/'.$file) unlink($path.'/'.$file);
        foreach(['cache','complile','session'] as $dir) rmdir($path.'/'.$dir);
        rmdir($path);
        rmdir($root);
    }
}
echo "PASS isolated audit scope, privacy, queue and two-person attestation\n";
