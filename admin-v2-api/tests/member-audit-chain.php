<?php
declare(strict_types=1);

use Shan\AdminV2\Archive;

require dirname(__DIR__) . '/src/Archive.php';

function memberAuditChainCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function memberAuditChainAssertTimestampAfterLock(string $path): void
{
    $source = file_get_contents($path);
    memberAuditChainCheck(is_string($source), 'Could not read the audit helper source.');
    $lock = strpos($source, 'SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE');
    $timestamp = strpos(
        $source,
        '$fields[\'occurred_at\'] = (new DateTime(\'now\', new DateTimeZone(\'UTC\')))->format(\'Y-m-d H:i:s.u\');'
    );
    $canonical = strpos($source, '$canonical = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);');
    memberAuditChainCheck(
        $lock !== false && $timestamp !== false && $canonical !== false && $lock < $timestamp && $timestamp < $canonical,
        'Audit timestamp assignment must follow the chain-head lock and precede hash serialization.'
    );
}

function memberAuditChainChildCode(string $helperPath, string $appendCall): string
{
    $blockedEnvironment = [
        'ADMIN_V2_DSN', 'ADMIN_V2_DB_USER', 'ADMIN_V2_DB_PASSWORD',
        'ADMIN_V2_LEGACY_DSN', 'ADMIN_V2_LEGACY_DB_USER', 'ADMIN_V2_LEGACY_DB_PASSWORD',
        'ADMIN_V2_LEGACY_WRITE_DSN', 'ADMIN_V2_LEGACY_WRITE_DB_USER', 'ADMIN_V2_LEGACY_WRITE_DB_PASSWORD',
        'ADMIN_V2_ARCHIVE_DSN', 'ADMIN_V2_ARCHIVE_DB_USER', 'ADMIN_V2_ARCHIVE_DB_PASSWORD',
        'MYSQL_ROOT_PASSWORD',
    ];
    $code = 'foreach (' . var_export($blockedEnvironment, true) . ' as $name) {'
        . 'if (getenv($name) !== false) { fwrite(STDERR, "unexpected inherited database environment"); exit(91); }}';
    $code .= '$_SERVER["REMOTE_ADDR"] = "127.0.0.1";';
    $code .= 'require_once ' . var_export($helperPath, true) . ';';
    $code .= 'fwrite(STDOUT, "READY\\n"); fflush(STDOUT);';
    $code .= $appendCall;
    $code .= 'fwrite(STDOUT, $appendSucceeded === true ? "APPENDED\\n" : "APPEND_FAILED\\n");';
    return $code;
}

function memberAuditChainRunLockedChild(PDO $db, string $code, array $environment): string
{
    memberAuditChainCheck(
        array_keys($environment) === [
            'ADMIN_V2_AUDIT_DSN', 'ADMIN_V2_AUDIT_DB_USER', 'ADMIN_V2_AUDIT_DB_PASSWORD',
        ],
        'Child environment must contain only isolated audit settings.'
    );

    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $environment
    );
    memberAuditChainCheck(is_resource($process), 'Could not launch the isolated audit writer child.');

    $releaseAt = '';
    try {
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 10);
        $ready = fgets($pipes[1]);
        memberAuditChainCheck($ready === "READY\n", 'Audit writer child did not reach the synchronized READY point.');

        usleep(250000);
        $releaseAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        memberAuditChainCheck($db->inTransaction(), 'Parent must retain the chain-head transaction until release.');
        $db->commit();

        stream_set_timeout($pipes[1], 10);
        stream_set_timeout($pipes[2], 10);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $process = null;
        memberAuditChainCheck(
            is_string($output) && trim($output) === 'APPENDED' && is_string($errors) && $errors === '' && $exitCode === 0,
            'Isolated audit writer child did not append cleanly.'
        );

        return $releaseAt;
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (is_resource($process)) {
            foreach ([0, 1, 2] as $index) {
                if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                    if ($index !== 0) {
                        stream_set_timeout($pipes[$index], 10);
                        stream_get_contents($pipes[$index]);
                    }
                    fclose($pipes[$index]);
                }
            }
            proc_close($process);
        }
    }
}

