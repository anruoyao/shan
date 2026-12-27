<?php
declare(strict_types=1);

use Shan\AdminV2\Database;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply' || getenv('SH_PULSE_PRUNE') !== '1') {
    exit(1);
}
require_once dirname(__DIR__) . '/src/Database.php';
// Dedicated scheduled-job account, not the Web writer. Run daily after Beijing midnight.
$db = Database::connect();
foreach (['views','titles','live','hours','rollup'] as $table) {
    $where = $table === 'hours' ? 'bucket < DATE(UTC_TIMESTAMP()+INTERVAL 8 HOUR)-INTERVAL 29 DAY'
        : 'last_seen < UNIX_TIMESTAMP()-86400';
    if ($table==='rollup') $where='observed_at < UNIX_TIMESTAMP()-300';
    $removed = 0;
    do {
        $n = $db->exec("DELETE FROM ay_v2_pulse_$table WHERE $where LIMIT 2000");
        $removed += $n;
    } while ($n === 2000 && $removed < 1000000);
    echo "$table: $removed\n";
}
