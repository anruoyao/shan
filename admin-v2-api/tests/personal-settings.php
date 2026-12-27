<?php
declare(strict_types=1);

require __DIR__.'/isolated-console.php';
$_SERVER['HTTP_AUTHORIZATION']=$auth->login('local_test_2',$pass)['token'];
$auth->login('local_test_2',$pass);
$user=$auth->authenticate();
checkConsole($auth->settings($user)['sessions']===2,'sessions');
$form=['action'=>'profile','displayName'=>'书盟编辑','email'=>'operator@example.invalid'];
rejected(422,fn()=>$auth->updateSettings($user,['roleIds'=>[1]]+$form));
$auth->updateSettings($user,$form);
rejected(409,fn()=>$auth->updateSettings($user,$form));
$user=$auth->authenticate();
checkConsole($user['display_name']==='书盟编辑' && $user['username']==='local_test_2','identity retained');
$next=bin2hex(random_bytes(16));
$change=['action'=>'password','current'=>$pass,'next'=>$next];
rejected(403,fn()=>$auth->updateSettings($user+['_legacy'=>[]],$change));
rejected(422,fn()=>$auth->updateSettings($user,['current'=>'incorrect']+$change));
rejected(422,fn()=>$auth->updateSettings($user,['next'=>$pass]+$change));
checkConsole($auth->updateSettings($user,$change)['signedOut'],'expired after password change');
rejected(401,fn()=>$auth->authenticate());
checkConsole($auth->settings($user)['sessions']===0,'all tokens inactive');
$_SERVER['HTTP_AUTHORIZATION']=$auth->login('local_test_2',$next)['token'];
checkConsole($auth->authenticate()['id']===2,'new password valid');
$events=json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll());
foreach ([$pass,$next,$form['email']] as $private) checkConsole(!str_contains($events,$private),'private fields not logged');
echo "PASS personal profile, scope, old login restrictions, password checks and revocation\n";
