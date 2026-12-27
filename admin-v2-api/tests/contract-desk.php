<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,ContractDesk};

require __DIR__ . '/linked-operator.php';
// DOCX tests must not write to the site's public storage or touch real contract files.
if (!defined('ROOT_PATH')) {
    umask(0077);
    $dir = realpath(sys_get_temp_dir());
    checkConsole($dir && !str_starts_with($dir.'/', realpath(dirname(__DIR__,2)).'/'), 'temporary path outside site');
    $root = $dir . '/shan-console-' . bin2hex(random_bytes(12));
    checkConsole(mkdir($root,0700), 'private output directory');
    define('ROOT_PATH', $root . '/contract-lab');
    $template = '/include/member/contracts/template.docx';
    checkConsole(mkdir(dirname(ROOT_PATH.$template),0700,true) && copy(dirname(__DIR__,2).$template,ROOT_PATH.$template), 'copied template');
    fwrite(STDERR, "Synthetic DOCX output (private, retained): $root\n");
}
checkConsole(defined('ROOT_PATH') && is_dir(ROOT_PATH) && basename(ROOT_PATH)==='contract-lab'
    && !str_starts_with(realpath(ROOT_PATH),realpath(dirname(__DIR__,2))) && !is_link(ROOT_PATH.'/uploads')
    && !is_link(ROOT_PATH.'/uploads/contracts') && file_exists(ROOT_PATH.'/include/member/contracts/template.docx'), 'separate contract-lab with copied original template');
$founder=getenv('SH_TEST_FOUNDER')==='1';
$actor=linkedOperator(['/BookContract/index','/Sort/index'],['books.read','contracts.read','contracts.document','contracts.manage','contracts.supplement','contracts.cancel'],'',$founder);
$desk=new ContractDesk($legacy,$rbac,new ConsoleOperation($db,$rbac,$audit),$audit);
$book=random_int(40000000,49000000);
$uid=random_int(5100000,5900000);
$code=(int)$actor['legacyUcode'];
$area=$actor['_legacy']['areas'][0];
$input=static fn($a,$id)=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true,'version'=>$desk->detail($actor,$book,$id)['version'],'action'=>$a];
$submit=static function($a,$id,$data=[]) use ($desk,$actor,$book,$input) {
    $outcome=$desk->submit($actor,$book,$id,$input($a,$id)+$data);
    checkConsole($outcome['state']==='success','submit '.$a);
};
$record=static fn()=>$legacy->query("SELECT id,status,author_agreed_at,editor_agreed_at FROM ay_book_contract WHERE book_id=$book ORDER BY id DESC LIMIT 1")->fetch();
$base=['book_id'=>$book,'author_uid'=>$uid,'editor_ucode'=>$code,'initiator_type'=>'author','initiator_uid'=>$uid,'status'=>'pending_editor','source'=>'workflow'];
checkConsole(!$record() && !$legacy->query("SELECT 1 FROM ay_member WHERE ucode=$uid")->fetchColumn(),'unused test identities');
fixtureRow($legacy,'ay_content',['id'=>$book,'uid'=>$uid,'acode'=>$area,'ucode'=>$code,'title'=>'测试专用作品','author'=>'模拟测试笔名','status'=>1,'mcode'=>18]);
try {
    fixtureRow($legacy,'ay_member',['ucode'=>(string)$uid,'username'=>'fixture'.$uid,'status'=>1,'nickname'=>'模拟测试笔名','xingming'=>'合成甲','usermobile'=>'00000000000','qq'=>'00123']);
    $submit('start',0);
    $r=$record();
    checkConsole($r['status']==='pending_author' && $r['author_agreed_at']===null && $r['editor_agreed_at']!==null,'editor never signs for author');
    rejected(409,fn()=>$desk->detail($actor,$book,0));
    rejected(403,fn()=>$desk->submit($actor,$book,$r['id'],$input('approve',$r['id'])));
    rejected(403,fn()=>$desk->document($super,$book,$r['id'],'preview'));
    $legacy->exec("UPDATE ay_book_contract SET status='rejected' WHERE id={$r['id']}");
    fixtureRow($legacy,'ay_book_contract',$base);
    $id=$record()['id'];
    rejected(403,fn()=>$desk->submit($actor,$book,$id,$input('approve',$id)));
    $submit('reject',$id);
    checkConsole($record()['status']==='rejected','reject');
    fixtureRow($legacy,'ay_book_contract',$base+['author_agreed_at'=>'2026-12-01 12:13:14']);
    $id=$record()['id'];
    $request=$input('approve',$id);
    rejected(409,fn()=>$desk->submit($actor,$book,$id,$request));
    checkConsole($record()['editor_agreed_at']===null,'incomplete profile rolls back agreement');
    $legacy->exec("UPDATE ay_member SET email='editorial@example.invalid' WHERE ucode=$uid");
    $preview=$desk->document($actor,$book,$id,'preview');
    checkConsole(str_contains($preview['html'],'模拟测试笔名') && !str_contains($preview['html'],'<script'),'sandboxed preview');
    $submit('approve',$id);
    checkConsole($record()['status']==='signed','dual consent');
    $download=$desk->document($actor,$book,$id,'download');
    $zip=new ZipArchive();
    checkConsole($zip->open(book_contract_resolve_file($download['file']))===true && str_contains($zip->getFromName('word/document.xml'),'合成甲'),'filled document');
    $zip->close();
    checkConsole(!isset($desk->detail($actor,$book,$id)['contract_file']),'no storage paths in API');
    if ($founder) {
        $submit('cancel',$id);
        checkConsole($record()['status']==='cancelled','founder cancellation');
    } else {
        rejected(403,fn()=>$desk->submit($actor,$book,$id,['action'=>'cancel']));
    }
    $legacy->exec("UPDATE ay_book_contract SET source='legacy' WHERE id=$id");
    $submit('manual',$id,['fields'=>['author_name'=>'合成乙','pen_name'=>'模拟测试笔名','mobile'=>'00000000000','qq'=>'123','username'=>'fixture'.$uid]]);
    checkConsole(str_contains($desk->document($actor,$book,$id,'preview')['html'],'合成乙'),'manual supplement');
    checkConsole(!$db->query("SELECT 1 FROM ay_v2_audit_events WHERE CONCAT(after_json,before_json,detail_json) LIKE '%合成乙%'")->fetchColumn(),'no identity data in audit');
    $legacy->exec("UPDATE ay_content SET uid=uid+1 WHERE id=$book");
    rejected(403,fn()=>$desk->document($actor,$book,$id,'preview'));
    echo 'PASS '.($founder?'founder':'editor')." request, dual consent, rejection, rollback, DOCX, preview, supplement, privacy, transfer, cancellation rules\n";
} finally {
    $legacy->exec("DELETE FROM ay_book_contract WHERE book_id=$book AND author_uid=$uid");
    $legacy->exec("DELETE FROM ay_content WHERE id=$book AND ucode=$code");
    $legacy->exec("DELETE FROM ay_member WHERE ucode=$uid AND username='fixture$uid'");
}