function memberAuditChainAppendAndVerify(
    PDO $db,
    array $writerEnvironment,
    ReflectionMethod $validEvent,
    string $helperPath,
    string $kind,
    int $memberId,
    int $ucode
): void {
    $action = $kind === 'profile' ? 'member.profile.update' : 'auth.login.succeeded';
    $appendCall = $kind === 'profile'
        ? '$appendSucceeded = sh_member_profile_audit_append('
            . $memberId . ', ' . $ucode . ', "legacy_member_app", "member.profile.update", '
            . '["nickname" => "synthetic-before"], ["nickname" => "synthetic-after"], ["nickname"], []);'
        : '$appendSucceeded = sh_member_auth_audit_append('
            . '"legacy_member_app", "auth.login.succeeded", "success", ' . $memberId . ', ' . $ucode . ');';

    $beforeId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
    $db->beginTransaction();
    try {
        $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        memberAuditChainCheck(is_array($head), 'Isolated audit chain head row is missing.');

        $releaseAt = memberAuditChainRunLockedChild(
            $db,
            memberAuditChainChildCode($helperPath, $appendCall),
            $writerEnvironment
        );
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }

    $query = $db->prepare(
        'SELECT * FROM ay_v2_audit_events
         WHERE id > :before_id AND actor_id = :actor_id AND object_id = :object_id
           AND source = :source AND action = :action
         ORDER BY id ASC'
    );
    $query->execute([
        'before_id' => $beforeId,
        'actor_id' => (string) $ucode,
        'object_id' => (string) $memberId,
        'source' => 'legacy_member_app',
        'action' => $action,
    ]);
    $rows = $query->fetchAll();
    memberAuditChainCheck(count($rows) === 1, 'Each isolated helper call must append exactly one matching event.');

    $row = $rows[0];
    $releaseTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $releaseAt, new DateTimeZone('UTC'));
    $eventTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', (string) $row['occurred_at'], new DateTimeZone('UTC'));
    memberAuditChainCheck($releaseTime instanceof DateTimeImmutable && $eventTime instanceof DateTimeImmutable, 'Audit timestamps must parse at microsecond precision.');
    memberAuditChainCheck($eventTime >= $releaseTime, 'Audit event timestamp must not precede release of the chain-head lock.');
    memberAuditChainCheck((string) $row['actor_type'] === 'member' && (string) $row['actor_id'] === (string) $ucode, 'Audit actor snapshot must match the synthetic member identity.');
    memberAuditChainCheck($validEvent->invoke(new Archive($db), $row) === true, 'Actual legacy helper DB row must pass Archive event-hash validation.');
}

