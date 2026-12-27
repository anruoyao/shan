<?php
declare(strict_types=1);

use Shan\AdminV2\{ConsoleOperation,ContractDesk,ContractPreview};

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
$received = null;
$render = static function (string $bytes, string $body) use (&$received): array {
    $received = [hash('sha256', $bytes), $body];
    if (getenv('ADMIN_V2_CONTRACT_PREVIEW_SOCKET')) {
        $pages = ContractPreview::render($bytes, $body);
        checkConsole(count($pages) >= 3, 'body, signature and annex pages');
        foreach ($pages as $page) {
            [$w, $h, $format] = getimagesizefromstring(base64_decode($page, true));
            checkConsole($format === IMAGETYPE_PNG && $h === 2048 && abs($w / $h - 210 / 297) < 0.002, 'fixed A4 portrait');
        }
        return $pages;
    }
    return ['synthetic page'];
};
$desk=new ContractDesk($legacy,$rbac,new ConsoleOperation($db,$rbac,$audit),$audit,$render);
$book=random_int(40000000,49000000);
$uid=random_int(5100000,5900000);
$code=(int)$actor['legacyUcode'];
$area=$actor['_legacy']['areas'][0];
$input=static fn($a,$id)=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true,'version'=>$desk->detail($actor,$book,$id)['version'],'action'=>$a]
    + ($a==='manual'?[]:['message'=>"  合成签约回复：$a\r\n请查收 ✉️  "]);
$notices=static fn()=>$legacy->query("SELECT kind,sender_name,book_title,body FROM ay_author_notice WHERE book_id=$book AND author_uid=$uid ORDER BY id")->fetchAll();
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
    foreach ([null,[],"　\n\u{200b}","\u{fe0f}","\0",str_repeat('字',2001)] as $invalid) {
        rejected(422,fn()=>$desk->submit($actor,$book,0,['message'=>$invalid]+$input('start',0)));
    }
    checkConsole(!$record() && !$notices(),'bad message never starts contract');
    $submit('start',0);
    checkConsole($notices()===[['kind'=>'contract_start','sender_name'=>$actor['_legacy']['name'],'book_title'=>'测试专用作品',
        'body'=>"合成签约回复：start\n请查收 ✉️"]],'normalized message and authenticated editor');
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
    checkConsole(count($notices())===2,'incomplete profile rolls back staged letter');
    $legacy->exec("UPDATE ay_member SET email='editorial@example.invalid' WHERE ucode=$uid");
    $preview=$desk->document($actor,$book,$id,'preview');
    checkConsole($preview['source'] === 'draft' && $preview['pages'] && !isset($preview['html'])
        && str_contains($received[1], '模拟测试笔名') && $received[0] === hash_file('sha256', book_contract_template_path()), 'draft: fill in memory');
    checkConsole(!$legacy->query("SELECT contract_file FROM ay_book_contract WHERE id=$id")->fetchColumn(), 'no archived draft');
    $submit('approve',$id);
    checkConsole($record()['status']==='signed','dual consent');
    $download=$desk->document($actor,$book,$id,'download');
    $zip=new ZipArchive();
    checkConsole($zip->open(book_contract_resolve_file($download['file']))===true && str_contains($zip->getFromName('word/document.xml'),'合成甲'),'filled document');
    $zip->close();
    $stored = book_contract_resolve_file($download['file']);
    $digest = hash_file('sha256', $stored);
    $preview = $desk->document($actor,$book,$id,'preview');
    checkConsole($preview['source'] === 'archive' && $received === [$digest, ''] && hash_file('sha256', $stored) === $digest,
        'signed: render unchanged original, no overriding XML');
    $legacy->exec("UPDATE ay_book_contract SET contract_file='book-contract-1-1-20260101.docx' WHERE id=$id");
    rejected(404, fn() => $desk->document($actor,$book,$id,'preview'));
    $legacy->exec("UPDATE ay_book_contract SET contract_file='' WHERE id=$id");
    checkConsole($desk->document($actor,$book,$id,'preview')['source'] === 'snapshot' && str_contains($received[1], '合成甲'), 'disclose reconstruction');
    $legacy->prepare('UPDATE ay_book_contract SET contract_file=? WHERE id=?')->execute([$download['file'], $id]);
    checkConsole(!isset($desk->detail($actor,$book,$id)['contract_file']),'no storage paths in API');
    if ($founder) {
        $submit('cancel',$id);
        checkConsole($record()['status']==='cancelled','founder cancellation');
    } else {
        rejected(403,fn()=>$desk->submit($actor,$book,$id,['action'=>'cancel']));
    }
    $legacy->exec("UPDATE ay_book_contract SET source='legacy' WHERE id=$id");
    $submit('manual',$id,['fields'=>['author_name'=>'合成乙','pen_name'=>'模拟测试笔名','mobile'=>'00000000000','qq'=>'123','username'=>'fixture'.$uid]]);
    checkConsole($desk->document($actor,$book,$id,'preview')['source'] === 'archive' && $received[0] !== $digest
        && $zip->open($stored) === true && str_contains($zip->getFromName('word/document.xml'), '合成乙'),'manual supplement');
    $zip->close();
    $concurrent = new ContractDesk($legacy,$rbac,new ConsoleOperation($db,$rbac,$audit),$audit,
        static function () use ($legacy,$id) {
            $legacy->exec("UPDATE ay_book_contract SET updated_at=updated_at+INTERVAL 1 SECOND WHERE id=$id");
            return ['obsolete'];
        });
    rejected(409, fn() => $concurrent->document($actor, $book, $id, 'preview'));
    $expected=['contract_start','contract_reject','contract_approve'];
    if ($founder) $expected[]='contract_cancel';
    checkConsole(array_column($notices(),'kind')===$expected,'one notice per transition, none for historical fields');
    $delivery=$db->query("SELECT action,object_id FROM ay_v2_audit_events WHERE object_type='author_notice' AND result='success'
        AND author_id='$uid' AND book_id='$book' ORDER BY id")->fetchAll();
    checkConsole(array_column($delivery,'action')===array_map(fn($kind)=>'author.notice.'.$kind,$expected)
        && array_map('intval',array_column($delivery,'object_id'))===array_map('intval',$legacy->query(
            "SELECT id FROM ay_author_notice WHERE book_id=$book AND author_uid=$uid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)),
        'only committed contract messages have matching delivery events');
    checkConsole(!preg_match('/合成乙|合成签约回复/u',json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE)), 'no identity data or reply in audit');
    $legacy->exec("UPDATE ay_content SET uid=uid+1 WHERE id=$book");
    rejected(403,fn()=>$desk->document($actor,$book,$id,'preview'));
    echo 'PASS '.($founder?'founder':'editor')." request, dual consent, rejection, rollback, DOCX, preview, supplement, privacy, transfer, cancellation rules\n";
} finally {
    $legacy->exec("DELETE FROM ay_author_notice WHERE book_id=$book AND author_uid=$uid");
    $legacy->exec("DELETE FROM ay_book_contract WHERE book_id=$book AND author_uid=$uid");
    $legacy->exec("DELETE FROM ay_content WHERE id=$book AND ucode=$code");
    $legacy->exec("DELETE FROM ay_member WHERE ucode=$uid AND username='fixture$uid'");
}
