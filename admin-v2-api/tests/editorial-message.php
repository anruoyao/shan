<?php
declare(strict_types=1);

use Shan\AdminV2\{AuthorDesk, ConsoleOperation, Editorial, LegacyReadModel};

const TEST_UNIFIED_DIRECTORY = true;
require __DIR__.'/isolated-console.php';
require dirname(__DIR__,2).'/apps/home/model/ClubModel.php';
temporaryFixture($db, 'ay_v2_operations');
$tables = ['ay_user','ay_user_role','ay_role','ay_role_area','ay_role_level','ay_area','ay_member','ay_content','ay_author_notice'];
foreach ($tables as $table) checkConsole(!$legacy->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn(), 'empty fixture '.$table);
putenv('ADMIN_V2_BRIDGE_ENABLED=1');
putenv('ADMIN_V2_BRIDGE_ORIGIN=https://console.invalid');
$_SERVER=['HTTPS'=>'on','HTTP_HOST'=>'console.invalid','HTTP_ORIGIN'=>'https://console.invalid','REQUEST_METHOD'=>'POST'];
$login=static function(int $id,int $code) use ($db,$identity,$rbac,$auth): array {
    $family=$_COOKIE[ShanAdminHandoff::FAMILY]=bin2hex(random_bytes(32));
    $pass=$_COOKIE[ShanAdminHandoff::PASS]=bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ay_v2_handoffs(family_hash,legacy_id,legacy_ucode,login_count,issued_at,valid_until,pass_hash,pass_until)
        VALUES (?,?,?,3,UTC_TIMESTAMP(6),UTC_TIMESTAMP()+INTERVAL 1 HOUR,?,UTC_TIMESTAMP()+INTERVAL 1 MINUTE)')
        ->execute([hash('sha256',$family),$id,(string)$code,hash('sha256',$pass)]);
    $_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
    return $auth->authenticate();
};
$ops=new ConsoleOperation($db,$rbac,$audit);
$desk=new AuthorDesk($legacy,$rbac,$ops);
$ed=new Editorial($legacy,$rbac,$ops);
$books=new LegacyReadModel($legacy,$rbac);
$club=new app\home\model\ClubModel($legacy);
$level=ShanEditorialAccess::MESSAGE_LEVEL;
$op=static fn(array $data): array=>$data+['confirm'=>true,'operationId'=>bin2hex(random_bytes(16))];
$send=static fn(array $actor, string $ucode, string $version): array=>$desk->message($actor,$ucode,
    $op(['action'=>'message','message'=>'合成练习站内信','version'=>$version]),true);
$edit=static fn(array $actor,int $book,string $version): array=>$ed->submit($actor,$book,0,
    $op(['action'=>'edit','changes'=>['title'=>'新合成标题 '.$book],'version'=>$version]));
