<?php
declare(strict_types=1);

use Shan\AdminV2\MediaDesk;
require __DIR__.'/isolated-console.php';
temporaryFixture($db,'ay_v2_media');
$desk=new MediaDesk($db,$rbac,$audit);
rejected(403,fn()=>$desk->page(['id'=>2],[]));
rejected(503,fn()=>$desk->upload($super,[],[]));
rejected(422,fn()=>MediaDesk::encode('<svg/>'));
rejected(413,fn()=>MediaDesk::encode(str_repeat('a',4194305)));
$im=imagecreate(7,5);
imagecolorallocate($im,20,35,99);
ob_start();imagepng($im);$png=ob_get_clean();
[$webp,$w,$h]=MediaDesk::encode($png.'untrusted-probe');
checkConsole(getimagesizefromstring($webp)[2]===IMAGETYPE_WEBP && $w===7 && $h===5 && !str_contains($webp,'untrusted-probe'),'decoded, metadata dropped and dimensions preserved');
$name=bin2hex(random_bytes(16));
$path='/static/upload/v2-media/'.$name.'.webp';
fixtureRow($db,'ay_v2_media',['file_key'=>$name,'caption'=>'山河','ready'=>0]);
checkConsole(!MediaDesk::confirmed($db,$path) && $desk->page($super,[])['total']===0,'pending not selectable');
$db->exec('UPDATE ay_v2_media SET ready=1');
checkConsole(MediaDesk::confirmed($db,$path) && !MediaDesk::confirmed($db,$path.'.php')
    && $desk->page($super,['keyword'=>'河'])['records'][0]['path']===$path,'fixed paths and search');
echo "PASS re-encoding, image boundaries, permissions and publication state\n";
