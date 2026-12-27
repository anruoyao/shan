<?php
declare(strict_types=1);

use Shan\AdminV2\{Insights, ReaderPulse};

// A reproducible, serial warm-cache baseline, not a load test of production.
require __DIR__.'/isolated-console.php';
temporaryFixture($db,'ay_v2_pulse_live','ay_v2_pulse_views','ay_v2_pulse_titles','ay_v2_pulse_hours','ay_v2_pulse_rollup');
temporaryFixture($legacy,'ay_content','ay_article','ay_member_stow','ay_member_buy','ay_club_report');
$clock = strtotime('2026-01-30 23:58:30+08:00');
$read = new ReaderPulse($db,bin2hex(random_bytes(32)));
function measure(int $n, Closure $one): array
{
    $timings = [];
    for ($i=0;$i<$n+1;++$i) {
        $start = hrtime(true);
        $one($i);
        if ($i>0) $timings[] = (hrtime(true)-$start)/1e6;
    }
    sort($timings);
    return ['n'=>$n,'p50_ms'=>round($timings[(int)ceil($n/2)-1],2),'p95_ms'=>round($timings[(int)ceil($n*.95)-1],2)];
}
$nonce = bin2hex(random_bytes(16));
$cost = measure(150,static function (int $i) use ($read,$clock,$nonce) {
    checkConsole($read->record(['surface'=>'pc','issued'=>$clock-5000,'book'=>1,'chapter'=>2,'guest'=>'','member'=>45],
        $nonce,$i+1,$i ? 30 : 0,$clock-5000+$i*30),'heartbeat');
});
echo 'Heartbeat (preconnected) ', json_encode($cost),"\n";
$legacy->beginTransaction();
for ($i=1;$i<=922;++$i) fixtureRow($legacy,'ay_content',['id'=>$i,'title'=>'合成-'.$i,'mcode'=>18,'status'=>1]);
$legacy->commit();
$legacy->exec("INSERT INTO ay_article(id,xid,xtitle,content,status,updated_at,first_published_at)
    WITH RECURSIVE i AS (SELECT 1 n UNION ALL SELECT n+1 FROM i WHERE n<922), j AS (SELECT 1 n UNION ALL SELECT n+1 FROM j WHERE n<37)
    SELECT i.n,1000*j.n+i.n,'test','',1,'2026-01-01', DATE_ADD('2026-01-01',INTERVAL (j.n%30) DAY) FROM i JOIN j");
$db->exec("INSERT INTO ay_v2_pulse_hours(bucket,surface,subject_key,member_hint,book_id,last_seen,visits,book_opens,chapter_opens,effective_reads,seconds_read,engaged)
    WITH RECURSIVE i AS (SELECT 0 n UNION ALL SELECT n+1 FROM i WHERE n<399), j AS (SELECT 0 n UNION ALL SELECT n+1 FROM j WHERE n<299),
    numbers AS (SELECT i.n+400*j.n AS n FROM i JOIN j)
    SELECT DATE_ADD('2026-01-01', INTERVAL FLOOR(n*720/120000) HOUR),IF(n%2,'pc','wap'), UNHEX(SHA2(n%25001,256)), IF((n%25001)%3,'','2301'),
        1+(n%922),$clock-3600*(719-FLOOR(n*720/120000)),1,1,1,IF(n%3,1,0),IF(n%3,120,0),IF(n%3,1,0) FROM numbers");
echo 'Hours ', $db->query('SELECT COUNT(*) FROM ay_v2_pulse_hours')->fetchColumn(),', chapters ', $legacy->query('SELECT COUNT(*) FROM ay_article')->fetchColumn(),"\n";
$service = new Insights($db,$legacy,$rbac);
foreach (['1','7','30'] as $days) {
    $report = static function () use ($service,$super,$days,$clock) {
        $data = $service->overview($super,['days'=>$days],$clock);
        checkConsole(!$data['warnings'] && $data['activity']['guests']['monthly']+$data['activity']['members']['monthly']===25002
            && count($data['rankings']['readers'])===10 && $data['publications']>0,'complete report');
        return $data;
    };
    putenv('ADMIN_V2_PULSE_ROLLUP=0');
    $immediate=$report();
    putenv('SH_PULSE_WARM=1');
    $service->summarize('all',$days,$clock);
    $service->summarize('all',$days,$clock);
    putenv('ADMIN_V2_PULSE_ROLLUP=1');
    $summarized=$report();
    checkConsole(isset($summarized['summaryAt']),'summary selected');
    unset($summarized['summaryAt']);
    checkConsole($immediate==$summarized,'summary agrees with live');
    echo $days,' day(s) summarized ',json_encode(measure(20,$report)),"\n";
    putenv('ADMIN_V2_PULSE_ROLLUP=0');
    echo $days,' day(s) uncached ',json_encode(measure(20,$report)),"\n";
}
