<?php
declare(strict_types=1);

use Shan\AdminV2\{AdminDirectory, LegacyReadModel};

const TEST_UNIFIED_DIRECTORY = true;
require __DIR__.'/isolated-console.php';
temporaryFixture($legacy,'ay_user','ay_user_role','ay_role','ay_role_level','ay_role_area','ay_area','ay_content');
putenv('ADMIN_V2_BRIDGE_ENABLED=1');
putenv('ADMIN_V2_BRIDGE_ORIGIN=https://console.invalid');
$_SERVER = ['HTTPS'=>'on','HTTP_HOST'=>'console.invalid','HTTP_ORIGIN'=>'https://console.invalid','REQUEST_METHOD'=>'POST'];
fixtureRow($legacy,'ay_area',['acode'=>'cn']);
fixtureRow($legacy,'ay_area',['acode'=>'en']);
fixtureRow($legacy,'ay_role',['rcode'=>'R109']);
fixtureRow($legacy,'ay_role_level',['rcode'=>'R109','level'=>'/Sort/index']);
fixtureRow($legacy,'ay_role_area',['rcode'=>'R109','acode'=>'cn']);
fixtureRow($legacy,'ay_user_role',['rcode'=>'R109','ucode'=>'9173']);
foreach ([1=>['10001','boss'], 9=>['9173','local_test_1'],14=>['9123','noarea']] as $id=>[$code,$name]) {
    fixtureRow($legacy,'ay_user',['id'=>$id,'ucode'=>$code,'username'=>$name,'status'=>1,'login_count'=>3]);
}
foreach ([1=>['cn',9173],2=>['cn',0],3=>['cn',9200],4=>['en',9173]] as $id=>[$area,$editor]) {
    fixtureRow($legacy,'ay_content',['id'=>$id,'acode'=>$area,'mcode'=>18,'ucode'=>$editor,'title'=>'合成作品']);
}
$issue = static function(int $id,string $code,int $count=3,int $ttl=60) use ($db): void {
    $family = $_COOKIE[ShanAdminHandoff::FAMILY] = bin2hex(random_bytes(32));
    $pass = $_COOKIE[ShanAdminHandoff::PASS] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ay_v2_handoffs(family_hash,legacy_id,legacy_ucode,login_count,issued_at,valid_until,pass_hash,pass_until)
        VALUES (?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP()+INTERVAL 1 HOUR,?,UTC_TIMESTAMP()+INTERVAL ? SECOND)')
        ->execute([hash('sha256',$family),$id,$code,$count,hash('sha256',$pass),$ttl]);
};
rejected(410, fn()=>$auth->login('local_test_1',$pass));
$_SERVER['HTTP_AUTHORIZATION']=bin2hex(random_bytes(32));
fixtureRow($db,'ay_v2_tokens',['user_id'=>1,'token_hash'=>hash('sha256',$_SERVER['HTTP_AUTHORIZATION']),'expires_at'=>'2037-01-01']);
rejected(401,fn()=>$auth->authenticate());
checkConsole(!$rbac->isSuperAdmin(1) && !$rbac->permissionCodes(1),'no independent role fallback');
$issue(14,'9123'); rejected(403,fn()=>$identity->exchange($rbac));
$issue(9,'9173',2); rejected(401,fn()=>$identity->exchange($rbac));
$issue(1,'9173'); rejected(403,fn()=>$identity->exchange($rbac));
$issue(9,'10001'); rejected(403,fn()=>$identity->exchange($rbac));
$issue(9,'9173',3,-2); rejected(403,fn()=>$identity->exchange($rbac));
$issue(9,'9173'); $_SERVER['HTTP_ORIGIN']='https://other.invalid'; rejected(403,fn()=>$identity->exchange($rbac));
checkConsole(!(int)$db->query('SELECT COUNT(*) FROM ay_v2_admin_links')->fetchColumn(),'no residue after failed exchange');
$_SERVER['HTTP_ORIGIN']='https://console.invalid';
$_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
rejected(403,fn()=>$identity->exchange($rbac));
$user=$auth->authenticate();
$id=$user['id'];
checkConsole($id>3 && $user['username']==='local_test_1' && !$rbac->isSuperAdmin($id),'no username-based merge with the local superuser');
checkConsole($db->query("SELECT password_hash FROM ay_v2_users WHERE id=$id")->fetchColumn()==='!'
    && !$db->query("SELECT COUNT(*) FROM ay_v2_user_roles WHERE user_id=$id")->fetchColumn(),'no secondary credential or persistent role');
