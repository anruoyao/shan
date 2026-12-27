<?php
declare(strict_types=1);

require_once __DIR__ . '/isolated-console.php';
temporaryFixture($db,'ay_v2_operations');

/** Create only synthetic records, on the offline legacy fixture. Never edit an existing identity. */
function linkedOperator(array $levels, array $grants, string $requestedRole='', bool $founder=false): array
{
    global $db,$legacy,$super,$auth,$rbac,$identity;
    $id=$founder?1:random_int(100000,900000);
    $code=$founder?'10001':(string) ($id+1000000);
    if ($founder) {
        putenv('ADMIN_V2_BRIDGE_FOUNDER_USER=2');
    }
    $role=$requestedRole ?: 'L'.$id;
    $area='zone'.$id;
    checkConsole(preg_match('/^[RL][0-9]+$/D',$role)===1 && !$legacy->query("SELECT 1 FROM ay_role WHERE rcode='$role'")->fetchColumn(),'use an unused test role');
    putenv('ADMIN_V2_BRIDGE_ENABLED=1');
    putenv('ADMIN_V2_BRIDGE_ORIGIN=https://console.invalid');
    $_SERVER = ['HTTPS'=>'on','HTTP_HOST'=>'console.invalid','HTTP_ORIGIN'=>'https://console.invalid','REQUEST_METHOD'=>'POST'];
    fixtureRow($legacy,'ay_user',['id'=>$id,'ucode'=>$code,'username'=>'fixture_'.$id,'status'=>1,'login_count'=>4]);
    register_shutdown_function(static function () use ($legacy,$id,$role,$code,$area) {
        $legacy->exec("DELETE FROM ay_user_role WHERE rcode='$role' AND ucode='$code'");
        $legacy->exec("DELETE FROM ay_role_level WHERE rcode='$role'");
        $legacy->exec("DELETE FROM ay_role_area WHERE rcode='$role' AND acode='$area'");
        $legacy->exec("DELETE FROM ay_area WHERE acode='$area'");
        $legacy->exec("DELETE FROM ay_role WHERE rcode='$role'");
        $legacy->exec("DELETE FROM ay_user WHERE id=$id AND ucode='$code'");
    });
    fixtureRow($legacy,'ay_role',['rcode'=>$role,'name'=>'验收']);
    fixtureRow($legacy,'ay_user_role',['ucode'=>$code,'rcode'=>$role]);
    fixtureRow($legacy,'ay_area',['acode'=>$area]);
    fixtureRow($legacy,'ay_role_area',['rcode'=>$role,'acode'=>$area]);
    foreach ($levels as $level) {
        fixtureRow($legacy,'ay_role_level',['rcode'=>$role,'level'=>$level]);
    }
    foreach ($grants as $grant) {
        $db->prepare('INSERT INTO ay_v2_role_permissions VALUES(2,?,NOW())')->execute([$grant]);
    }
    $db->exec('INSERT INTO ay_v2_linked_role_scopes VALUES (2)');
    $link=['action'=>'link','legacyId'=>(string)$id,'legacyUcode'=>$code];
    $link['version']=$identity->preview($super,2,$link,$rbac)['version'];
    $identity->change($super,2,$link,$rbac);
    $family = $_COOKIE[ShanAdminHandoff::FAMILY] = bin2hex(random_bytes(32));
    $pass = $_COOKIE[ShanAdminHandoff::PASS] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ay_v2_handoffs(family_hash,legacy_id,legacy_ucode,login_count,issued_at,valid_until,pass_hash,pass_until)
      VALUES (?,?,?,4,UTC_TIMESTAMP(6),UTC_TIMESTAMP()+INTERVAL 1 HOUR,?,UTC_TIMESTAMP()+INTERVAL 60 SECOND)')
      ->execute([hash('sha256',$family),$id,$code,hash('sha256',$pass)]);
    $_SERVER['HTTP_AUTHORIZATION']=$identity->exchange($rbac)['token'];
    return $auth->authenticate();
}