function memberAuditChainAppendPaymentAndVerify(
    PDO $db,
    array $writerEnvironment,
    ReflectionMethod $validEvent,
    string $helperPath,
    string $kind,
    int $ucode,
    int $objectId,
    int $chapterId = 0
): void {
    if ($kind === 'order') {
        $source = 'legacy_payment_provider';
        $action = 'payment.order.paid';
        $actorType = 'system';
        $actorId = 'payment_settlement';
        $actorLabel = '支付结算服务';
        $actorRoles = '["system"]';
        $objectType = 'payment_order';
        $detail = ['member_ucode' => $ucode, 'amount_changed' => true];
        $before = ['payment_status' => 'unpaid'];
        $after = ['payment_status' => 'paid'];
        $appendCall = '$appendSucceeded = sh_member_payment_audit_record_order_paid(' . $ucode . ', ' . $objectId . ');';
    } elseif ($kind === 'content') {
        $source = 'legacy_member_app';
        $action = 'member.content.purchase.succeeded';
        $actorType = 'member';
        $actorId = (string) $ucode;
        $actorLabel = '会员#' . $ucode;
        $actorRoles = '["member"]';
        $objectType = 'content';
        $detail = ['chapter_id' => $chapterId, 'currency' => 'coins', 'amount_changed' => true];
        $before = ['purchase_status' => 'not_purchased'];
        $after = ['purchase_status' => 'purchased'];
        $appendCall = '$appendSucceeded = sh_member_payment_audit_record_content_purchase('
            . '"legacy_member_app", ' . $ucode . ', ' . $objectId . ', ' . $chapterId . ', "coins");';
    } else {
        throw new RuntimeException('Unknown payment audit fixture kind.');
    }

    $beforeId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
    $db->beginTransaction();
    try {
        $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        memberAuditChainCheck(is_array($head), 'Payment fixture audit chain head row is missing.');
        $releaseAt = memberAuditChainRunLockedChild(
            $db,
            memberAuditChainChildCode($helperPath, $appendCall),
            $writerEnvironment
        );
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }

    $query = $db->prepare(
        'SELECT * FROM ay_v2_audit_events
         WHERE id > :before_id AND actor_type = :actor_type AND actor_id = :actor_id
           AND object_type = :object_type AND object_id = :object_id
           AND source = :source AND action = :action
         ORDER BY id ASC'
    );
    $query->execute([
        'before_id' => $beforeId,
        'actor_type' => $actorType,
        'actor_id' => $actorId,
        'object_type' => $objectType,
        'object_id' => (string) $objectId,
        'source' => $source,
        'action' => $action,
    ]);
    $rows = $query->fetchAll();
    memberAuditChainCheck(count($rows) === 1, 'Each payment helper call must append exactly one matching event.');

    $row = $rows[0];
    $releaseTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $releaseAt, new DateTimeZone('UTC'));
    $eventTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', (string) $row['occurred_at'], new DateTimeZone('UTC'));
    memberAuditChainCheck($releaseTime instanceof DateTimeImmutable && $eventTime instanceof DateTimeImmutable, 'Payment audit timestamp must parse at microsecond precision.');
    memberAuditChainCheck($eventTime >= $releaseTime, 'Payment audit timestamp must follow the chain-head lock release.');
    memberAuditChainCheck((string) $row['actor_type'] === $actorType && (string) $row['actor_id'] === $actorId, 'Payment audit actor snapshot must match its event source.');
    memberAuditChainCheck((string) $row['actor_label'] === $actorLabel && (string) $row['actor_roles'] === $actorRoles, 'Payment audit actor label and roles must match the fixed allowlist.');
    memberAuditChainCheck((string) $row['ip_address'] === '127.0.0.1' && (string) $row['user_agent'] === '', 'Payment audit stores only the validated direct peer IP.');

    $actualDetail = json_decode((string) $row['detail_json'], true, 32, JSON_THROW_ON_ERROR);
    $actualBefore = json_decode((string) $row['before_json'], true, 32, JSON_THROW_ON_ERROR);
    $actualAfter = json_decode((string) $row['after_json'], true, 32, JSON_THROW_ON_ERROR);
    memberAuditChainCheck($actualDetail === $detail && $actualBefore === $before && $actualAfter === $after, 'Payment event detail and state snapshots must match fixed safe values.');
    memberAuditChainCheck(!array_key_exists('amount', $actualDetail) && !array_key_exists('trade_no', $actualDetail) && !array_key_exists('ding', $actualDetail), 'Payment audit detail must omit exact amount and gateway identifiers.');
    memberAuditChainCheck($validEvent->invoke(new Archive($db), $row) === true, 'Actual payment helper DB row must pass Archive event-hash validation.');
}