checkConsole($rbac->allows($id,'books.review') && $rbac->allows($id,'authors.message') && !$rbac->allows($id,'contracts.manage') && !$rbac->allows($id,'accounts.read')
    && !$rbac->allows($id,'audit.site.read') && !$rbac->allows($id,'analytics.readers.read') && !$rbac->allows($id,'royalties.ledger.manage'),'role boundaries');
checkConsole((new LegacyReadModel($legacy,$rbac))->books($user,1,20,'')['total']===2,'area and editor scope');
rejected(403,fn()=>$auth->updateSettings($user,['action'=>'password']));
$legacy->exec("UPDATE ay_user SET username='renamed' WHERE id=9");
$legacy->exec("UPDATE ay_role_level SET level='/BookContract/index'");
$db->beginTransaction();
rejected(403,fn()=>$rbac->lockActiveWriteActor($user,'books.review'));
$db->rollBack();
$user=$auth->authenticate();
checkConsole($user['username']==='renamed' && $rbac->allows($id,'contracts.manage') && !$rbac->allows($id,'books.review')
    && !$rbac->allows($id,'authors.message'),'live name and role');
$issue(9,'9173'); $_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
checkConsole($auth->authenticate()['id']===$id,'repeat login keeps original audit ID');
$legacy->exec('UPDATE ay_user SET status=0 WHERE id=9');
rejected(401,fn()=>$auth->authenticate());
$legacy->exec('UPDATE ay_user SET status=1,login_count=4 WHERE id=9');
rejected(401,fn()=>$auth->authenticate());
$legacy->exec("UPDATE ay_user SET create_time='2027-02-01 00:00:00' WHERE id=9");
$issue(9,'9173',4); rejected(409,fn()=>$identity->exchange($rbac));
$issue(1,'10001'); $_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
$root=$auth->authenticate();
checkConsole($rbac->isSuperAdmin($root['id']) && $rbac->allows($root['id'],'club.read') && $rbac->allows($root['id'],'audit.channel.read')
    && $rbac->allows($root['id'],'accounts.manage') && $rbac->allows($root['id'],'roles.manage'),'only exact founder may maintain the legacy directory');
checkConsole((new LegacyReadModel($legacy,$rbac))->books($root,1,20,'')['total']===4,'all authorized areas');
$directory = new AdminDirectory($legacy,$identity,$rbac);
checkConsole($directory->page('accounts',1,20,'')['total']===3 && $directory->page('roles',1,20,'')['records'][0]['areas']===['cn']
    && !$directory->permissions('9')['founder'] && $rbac->isSuperAdmin($root['id']),'source directory and preview do not switch identities');
$db->beginTransaction();
$rbac->lockSuperAdmin($root['id']);
$rbac->lockActiveWriteActor($root,'books.assign');
$db->rollBack();
putenv('ADMIN_V2_BRIDGE_ENABLED=0');
rejected(401,fn()=>$auth->authenticate());
putenv('ADMIN_V2_BRIDGE_ENABLED=1');
$auth->logout($root);
checkConsole($db->query('SELECT COUNT(*) FROM ay_v2_handoffs WHERE token_hash IS NOT NULL AND legacy_id=1 AND revoked_at IS NULL')->fetchColumn()===0,
    'signed out handoff cannot be resumed');
rejected(401,fn()=>$auth->authenticate());
echo "PASS single-source admin login, scope, revocation, old token retirement, founder and directory\n";
