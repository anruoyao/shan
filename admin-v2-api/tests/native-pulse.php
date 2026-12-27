<?php
declare(strict_types=1);

use Shan\AdminV2\{ReaderPulse, Insights};

require __DIR__.'/isolated-console.php';
temporaryFixture($db, 'ay_v2_pulse_live','ay_v2_pulse_views','ay_v2_pulse_titles','ay_v2_pulse_hours');
define('IS_INDEX', true);
require dirname(__DIR__,2).'/api/v1/app/activity.php';
function app_api_method(): string { return $_SERVER['REQUEST_METHOD']; }
function app_api_token(bool $onlyHeader): string {
    checkConsole($onlyHeader, 'header identity only');
    return $_SERVER['HTTP_X_TOKEN'] ?? '';
}
function app_api_token_hash(string $token): string { return hash('sha256',$token); }
$dsql = new class {
    public bool $active = true;
    public function query(string $sql, string $master, mixed $unused, bool $throws): self {
        checkConsole(str_starts_with($sql,'SELECT m.ucode,t.expire_time') && $master === 'master' && $throws, 'read-only current login');
        return $this;
    }
    public function fetch_assoc(): ?array { return $this->active ? ['ucode'=>32145,'expire_time'=>date('Y-m-d H:i:s',time()+60)] : null; }
    public function free(): void {}
};
$now = time();
$key = bin2hex(random_bytes(32));
putenv('SH_PULSE_ENABLED=1');
putenv('SH_PULSE_KEY='.$key);
putenv('SH_PULSE_APP_ENABLED=1');
$pulse = new ReaderPulse($db,$key);
$_SERVER = ['REQUEST_METHOD'=>'GET'];
$data = ['locked'=>false,'book_id'=>11,'chapter_id'=>12,'content'=>'仅测试正文'];
checkConsole(!ShanNativePulse::issue('chapter',$data,$now), 'opt in required');
$_SERVER['HTTP_X_SHAN_ACTIVITY'] = '1';
checkConsole(!ShanNativePulse::issue('chapter',['locked'=>true]+$data,$now) && !ShanNativePulse::issue('pay/status',$data,$now), 'locked or not reading');
checkConsole(!ShanNativePulse::issue('chapter',['tip'=>'需订阅']+$data,$now)
    && !ShanNativePulse::issue('chapter',['content'=>'<p> </p>']+$data,$now), 'no paywall or blank body');
$ping = ShanNativePulse::issue('ping',['name'=>'shbook-app-api'],$now);
$_SERVER['HTTP_X_SHAN_VISITOR']=$ping['X-Shan-Visitor'];
$_SERVER['REQUEST_METHOD']='POST';
checkConsole(!ShanNativePulse::receive(['view'=>$ping['X-Shan-View'],'seq'=>1,'seconds'=>30],$now,$pulse), 'browse cannot earn reading time');
$_SERVER['REQUEST_METHOD']='GET';
unset($_SERVER['HTTP_X_SHAN_VISITOR']);
$proof = ShanNativePulse::issue('chapter',$data,$now);
checkConsole(isset($proof['X-Shan-Visitor'], $proof['X-Shan-View']) && !(int)$db->query('SELECT COUNT(*) FROM ay_v2_pulse_hours')->fetchColumn(), 'issued response is not a hit');
$_SERVER['REQUEST_METHOD'] = 'POST';
$event = ['view'=>$proof['X-Shan-View'],'seq'=>1,'seconds'=>0];
$send = static fn(array $fields,int $seconds=0): bool=>ShanNativePulse::receive($fields+$event,$now+$seconds,$pulse);
checkConsole(!$send([]), 'guest receipt required');
$_SERVER['HTTP_X_SHAN_VISITOR']=$proof['X-Shan-Visitor'];
checkConsole(!$send(['book'=>44]) && $send([]) && !$send([]) && $send(['seq'=>2,'seconds'=>30],30) && !$send(['seq'=>3],14401), 'no spoofed ID, replay, expiry');
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['HTTP_X_TOKEN']=bin2hex(random_bytes(32));
$member = ShanNativePulse::issue('chapter',$data,$now);
checkConsole(!isset($member['X-Shan-Visitor']), 'no guest link after login');
$_SERVER['REQUEST_METHOD']='POST';
checkConsole(!$send([]) && $send(['view'=>$member['X-Shan-View']]), 'guest proof discarded after login');
$_SERVER['HTTP_X_TOKEN']=bin2hex(random_bytes(32));
checkConsole(!$send(['view'=>$member['X-Shan-View'],'seq'=>2],31), 'different device proof');
$dsql->active=false;
try { $send(['view'=>$member['X-Shan-View'],'seq'=>3],61); throw new LogicException('expected revocation'); }
catch (RuntimeException $e) { checkConsole($e->getMessage()==='Inactive app identity','no refresh of revoked login'); }
$report = new Insights($db,null,$rbac);
foreach (['app','all','pc'] as $surface) {
    $values = $report->overview($super,['surface'=>$surface],$now+61);
    checkConsole($surface==='pc' ? $values['activity']===null : ($values['activity']['guests']['online']===1
        && $values['activity']['members']['weekly']===1 && array_sum(array_column($values['trend'],'reads'))===1), 'surface '.$surface);
}
echo "PASS native opt-in, protected content, no preloading, receipt validation, member rotation, offline analytics.\n";
