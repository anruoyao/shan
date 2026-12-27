<?php
declare(strict_types=1);

use Shan\AdminV2\{AuditActors, AuditView};
require __DIR__.'/isolated-console.php';

temporaryFixture($legacy, 'ay_member', 'ay_user', 'ay_content');
foreach ([2=>'旧站管理员',8=>'编辑小青',9=>'13812345678'] as $id=>$name) {
    fixtureRow($legacy,'ay_user',['id'=>$id,'username'=>$name,'ucode'=>'500'.$id,'create_time'=>'2020-01-01 08:00:00']);
}
fixtureRow($db,'ay_v2_admin_links',['user_id'=>2,'legacy_id'=>8,'legacy_ucode'=>'5008',
    'legacy_created'=>'2020-01-01 08:00:00','linked_at'=>'2025-01-01 00:00:00','linked_by'=>2]);
foreach ([[2,19,0,'同号误配','小船'],[19,2,2,'山间月','春风'],[21,21,2,'user@example.test','作者笔名'],
          [22,22,2,'+86 139-0000-0000','1234567'], [23,23,0,'普通读者','可见昵称']] as [$id,$code,$sign,$login,$nickname]) {
    fixtureRow($legacy,'ay_member',['id'=>$id,'ucode'=>$code,'sign'=>$sign,'username'=>$login,'nickname'=>$nickname,
        'register_time'=>'2024-01-01 08:00:00']);
}
$events = [];
foreach ([['admin_v2','admin',2],['legacy_admin','admin',2],['legacy_author','author',2],['legacy_app','author',21],
          ['legacy_app','author',22],['legacy_member_web','member',23],['legacy_admin','legacy_admin',9],
          ['channel_api','channel',2],['admin_v2','anonymous',2],['legacy_app','admin',2],['legacy_admin','admin',999],
          ['legacy_member_app','member',19],['admin_v2','admin',3]] as [$source,$type,$id]) {
    $events[]=['source'=>$source,'actor_type'=>$type,'actor_id'=>(string)$id,'actor_label'=>'old@example.test',
        'before_json'=>null,'after_json'=>null,'detail_json'=>null,'author_label'=>'139-0000-0000',
        'actor_roles'=>'[]','occurred_at'=>'2026-01-01 00:00:01','object_type'=>'admin_account','object_label'=>'old@example.test','object_id'=>'2','book_id'=>'42'];
}
$show=static function(array $operator) use ($db,$legacy,$rbac,$events):array {
    $view=new AuditView($rbac,$legacy,$operator);
    return array_map($view->project(...),(new AuditActors($db,$legacy,$rbac,$operator))->labelPage($events));
};
$names=static fn(array $rows):array=>array_map(static fn(array $row)=>$row['actor_name']??null,$rows);
$list=$show($super);
checkConsole($names($list)===['编辑小青','旧站管理员','山间月','作者笔名',null,'普通读者',null,null,null,null,null,'同号误配',null],
    'IDs are scoped by origin, actor type, binding and member code');
checkConsole($list[3]['actor_name_kind']==='nickname' && !preg_match('/@|138123|139-|1234567/',json_encode($list)),'contacts not projected');
$actor=['id'=>2,'legacyUserId'=>'8'];
checkConsole(array_filter($names($show($actor)))===[0=>'编辑小青'],'own account only');
$db->exec("INSERT INTO ay_v2_role_permissions VALUES (2,'authors.read',NOW()),(2,'members.read',NOW()),(2,'accounts.read',NOW())");
$db->exec("INSERT INTO ay_v2_role_scopes VALUES (2,'authors','2',NOW())");
checkConsole(array_filter($names($show($actor)))===[0=>'编辑小青',1=>'旧站管理员',2=>'山间月',5=>'可见昵称',11=>'小船'],'directory grants never substitute for author scope');
$actor['_legacy']=['founder'=>false,'code'=>'5008','areas'=>['cn']];
checkConsole(!isset($show($actor)[2]['actor_name']),'editor and area scope');
fixtureRow($legacy,'ay_content',['id'=>42,'uid'=>2,'mcode'=>18,'ucode'=>5008,'acode'=>'cn']);
checkConsole($show($actor)[2]['actor_name']==='山间月','authorized author name');
$legacy->exec("UPDATE ay_user SET create_time='2020-02-01 08:00:00' WHERE id=8");
$legacy->exec("UPDATE ay_member SET register_time='2026-01-01 08:00:02' WHERE ucode=2");
$list=$show($super);
checkConsole(!isset($list[0]['actor_name']) && !isset($list[2]['actor_name']),'stale links and account recreation');
checkConsole(!array_filter($names((new AuditActors($db,null,$rbac,$super))->labelPage($events))),'no guesses without a directory');
echo "PASS audit account projection, ID namespaces, scope, contact masking and historical fallback\n";