try {
    foreach (['cn','en'] as $area) fixtureRow($legacy,'ay_area',['acode'=>$area]);
    foreach (['R101'=>'主编','R102'=>'责编','R103'=>'总编','R104'=>'总编','R108'=>'只发信'] as $code=>$name) {
        fixtureRow($legacy,'ay_role',['rcode'=>$code,'name'=>$name]);
        fixtureRow($legacy,'ay_role_area',['rcode'=>$code,'acode'=>'cn']);
        if ($code!=='R108') fixtureRow($legacy,'ay_role_level',['rcode'=>$code,'level'=>'/Sort/index']);
    }
    foreach ([1=>'R101',21=>'R103',22=>'R101',23=>'R102',24=>'R104',28=>'R108'] as $id=>$role) {
        fixtureRow($legacy,'ay_user',['id'=>$id,'ucode'=>(string)(10000+$id),'username'=>'fixture_'.$id,'status'=>1,'login_count'=>3]);
        fixtureRow($legacy,'ay_user_role',['ucode'=>(string)(10000+$id),'rcode'=>$role]);
    }
    fixtureRow($legacy,'ay_user_role',['ucode'=>'10021','rcode'=>'R101']);
    $seed=file_get_contents(dirname(__DIR__,2).'/upgrade/sql/20261228_editorial_message_grants.sql');
    $legacy->exec('LOCK TABLES ay_role READ, ay_role_level WRITE, ay_role_level AS prior_grant WRITE');
    try {
        checkConsole($legacy->exec($seed)===3 && $legacy->exec($seed)===0,'only the three intended default role grants, no duplicates, under release locks');
    } finally {
        $legacy->exec('UNLOCK TABLES');
    }
    $inventory=file_get_contents(dirname(__DIR__,2).'/upgrade/sql/20261228_editorial_message_grants_rollback.sql');
    $seedRows=$legacy->query($inventory)->fetchAll();
    checkConsole(count($seedRows)===3 && $legacy->query($inventory)->fetchAll()===$seedRows,'rollback inventory is read-only and captures the exact seed rows');
    fixtureRow($legacy,'ay_role_level',['rcode'=>'R108','level'=>$level]);
    foreach ([81=>['小舟',2,1],82=>['未建书',1,1],83=>['停用作者',3,0],84=>['普通会员',0,1],85=>['meter%_!',4,1]] as $uid=>[$nick,$sign,$status]) {
        fixtureRow($legacy,'ay_member',['id'=>1000+$uid,'ucode'=>$uid,'nickname'=>$nick,'username'=>'private_'.$uid,'status'=>$status,'sign'=>$sign]);
    }
    foreach ([31=>[10022,'cn',81],32=>[10023,'cn',85],33=>[10999,'en',81],34=>[0,'cn',81]] as $id=>[$editor,$area,$uid]) {
        fixtureRow($legacy,'ay_content',['id'=>$id,'mcode'=>18,'ucode'=>$editor,'acode'=>$area,'uid'=>$uid,'title'=>'合成作品 '.$id,'status'=>1]);
    }
    $founder=$login(1,10001);
    $founderGrants=$rbac->permissionCodes($founder['id']);
    $chief=$login(21,10021);
    checkConsole(!$chief['_legacy']['founder'] && $chief['_legacy']['chief'] && $rbac->isSuperAdmin($chief['id'])
        && $rbac->permissionCodes($chief['id'])===$founderGrants && $chief['_legacy']['areas']===['cn','en'], 'real multi-role chief inherits founder grants and all areas');
    checkConsole($books->books($chief,1,20,'')['total']===4 && $ed->detail($chief,33,0)['canEdit'], 'chief edits a book in another area/editor scope');
    checkConsole($edit($chief,33,$ed->detail($chief,33,0)['version'])['state']==='success','chief can save another editor’s book');
    checkConsole($club->adminHasModerationPermission(21,10021), 'old community gate recognizes a chief');
    $legacy->exec("DELETE FROM ay_role_level WHERE BINARY level='$level' AND rcode IN ('R103','R101')");
    $chief=$auth->authenticate();
    rejected(403,fn()=>$desk->recipients($chief,1,20,''));
    checkConsole($ed->detail($chief,33,0)['canEdit'],'revoking mail does not revoke chief edit');
    checkConsole($legacy->exec($seed)===2,'restore synthetic send roles for subsequent cases');
    $legacy->exec("DELETE FROM ay_user_role WHERE ucode='10021' AND rcode='R103'");
    $chief=$auth->authenticate();
    checkConsole(!$rbac->isSuperAdmin($chief['id']) && !$club->adminHasModerationPermission(21,10021),'revoked chief loses role on existing session');
    rejected(404,fn()=>$ed->detail($chief,33,0));

    foreach ([22=>[31,32],23=>[32,31]] as $id=>[$own,$other]) {
        $_SERVER['HTTP_X_CONSOLE_AREA']='cn';
        $editor=$login($id,10000+$id);
        checkConsole($ed->detail($editor,$own,0)['canEdit'] && !$rbac->isSuperAdmin($editor['id']),'edit only within authorized editorial scope');
        rejected(404,fn()=>$ed->detail($editor,$other,0));
        rejected(404,fn()=>$edit($editor,$other,str_repeat('0',64)));
        checkConsole($edit($editor,$own,$ed->detail($editor,$own,0)['version'])['state']==='success'
            && $ed->detail($editor,$own,0)['title']==='新合成标题 '.$own, 'main and responsible editors can save own book metadata');
        checkConsole(!$ed->detail($editor,34,0)['canEdit'],'unassigned is view-only');
        checkConsole($desk->recipients($editor,1,20,'')['total']===3,'no work, region or assignment filter in recipients');
        checkConsole($desk->recipients($editor,1,20,'%_!')['records'][0]['ucode']==='85','literal nickname search');
        checkConsole(!$desk->recipients($editor,1,20,'private_')['records'],'do not search private login fields');
        foreach (['4','83','84','999'] as $code) rejected(404,fn()=>$desk->recipient($editor,$code));
        $target=$id===22?'85':'82';
        rejected(404,fn()=>$desk->profile($editor,$target,[]));
        $contact=$desk->recipient($editor,$target);
        checkConsole(array_keys($contact)===['ucode','nickname','version','writeEnabled'],'least data for recipient');
        checkConsole($send($editor,$target,$contact['version'])['state']==='success','send to other editor or author with no book');
        rejected(409,fn()=>$send($editor,$target,str_repeat('0',64)));
        $role=$id===22?'R101':'R102';
        $legacy->exec("DELETE FROM ay_role_level WHERE BINARY level='$level' AND rcode='$role'");
        rejected(403,fn()=>$send($editor,$target,$contact['version']));
        checkConsole($ed->detail($auth->authenticate(),$own,0)['canEdit'],'book grant unaffected by send revocation');
    }
    $sortOnly=$login(24,10024);
    checkConsole(!$rbac->isSuperAdmin($sortOnly['id']) && !$rbac->allows($sortOnly['id'],'authors.message'), 'a role label or Sort grant is not sending authorization');
    rejected(403,fn()=>$desk->recipients($sortOnly,1,20,''));
    $senderOnly=$login(28,10028);
    rejected(403,fn()=>$desk->profile($senderOnly,'82',[]));
    rejected(403,fn()=>$ed->detail($senderOnly,31,0));
    $target=$desk->recipient($senderOnly,'82');
    checkConsole($send($senderOnly,'82',$target['version'])['state']==='success','no profile or book permission required to send');
    checkConsole((int)$legacy->query("SELECT COUNT(*) FROM ay_author_notice WHERE kind='custom'")->fetchColumn()===3,'only successful isolated notices persisted');
    checkConsole(!str_contains(json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE),'合成练习站内信'),'body not audited');
} finally {
    foreach (array_reverse($tables) as $table) $legacy->exec("DELETE FROM $table");
}
echo "PASS chief parity, independent live notice grants, recipient privacy, cross-editor sends, revocation, scoped book edits\n";
