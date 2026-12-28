<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation, LegacyRbacDesk};

const TEST_UNIFIED_DIRECTORY = true;
require __DIR__.'/isolated-console.php';
temporaryFixture($db, 'ay_v2_operations');
// The writer opens a second connection, so use only checked empty offline ACL tables.
$tables = ['ay_user_role','ay_role_area','ay_role_level','ay_user','ay_role','ay_menu_action','ay_menu','ay_type','ay_area'];
foreach ($tables as $table) checkConsole(!$legacy->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn(), 'empty isolated '.$table);
putenv('ADMIN_V2_BRIDGE_ENABLED=1');
putenv('ADMIN_V2_BRIDGE_ORIGIN=https://console.invalid');
$_SERVER = ['HTTPS'=>'on','HTTP_HOST'=>'console.invalid','HTTP_ORIGIN'=>'https://console.invalid','REQUEST_METHOD'=>'POST'];
$issue = static function(int $id, string $code) use ($db, $identity, $rbac, $auth): array {
    $family = $_COOKIE[ShanAdminHandoff::FAMILY] = bin2hex(random_bytes(32));
    $pass = $_COOKIE[ShanAdminHandoff::PASS] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ay_v2_handoffs(family_hash,legacy_id,legacy_ucode,login_count,issued_at,valid_until,pass_hash,pass_until)
        VALUES (?,?,?,3,UTC_TIMESTAMP(6),UTC_TIMESTAMP()+INTERVAL 1 HOUR,?,UTC_TIMESTAMP()+INTERVAL 1 MINUTE)')
        ->execute([hash('sha256',$family),$id,$code,hash('sha256',$pass)]);
    $_SERVER['HTTP_AUTHORIZATION'] = $identity->exchange($rbac)['token'];
    return $auth->authenticate();
};
$op = static fn(): array => ['confirm'=>true,'operationId'=>bin2hex(random_bytes(16))];
$desk = new LegacyRbacDesk($legacy, $identity, $rbac, new ConsoleOperation($db,$rbac,$audit));
try {
    fixtureRow($legacy,'ay_area',['acode'=>'cn']);
    fixtureRow($legacy,'ay_area',['acode'=>'en']);
    fixtureRow($legacy,'ay_role',['rcode'=>'R109','name'=>'合成编辑组']);
    fixtureRow($legacy,'ay_role',['rcode'=>'R103','name'=>'合成总编组']);
    fixtureRow($legacy,'ay_role_level',['rcode'=>'R109','level'=>'/Sort/index']);
    fixtureRow($legacy,'ay_role_area',['rcode'=>'R109','acode'=>'cn']);
    fixtureRow($legacy,'ay_user_role',['rcode'=>'R109','ucode'=>'10009']);
    fixtureRow($legacy,'ay_user',['id'=>1,'ucode'=>'10001','username'=>'fixture_founder','status'=>1,'login_count'=>3]);
    fixtureRow($legacy,'ay_user',['id'=>9,'ucode'=>'10009','username'=>'fixture_editor','status'=>1,'login_count'=>3]);
    fixtureRow($legacy,'ay_user',['id'=>8,'ucode'=>'10008','username'=>'fixture_chief','status'=>1,'login_count'=>3]);
    fixtureRow($legacy,'ay_user_role',['rcode'=>'R103','ucode'=>'10008']);
    foreach ([['M1','/Sort/index'],['M2','/admin/Single/index/mcode/1']] as [$code,$url]) {
        fixtureRow($legacy,'ay_menu',['mcode'=>$code,'url'=>$url,'name'=>'菜单']);
    }
    fixtureRow($legacy,'ay_menu_action',['mcode'=>'M2','action'=>'mod']);
    fixtureRow($legacy,'ay_type',['tcode'=>'T101','item'=>'修改','value'=>'mod']);
    $staff = $issue(9,'10009');
    $staffToken = $_SERVER['HTTP_AUTHORIZATION'];
    rejected(403, fn()=>$desk->createRole($staff, []));
    $founder = $issue(1,'10001');
    $founderToken = $_SERVER['HTTP_AUTHORIZATION'];
    $config = $desk->meta();
    checkConsole($config['writeEnabled'] && $config['menus'][1]['actions'][1] === ['label'=>'修改','level'=>'/admin/Single/mod'], 'dedicated writer and old menu action path');
    $role = ['name'=>'测试新组','description'=>'范围说明','areas'=>['cn'],'levels'=>['/Sort/index','/admin/Single/mod']];
    rejected(422, fn()=>$desk->createRole($founder, ['levels'=>['/NotAMenu/grant']]+$role+$op()));
    $newRole = $desk->createRole($founder, $role+$op());
    checkConsole($newRole['state']==='success' && $desk->role('R110')['levels']===['/admin/Single/mod','/Sort/index'], 'create role with paths');
    fixtureRow($legacy,'ay_role_level',['rcode'=>'R110','level'=>'/historical/path']);
    $before = $desk->role('R110');
    checkConsole($desk->updateRole($founder,'R110', ['version'=>$before['version'],'areas'=>['en'],'levels'=>['/Sort/index','/historical/path']]+$op())['state']==='success', 'edit grants, keep existing historical path');
    checkConsole($desk->role('R110')['areas']===['en'], 'replace scope');
    rejected(409, fn()=>$desk->updateRole($founder,'R110',['version'=>$before['version']]+$op()));
    $password = 'fixture-Long#Pass!';
    $account = ['username'=>'fixture_new','realname'=>'合成管理员','roles'=>['R110'],'password'=>$password,'status'=>1];
    rejected(422, fn()=>$desk->createAccount($founder,['username'=>'wrong account']+$account+$op()));
    rejected(422, fn()=>$desk->createAccount($founder,['roles'=>['R999']]+$account+$op()));
    rejected(403, fn()=>$desk->updateAccount($founder,'1',$op()));
    $create = $op()+$account;
    $res = $desk->createAccount($founder,$create);
    checkConsole($res['state']==='success', 'create administrator');
    $created = $desk->account($res['objectId']);
    checkConsole($created['username']==='fixture_new' && $created['status']===1 && !isset($created['password']), 'correct generated ID and no credential exposure');
    checkConsole($legacy->query("SELECT password FROM ay_user WHERE username='fixture_new'")->fetchColumn()===encrypt_string($password), 'original login format');
    rejected(409, fn()=>$desk->createAccount($founder, $create));
    $old = $desk->account('9');
    checkConsole($desk->updateAccount($founder,'9',['status'=>0,'roles'=>['R110'],'version'=>$old['version']]+$op())['state']==='success', 'disable and reassign');
    $disabled = $desk->account('9');
    checkConsole($disabled['status']===0 && array_column($disabled['roles'],'code')===['R110'],'persisted role and status');
    $_SERVER['HTTP_AUTHORIZATION'] = $staffToken;
    rejected(401,fn()=>$auth->authenticate());
    $_SERVER['HTTP_AUTHORIZATION'] = $founderToken;
    $founder = $auth->authenticate();
    checkConsole($desk->updateAccount($founder,'9',['status'=>1,'version'=>$disabled['version']]+$op())['state']==='success','re-enable');
    $_SERVER['HTTP_AUTHORIZATION'] = $staffToken;
    rejected(401,fn()=>$auth->authenticate());
    $newStaff = $issue(9,'10009');
    checkConsole($newStaff['_legacy']['areas']===['en'] && !$rbac->allows((int)$newStaff['id'],'roles.manage'),'old role scope is live without founder escalation');
    $chief = $issue(8,'10008');
    $before = $desk->role('R110');
    $levels = [...$before['levels'], ShanEditorialAccess::MESSAGE_LEVEL];
    checkConsole($desk->updateRole($chief,'R110',['levels'=>$levels,'version'=>$before['version']]+$op())['state']==='success',
        'chief updates role under the existing column-level privileges and locks');
    checkConsole(in_array(ShanEditorialAccess::MESSAGE_LEVEL,$desk->role('R110')['levels'],true),'assignable notice grant persisted');
    rejected(403,fn()=>$desk->updateAccount($chief,'1',$op()));
    rejected(403,fn()=>$desk->updateAccount($chief,'8',$op()));
    $new = $desk->account('9');
    checkConsole($desk->updateAccount($chief,'9',['status'=>0,'version'=>$new['version']]+$op())['state']==='success',
        'chief may disable another editor and revoke the handoff');
    $legacy->exec("UPDATE ay_user_role SET rcode='R109' WHERE ucode='10008'");
    rejected(403,fn()=>$desk->updateRole($chief,'R110',['version'=>$desk->role('R110')['version']]+$op()));
    checkConsole(!$rbac->isSuperAdmin($auth->authenticate()['id']),'chief directory capability lost with the real role');
    $auditJson = json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll());
    checkConsole(!str_contains($auditJson,$password) && !str_contains($auditJson,encrypt_string($password)), 'no password or hash in the audit');
} finally {
    foreach ($tables as $table) $legacy->exec("DELETE FROM $table");
}
echo "PASS founder and chief old RBAC: metadata, locked account and role writes, revocation, conflict, replay, no secrets\n";
