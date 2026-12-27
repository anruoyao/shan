<?php
declare(strict_types=1);

use Shan\AdminV2\{Audit, Database, Insights, Rbac};

if (PHP_SAPI!=='cli' || ($argv[1] ?? '')!=='--apply' || getenv('SH_PULSE_WARM')!=='1') exit(1);
foreach (['Database','Audit','Rbac','Insights'] as $name) require_once dirname(__DIR__).'/src/'.$name.'.php';
// Dedicated job: SELECT hours; SELECT,INSERT,UPDATE rollup. No login or legacy grants needed.
$pdo=Database::connect();
$lock='reader-pulse:'.substr(hash('sha256',$pdo->query('SELECT DATABASE()')->fetchColumn()),0,32);
if (!(int)$pdo->query("SELECT GET_LOCK('$lock',0)")->fetchColumn()) exit(0);
try {
    $insights=new Insights($pdo,null,new Rbac($pdo,new Audit($pdo)));
    foreach (['all','pc','wap','app'] as $surface) {
        foreach (['7','1','30'] as $days) $insights->summarize($surface,$days,time());
        echo $surface, " ready\n";
    }
} finally {
    $pdo->query("SELECT RELEASE_LOCK('$lock')");
}