function memberAuditChainVerifyScheduledPublication(PDO $db, array $writerEnvironment, ReflectionMethod $validEvent): void
{
    $start = random_int(2300000001, 2999999999);
    $ids = [$start, $start + 1];
    $beforeId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
    $appendCall = '$_SERVER["HTTP_USER_AGENT"] = "synthetic-private-ua";'
        . '$_SERVER["HTTP_X_REQUEST_ID"] = str_repeat("a", 32);'
        . 'sh_chapter_audit_publications(' . var_export($ids, true) . ', true); $appendSucceeded = true;';
    $helper = dirname(__DIR__, 2) . '/include/chapter-publish-audit.php';
    $db->beginTransaction();
    try {
        $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        memberAuditChainCheck(is_array($head), 'Publication fixture audit chain head row is missing.');
        $releaseAt = memberAuditChainRunLockedChild(
            $db, memberAuditChainChildCode($helper, $appendCall), $writerEnvironment
        );
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    $query = $db->prepare("SELECT * FROM ay_v2_audit_events WHERE id > :before_id AND action='chapter.scheduled_published'
                            AND object_id IN (:first_id, :second_id) ORDER BY id");
    $query->execute(['before_id' => $beforeId, 'first_id' => (string) $ids[0], 'second_id' => (string) $ids[1]]);
    $rows = $query->fetchAll();
    memberAuditChainCheck(array_map('strval', array_column($rows, 'object_id')) === array_map('strval', $ids),
        'Publication batch must persist exactly the selected chapters in order.');
    foreach ($rows as $row) {
        memberAuditChainCheck($row['actor_type'] === 'system' && $row['actor_id'] === 'scheduled_chapter_publisher'
            && $row['actor_roles'] === '["system"]' && $row['source'] === 'system' && $row['object_type'] === 'chapter'
            && $row['result'] === 'success', 'Publication audit must have the system job identity.');
        memberAuditChainCheck($row['occurred_at'] >= $releaseAt && $row['book_id'] === '' && $row['author_id'] === ''
            && $row['before_json'] === '{"status":3}' && $row['after_json'] === '{"status":1}'
            && $row['ip_address'] === '' && $row['user_agent'] === '' && $row['request_id'] !== str_repeat('a', 32),
            'Publication audit must use safe committed status without copying the triggering request identity.');
        memberAuditChainCheck($validEvent->invoke(new Archive($db), $row) === true, 'Actual publication audit row must pass archive hash validation.');
    }
    memberAuditChainCheck($rows[1]['previous_hash'] === $rows[0]['event_hash'], 'Publication batch must preserve the audit hash link.');
}

function memberAuditChainVerifyMonthlyRoyalty(PDO $db, array $writerEnvironment, ReflectionMethod $validEvent): void
{
    $period = sprintf('%04d-%02d', random_int(8000, 9999), random_int(1, 12));
    $beforeId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
    $appendCall = '$_SERVER["HTTP_USER_AGENT"] = "synthetic-private-ua";'
        . '$_SERVER["HTTP_X_REQUEST_ID"] = str_repeat("b", 32);'
        . 'gf_monthly_job_audit(' . var_export($period, true) . ', 7, null);'
        . 'try { gf_monthly_run_job(null, ' . var_export($period, true) . ', 0); }'
        . 'catch (InvalidArgumentException $expected) { $appendSucceeded = true; }';
    $helper = dirname(__DIR__, 2) . '/include/gf/monthly-job.php';
    $db->beginTransaction();
    try {
        $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        memberAuditChainCheck(is_array($head), 'Monthly royalty audit chain head is missing.');
        $releaseAt = memberAuditChainRunLockedChild(
            $db, memberAuditChainChildCode($helper, $appendCall), $writerEnvironment
        );
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    $query = $db->prepare("SELECT * FROM ay_v2_audit_events WHERE id > :before_id AND object_id = :period
                           AND actor_id = 'scheduled_monthly_royalty' ORDER BY id");
    $query->execute(['before_id' => $beforeId, 'period' => $period]);
    $rows = $query->fetchAll();
    memberAuditChainCheck(array_column($rows, 'action') === ['royalty.monthly.job_completed', 'royalty.monthly.job_failed']
        && array_column($rows, 'result') === ['success', 'failed'], 'Monthly royalty outcome actions must remain distinct.');
    foreach ($rows as $index => $row) {
        $detail = $index === 0 ? ['processed_stat_rows' => 7] : ['write_state' => 'unconfirmed'];
        memberAuditChainCheck($row['actor_type'] === 'system' && $row['actor_roles'] === '["system"]'
            && $row['source'] === 'system' && $row['object_type'] === 'royalty_month' && $row['occurred_at'] >= $releaseAt,
            'Monthly royalty event must use the system identity and a timestamp after the chain lock.');
        memberAuditChainCheck($row['ip_address'] === '' && $row['user_agent'] === '' && $row['request_id'] !== str_repeat('b', 32)
            && $row['book_id'] === '' && $row['author_id'] === '' && $row['before_json'] === 'null' && $row['after_json'] === 'null'
            && json_decode($row['detail_json'], true, 16, JSON_THROW_ON_ERROR) === $detail,
            'Monthly royalty audit must omit money, associated identities, exceptions and request metadata.');
        memberAuditChainCheck($validEvent->invoke(new Archive($db), $row) === true,
            'Actual monthly royalty event must pass archive hash validation.');
    }
}

function memberAuditChainVerifyLegacyAdminAuth(PDO $db, array $writerEnvironment, ReflectionMethod $validEvent): void
{
    $admin = (string) random_int(3000000001, 3999999999);
    $beforeId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM ay_v2_audit_events')->fetchColumn();
    $appendCall = '$_SERVER["HTTP_USER_AGENT"]="synthetic-private-agent";'
        . '$_SERVER["HTTP_X_REQUEST_ID"]=str_repeat("c",32);'
        . '$_SERVER["HTTP_X_FORWARDED_FOR"]="203.0.113.17";'
        . '$id=' . var_export($admin, true) . ';'
        . '$appendSucceeded=sh_legacy_admin_auth_audit_append("auth.login.succeeded","success",$id,["fixture_editor","fixture_editor",["invalid"],"invalid role"]);'
        . '$appendSucceeded=sh_legacy_admin_auth_audit_append("auth.login.denied","denied",null,[],"locked") && $appendSucceeded;'
        . '$appendSucceeded=sh_legacy_admin_auth_audit_append("auth.logout.succeeded","success",$id,["fixture_editor"]) && $appendSucceeded;';
    $helper = dirname(__DIR__, 2) . '/include/member/include/admin-auth-audit.fun.php';
    $db->beginTransaction();
    try {
        $head = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
        memberAuditChainCheck(is_array($head), 'Legacy admin audit chain head is missing.');
        $release = memberAuditChainRunLockedChild($db, memberAuditChainChildCode($helper, $appendCall), $writerEnvironment);
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    $query = $db->prepare("SELECT * FROM ay_v2_audit_events WHERE id > :before_id AND source='legacy_admin'
        AND (actor_id=:actor OR (actor_type='anonymous' AND action='auth.login.denied')) ORDER BY id");
    $query->execute(['before_id' => $beforeId, 'actor' => $admin]);
    $rows = $query->fetchAll();
    memberAuditChainCheck(array_column($rows, 'action') === ['auth.login.succeeded', 'auth.login.denied', 'auth.logout.succeeded'],
        'Three legacy authentication actions append independently.');
    foreach ($rows as $index => $row) {
        $known = $index !== 1;
        memberAuditChainCheck($row['occurred_at'] >= $release && $row['actor_type'] === ($known ? 'admin' : 'anonymous')
            && $row['actor_id'] === ($known ? $admin : '') && $row['object_id'] === ($known ? $admin : '')
            && $row['object_type'] === ($known ? 'legacy_admin_account' : '')
            && $row['actor_roles'] === ($known ? '["fixture_editor"]' : '[]')
            && $row['result'] === ($known ? 'success' : 'denied')
            && $row['detail_json'] === ($known ? '[]' : '{"reason":"locked"}'), 'Persist only the safe authenticated or anonymous snapshot.');
        memberAuditChainCheck($row['ip_address'] === '127.0.0.1' && $row['user_agent'] === '' && $row['request_id'] !== str_repeat('c', 32),
            'Legacy authentication stores only the direct peer, not request headers.');
        memberAuditChainCheck($validEvent->invoke(new Archive($db), $row) === true,
            'Legacy admin authentication events must retain archive-compatible hashes.');
    }
}

try {
    $expectedDsn = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
    if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test') {
        throw new RuntimeException('Isolated-test guard is missing.');
    }
    if (getenv('ADMIN_V2_DSN') !== $expectedDsn || getenv('ADMIN_V2_AUDIT_DSN') !== $expectedDsn) {
        throw new RuntimeException('Both DSNs must match the isolated localhost test schema.');
    }

    $adminUser = getenv('ADMIN_V2_DB_USER');
    $adminPassword = getenv('ADMIN_V2_DB_PASSWORD');
    $auditUser = getenv('ADMIN_V2_AUDIT_DB_USER');
    $auditPassword = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
    if (!is_string($adminUser) || $adminUser === '' || !is_string($adminPassword)
        || $auditUser !== 'shan_legacy_audit' || !is_string($auditPassword)) {
        throw new RuntimeException('Isolated database credentials are missing or not least-privileged.');
    }

    $helperDirectory = dirname(__DIR__, 2) . '/include/member/include';
    $profileHelper = $helperDirectory . '/member-profile-audit.fun.php';
    $authHelper = $helperDirectory . '/member-auth-audit.fun.php';
    $paymentHelper = $helperDirectory . '/member-payment-audit.fun.php';
    memberAuditChainAssertTimestampAfterLock($profileHelper);
    memberAuditChainAssertTimestampAfterLock($authHelper);
    memberAuditChainAssertTimestampAfterLock($paymentHelper);

    $db = new PDO($expectedDsn, $adminUser, $adminPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $writerEnvironment = [
        'ADMIN_V2_AUDIT_DSN' => $expectedDsn,
        'ADMIN_V2_AUDIT_DB_USER' => $auditUser,
        'ADMIN_V2_AUDIT_DB_PASSWORD' => $auditPassword,
    ];

    $validEvent = new ReflectionMethod(Archive::class, 'validEvent');
    $validEvent->setAccessible(true);
    $memberId = random_int(1000000000, 1500000000);
    $ucode = random_int(1500000001, 2000000000);
    $paymentOrderId = random_int(2000000001, 2100000000);
    $bookId = random_int(2100000001, 2200000000);
    $chapterId = random_int(2200000001, 2300000000);

    memberAuditChainAppendAndVerify($db, $writerEnvironment, $validEvent, $profileHelper, 'profile', $memberId, $ucode);
    memberAuditChainAppendAndVerify($db, $writerEnvironment, $validEvent, $authHelper, 'auth', $memberId, $ucode);
    memberAuditChainAppendPaymentAndVerify($db, $writerEnvironment, $validEvent, $paymentHelper, 'order', $ucode, $paymentOrderId);
    memberAuditChainAppendPaymentAndVerify($db, $writerEnvironment, $validEvent, $paymentHelper, 'content', $ucode, $bookId, $chapterId);
    memberAuditChainVerifyScheduledPublication($db, $writerEnvironment, $validEvent);
    memberAuditChainVerifyMonthlyRoyalty($db, $writerEnvironment, $validEvent);
    memberAuditChainVerifyLegacyAdminAuth($db, $writerEnvironment, $validEvent);

    fwrite(STDOUT, "PASS legacy audit chain, admin authentication privacy, lock timestamps and Archive hashes\n");
} catch (Throwable $error) {
    fwrite(STDERR, "ERROR member audit chain integration failed\n");
    exit(1);
}
