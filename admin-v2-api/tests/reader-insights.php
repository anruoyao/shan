<?php
declare(strict_types=1);

use Shan\AdminV2\Audit;
use Shan\AdminV2\Database;
use Shan\AdminV2\HttpException;
use Shan\AdminV2\Insights;
use Shan\AdminV2\Rbac;
use Shan\AdminV2\ReaderPulse;

if (PHP_SAPI !== 'cli' || getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || !preg_match('~^mysql:(?:host=127\.0\.0\.1;port=13306;|unix_socket=/[^;]+;charset=utf8mb4;)dbname=shan_admin_v2_test(?:;charset=utf8mb4)?$~D', (string) getenv('ADMIN_V2_DSN'))) {
    throw new RuntimeException('Only use a local isolated V2 test database with explicit opt-in.');
}
foreach (['Database','Audit','Rbac','HttpException','BookAccess','Insights','ReaderPulse'] as $class) {
    require_once dirname(__DIR__) . '/src/' . $class . '.php';
}
$db = Database::connect();
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'shan_admin_v2_test') {
    throw new RuntimeException('Unexpected schema.');
}
// All writes are connection-local; no persistent user, book or analytics records are touched.
foreach (['pulse_live','pulse_views','pulse_titles','pulse_hours','pulse_rollup','roles','user_roles','role_permissions','role_scopes'] as $table) {
    $create = $db->query("SHOW CREATE TABLE ay_v2_$table")->fetchColumn(1);
    $create = preg_replace('/,\n\s*CONSTRAINT [^\n]*(?:\n\s*CONSTRAINT [^\n]*)*/', '', $create);
    $db->exec(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $create));
}
$db->exec("INSERT INTO ay_v2_roles(id,code,name,data_scope,created_at,updated_at) VALUES
    (1,'super_admin','test','all',NOW(),NOW()),(2,'operator','test','assigned',NOW(),NOW()),(3,'private','test','assigned',NOW(),NOW())");
$db->exec('INSERT INTO ay_v2_user_roles VALUES (1,1,NOW()), (2,2,NOW()),(2,3,NOW())');
$db->exec("INSERT INTO ay_v2_role_permissions VALUES(2,'dashboard.read',NOW()),(2,'books.read',NOW()),
    (2,'chapters.read',NOW()),(3,'analytics.books.read',NOW())");
$db->exec("INSERT INTO ay_v2_role_scopes VALUES(2,'books','41',NOW()),(3,'books','42',NOW())");
$db->exec("CREATE TEMPORARY TABLE ay_content (id INT PRIMARY KEY, title VARCHAR(32), uid INT, status INT, mcode INT,author VARCHAR(50) DEFAULT 'test')");
$db->exec('CREATE TEMPORARY TABLE ay_article (id INT,status INT,first_published_at DATETIME)');
$db->exec('CREATE TEMPORARY TABLE ay_club_report (status VARCHAR(30))');
$db->exec("INSERT INTO ay_club_report VALUES('open'),('resolved')");
$db->exec('CREATE TEMPORARY TABLE ay_member_stow (id INT,uid INT,create_time DATETIME)');
$db->exec('CREATE TEMPORARY TABLE ay_member_buy (id INT,lx INT,create_time DATETIME)');
$db->exec("INSERT INTO ay_content (id,title,uid,status,mcode) VALUES(41,'春江',9,1,18),(42,'长夜',8,2,18),(43,'单页',9,2,1)");
$db->exec('CREATE TEMPORARY TABLE ay_member(register_time DATETIME,last_login_time VARCHAR(11))');
$db->exec("INSERT INTO ay_member VALUES('2026-01-02','2026-01-03'),('2026-01-03','2026-01-03'),('2026-01-01','2026-01-02')");
$db->exec('CREATE TEMPORARY TABLE ay_tj(id INT,last_time DATE, all_ip INT,all_pv INT,today_ip INT,today_pv INT,yesterday_ip INT,yesterday_pv INT)');
$db->exec("INSERT INTO ay_tj VALUES(1,'2026-01-02',120,300,3,4,5,12)");
$db->exec("INSERT INTO ay_article VALUES(41,1,'2026-01-02 23:59:59'),(41,1,'2026-01-03 00:00:00'),(42,2,NULL),(42,3,NULL)");
$db->exec("INSERT INTO ay_member_stow VALUES(41,2,'2026-01-03'),(41,2,'2026-01-03'),(42,3,'2026-01-02')");
$db->exec("INSERT INTO ay_member_buy VALUES(41,1,'2026-01-03'),(41,2,'2026-01-03'),(42,1,'2026-01-02')");
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
};
$now = strtotime('2026-01-03 00:00:00+08:00');
$svc = new Insights($db, $db, new Rbac($db, new Audit($db)));
$root = ['id'=>1];
$today = ['days'=>'1'];
$a = $svc->overview($root, $today, $now);
$check(!$a['warnings'] && $a['activity'] === null && $a['coverage']['first'] === null && $a['pendingReports'] === 1, 'missing != zero and report queue');
$check($a['publications'] === 1 && $a['pendingBooks'] === 1 && $a['pendingChapters'] === 1, 'Beijing first publication and queues');
$check($a['rankings']['orders'][0]['value'] === 1 && $a['rankings']['favorites'][0]['value'] === 1, 'gold orders and distinct favorites');
$pulse = new ReaderPulse($db, bin2hex(random_bytes(32)));
$view = static fn() => bin2hex(random_bytes(16));
$pc = ['member'=>1234567,'guest'=>'','surface'=>'pc','issued'=>$now-60,'book'=>41,'chapter'=>3];
$wap = ['surface'=>'wap'] + $pc;
$a1 = $view();
$a2 = $view();
$check($pulse->record($pc, $a1, 1, 30, $now-15), 'first open');
$check($pulse->record($wap, $a2, 1, 0, $now-14), 'independent second tab');
$check(!$pulse->record($pc, $a1, 1, 0, $now+1), 'duplicate packet');
$check(!$pulse->record($pc, $a1, 2, 31, $now+15), 'credit cap');
$check($pulse->record($pc, $a1, 2, 30, $now+15) && $pulse->record($wap, $a2, 2, 30, $now+16), 'overlapping time');
$check(!$pulse->record($wap, $a2, 3, 1, $now+17), 'burst');
$check($pulse->record($pc, $a1, 3, 30, $now+95), 'long disconnected interval carries zero');
$check(!$pulse->record($pc, $a1, 4, 30, $now+14500), 'expired proof');
$check($pulse->record(['chapter'=>0] + $pc, $view(), 1, 0, $now+95), 'book detail');
$a = $svc->overview($root, $today, $now+95);
$check($a['activity']['members']['average'] === 16 && $a['activity']['members']['online'] === 1, 'distinct actor and midnight split');
$check($a['trend'][0]['reads'] === 1 && $a['trend'][0]['bookOpens'] === 1, 'one effective read and one book open');
$check($a['readerBoard']['members'] === [] && $a['activity']['members']['longest'] === null, 'small group hidden');
$a = $svc->overview($root, [], $now+95);
$check($a['rankings']['chapters'][0]['value'] === 1 && $a['rankings']['duration'][0]['value'] === 31, 'refresh merged and no overlapping seconds');
$check($a['publications'] === 2 && count($a['trend']) === 7, 'week across calendar year');
foreach ([true,false] as $guest) {
    for ($i = 1; $i <= 5; ++$i) {
        $proof = $view();
        $ctx = ['member'=>$guest ? 0 : 2345600 + $i,'guest'=>$view(),'book'=>42] + $wap;
        $check($pulse->record($ctx, $proof, 1, 0, $now+5) && $pulse->record($ctx, $proof, 2, 30, $now+35), 'valid sessions');
    }
}
$a = $svc->overview($root, ['days'=>'30'], $now+100);
$check($a['activity']['guests']['daily'] === 5 && $a['activity']['members']['weekly'] === 6
    && $a['activity']['members']['monthly'] === 6 && $a['activity']['members']['online'] === 6, 'daily, weekly and monthly unique subjects');
$check($a['readerBoard']['members'][0]['hint'] === '4567' && $a['readerBoard']['guests'][0]['hint'] === ''
    && !str_contains(json_encode($a), '1234567') && !str_contains(json_encode($a), 'subject_key'), 'minimal leaderboard identity');
$check($a['rankings']['readers'][0]['id'] === '42' && $a['rankings']['readers'][0]['value'] === 10, 'distinct book readers');
$a = $svc->overview($root, ['surface'=>'pc'], $now+500);
$check($a['activity']['guests']['weekly'] === 0 && $a['coverage']['stale'] && $a['activity']['members']['online'] === 0, 'surface filter and offline');
putenv('SH_PULSE_WARM=1');
$svc->summarize('all','1',$now+95);
putenv('ADMIN_V2_PULSE_ROLLUP=1');
$a = $svc->overview(['id'=>2], $today, $now+95);
$check(!$a['warnings'] && $a['activity'] === null && $a['readerBoard'] === null && $a['pendingBooks'] === 0
    && $a['pendingChapters'] === 0 && $a['rankings']['orders'] === [] && !isset($a['rankings']['readers']), 'non-overlapping read and analytics scopes');
$db->exec("INSERT INTO ay_v2_role_permissions VALUES (2,'analytics.site.read',NOW())");
$a = $svc->overview(['id'=>2], $today, $now+96);
$check(isset($a['summaryAt']) && $a['activity']['members']['longest']===null && $a['readerBoard']===null
    && $a['activity']['members']['online']===6 && $a['publications']===1,'cache cannot grant private readers or unassigned books');
$check(!isset($svc->overview($root,$today,$now+216)['summaryAt']), 'stale rollup skipped');
$stats=$svc->legacyCounters($root,$now+95);
$check($stats['members']===['total'=>3,'today'=>1,'yesterday'=>1,'logged'=>2,'newcomers'=>1] && $stats['traffic']['today_pv']===4, 'legacy counters');
$single=$svc->book($root,41,['days'=>'7'],$now+95);
$check($single['activity']['readers']===1 && $single['activity']['duration']===31 && $single['favorites']===1
    && $single['orders']===1 && $single['publications']===2 && count($single['trend'])===7,'book activity and old counters');
foreach ([[403,fn()=>$svc->legacyCounters(['id'=>2])],[404,fn()=>$svc->book(['id'=>2],41,[])],[404,fn()=>$svc->book($root,43,[])]] as [$code,$action]) {
    try { $action(); throw new RuntimeException('Unexpected access'); } catch (HttpException $e) { $check($e->status===$code,'scope blocked'); }
}
try {
    $svc->overview($root, ['surface'=>'other']);
    throw new RuntimeException('Unexpected surface accepted.');
} catch (HttpException $e) {
    $check($e->status === 422, 'surface validation');
}
echo "PASS reader insights: calendar, consent-independent ingestion, concurrency windows, replay, coverage, scoped rankings and privacy.\n";
