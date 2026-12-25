<?php
declare(strict_types=1);

const AUDIT_PERF_ROWS = 1_000_000;
const AUDIT_PERF_BASE_DSN = 'mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This benchmark is CLI-only.\n");
    exit(2);
}

function auditPerfCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function auditPerfMs(int $start): float
{
    return (hrtime(true) - $start) / 1_000_000;
}

function auditPerfPercentile(array $values, float $percentile): float
{
    sort($values, SORT_NUMERIC);
    $index = max(0, (int) ceil(count($values) * $percentile) - 1);
    return (float) $values[$index];
}

function auditPerfStats(array $values): array
{
    return [
        'samples' => count($values),
        'p50_ms' => round(auditPerfPercentile($values, 0.50), 3),
        'p95_ms' => round(auditPerfPercentile($values, 0.95), 3),
        'max_ms' => round(max($values), 3),
    ];
}

function auditPerfRunCase(string $name, callable $sequence): array
{
    for ($warmup = 0; $warmup < 3; ++$warmup) {
        $sequence();
    }

    $samples = [];
    $statementSamples = [];
    $observed = [];
    $targetSamples = 30;
    for ($index = 0; $index < $targetSamples; ++$index) {
        $measurement = $sequence();
        $samples[] = (float) $measurement['sequence_ms'];
        $observed = $measurement['observed'] ?? $observed;
        foreach ($measurement['statements_ms'] as $statement => $duration) {
            $statementSamples[$statement][] = (float) $duration;
        }
    }
    if (auditPerfPercentile($samples, 0.95) < 25.0) {
        for ($index = 30; $index < 100; ++$index) {
            $measurement = $sequence();
            $samples[] = (float) $measurement['sequence_ms'];
            $observed = $measurement['observed'] ?? $observed;
            foreach ($measurement['statements_ms'] as $statement => $duration) {
                $statementSamples[$statement][] = (float) $duration;
            }
        }
    }

    $statements = [];
    foreach ($statementSamples as $statementName => $durations) {
        $statements[$statementName] = auditPerfStats($durations);
    }
    return [
        'name' => $name,
        'warmup_runs' => 3,
        'sequence' => auditPerfStats($samples),
        'statements' => $statements,
        'observed' => $observed,
    ];
}

function auditPerfBind(PDOStatement $statement, array $params): void
{
    foreach ($params as $name => $value) {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
}

function auditPerfBindAndExecute(PDOStatement $statement, array $params): void
{
    auditPerfBind($statement, $params);
    $statement->execute();
}

function auditPerfExplain(PDO $db, string $sql, array $params): array
{
    $statement = $db->prepare('EXPLAIN ' . $sql);
    auditPerfBindAndExecute($statement, $params);
    $plans = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $plans[] = [
            'table' => $row['table'] ?? null,
            'type' => $row['type'] ?? null,
            'possible_keys' => $row['possible_keys'] ?? null,
            'key' => $row['key'] ?? null,
            'rows' => isset($row['rows']) ? (int) $row['rows'] : null,
            'filtered' => isset($row['filtered']) ? (float) $row['filtered'] : null,
            'extra' => $row['Extra'] ?? null,
        ];
    }
    return $plans;
}

function auditPerfGenericSequence(
    PDO $db,
    string $where,
    array $params,
    ?string $pageWhere = null,
    ?array $pageParams = null
): callable {
    $pageWhere = $pageWhere ?? $where;
    $pageParams = $pageParams ?? $params;
    $countSql = 'SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $where;
    $pageSql = 'SELECT id, event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action,
                       object_type, object_id, object_label, author_id, author_label, book_id, book_label,
                       source, result, description, before_json, after_json, detail_json, ip_address, user_agent, request_id
                FROM ay_v2_audit_events WHERE ' . $pageWhere . '
                ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset';

    return static function () use ($db, $countSql, $pageSql, $params, $pageParams): array {
        $sequenceStart = hrtime(true);
        $countStart = hrtime(true);
        $count = $db->prepare($countSql);
        auditPerfBindAndExecute($count, $params);
        $matchingRows = (int) $count->fetchColumn();
        $countMs = auditPerfMs($countStart);

        $pageStart = hrtime(true);
        $query = $db->prepare($pageSql);
        auditPerfBind($query, $pageParams);
        $query->bindValue(':limit', 20, PDO::PARAM_INT);
        $query->bindValue(':offset', 0, PDO::PARAM_INT);
        $query->execute();
        $pageRows = $query->fetchAll(PDO::FETCH_ASSOC);
        $pageMs = auditPerfMs($pageStart);
        return [
            'sequence_ms' => auditPerfMs($sequenceStart),
            'statements_ms' => ['count' => $countMs, 'page' => $pageMs],
            'observed' => ['matching_rows' => $matchingRows, 'page_rows' => count($pageRows)],
        ];
    };
}

function auditPerfChannelSequence(PDO $db, string $where, array $params): callable
{
    $aggregateSql = "SELECT DATE(occurred_at) AS day, COUNT(*) AS total,
                            SUM(result = 'success') AS success, SUM(result = 'failed') AS failed
                     FROM ay_v2_audit_events WHERE $where
                     GROUP BY DATE(occurred_at) ORDER BY day ASC";
    $pageSql = "SELECT id, event_id, occurred_at, actor_id, object_id, book_id, result, detail_json, ip_address, request_id
                FROM ay_v2_audit_events WHERE $where
                ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset";

    return static function () use ($db, $aggregateSql, $pageSql, $params): array {
        $sequenceStart = hrtime(true);
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        try {
            $aggregateStart = hrtime(true);
            $aggregate = $db->prepare($aggregateSql);
            auditPerfBindAndExecute($aggregate, $params);
            $dailyRows = $aggregate->fetchAll(PDO::FETCH_ASSOC);
            $matchingRows = 0;
            foreach ($dailyRows as $row) {
                $matchingRows += (int) $row['total'];
            }
            $aggregateMs = auditPerfMs($aggregateStart);

            $pageStart = hrtime(true);
            $query = $db->prepare($pageSql);
            auditPerfBind($query, $params);
            $query->bindValue(':limit', 20, PDO::PARAM_INT);
            $query->bindValue(':offset', 0, PDO::PARAM_INT);
            $query->execute();
            $pageRows = $query->fetchAll(PDO::FETCH_ASSOC);
            $pageMs = auditPerfMs($pageStart);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        return [
            'sequence_ms' => auditPerfMs($sequenceStart),
            'statements_ms' => ['daily_aggregate' => $aggregateMs, 'page' => $pageMs],
            'observed' => ['matching_rows' => $matchingRows, 'days' => count($dailyRows), 'page_rows' => count($pageRows)],
        ];
    };
}

function auditPerfSingleQuerySequence(PDO $db, string $sql): callable
{
    return static function () use ($db, $sql): array {
        $sequenceStart = hrtime(true);
        $queryStart = hrtime(true);
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
        return [
            'sequence_ms' => auditPerfMs($sequenceStart),
            'statements_ms' => ['query' => auditPerfMs($queryStart)],
            'observed' => ['row' => $row],
        ];
    };
}

function auditPerfHardware(PDO $db): array
{
    $server = $db->query(
        'SELECT VERSION() AS version, @@version_compile_machine AS machine,
                @@version_compile_os AS operating_system, @@innodb_buffer_pool_size AS buffer_pool_bytes,
                @@max_allowed_packet AS max_allowed_packet, @@sql_mode AS sql_mode'
    )->fetch(PDO::FETCH_ASSOC);
    $cpuModel = null;
    $cpuCount = null;
    $memoryKb = null;
    if (is_readable('/proc/cpuinfo')) {
        $cpuInfo = file_get_contents('/proc/cpuinfo');
        if (is_string($cpuInfo)) {
            preg_match('/^model name\s*:\s*(.+)$/m', $cpuInfo, $modelMatch);
            $cpuModel = $modelMatch[1] ?? null;
            $cpuCount = preg_match_all('/^processor\s*:/m', $cpuInfo);
        }
    }
    if (is_readable('/proc/meminfo')) {
        $memoryInfo = file_get_contents('/proc/meminfo');
        if (is_string($memoryInfo) && preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $memoryInfo, $memoryMatch)) {
            $memoryKb = (int) $memoryMatch[1];
        }
    }
    return [
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'php_uname' => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
        'php_memory_limit' => ini_get('memory_limit'),
        'pdo_server_version' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
        'mysql' => $server,
        'cpu_model' => $cpuModel,
        'cpu_logical_count' => $cpuCount,
        'memory_total_kb' => $memoryKb,
    ];
}

function auditPerfTableStorage(PDO $db): array
{
    $row = $db->query(
        "SELECT TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events'"
    )->fetch(PDO::FETCH_ASSOC);
    auditPerfCheck(is_array($row), 'Could not read isolated audit table storage statistics.');
    return [
        'estimated_rows' => (int) $row['TABLE_ROWS'],
        'data_bytes' => (int) $row['DATA_LENGTH'],
        'index_bytes' => (int) $row['INDEX_LENGTH'],
    ];
}

function auditPerfColumn(PDO $db, string $column): ?array
{
    $statement = $db->prepare(
        "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, EXTRA, GENERATION_EXPRESSION
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND COLUMN_NAME = :column"
    );
    $statement->execute(['column' => $column]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function auditPerfIndexColumns(PDO $db, string $index): array
{
    $statement = $db->prepare(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND INDEX_NAME = :index
         ORDER BY SEQ_IN_INDEX"
    );
    $statement->execute(['index' => $index]);
    return array_map('strval', array_column($statement->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME'));
}

function auditPerfJsonLiteralSemantics(PDO $db): array
{
    $cases = [
        'exact' => 'success',
        'trailing_space' => 'success ',
        'trailing_two_spaces' => 'success  ',
        'leading_space' => ' success',
        'trailing_tab' => "success\t",
        'uppercase' => 'SUCCESS',
    ];
    $results = [];
    foreach ($cases as $name => $value) {
        $json = json_encode(['response_kind' => $value], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $quoted = $db->quote($json);
        auditPerfCheck(is_string($quoted), 'Could not quote synthetic JSON literal.');
        $raw = "JSON_UNQUOTE(JSON_EXTRACT($quoted, '$.response_kind'))";
        $trimmed = 'RTRIM(' . $raw . ')';
        $generated = "CASE WHEN JSON_VALID($quoted) THEN
                          CASE WHEN CAST($trimmed AS BINARY) IN
                                    (CAST('success' AS BINARY), CAST('empty' AS BINARY), CAST('error' AS BINARY),
                                     CAST('non_json' AS BINARY), CAST('unknown' AS BINARY))
                               THEN CONVERT($trimmed USING ascii) ELSE NULL END
                      ELSE NULL END";
        $row = $db->query(
            "SELECT COLLATION($raw) AS collation_name, ($raw = 'success') AS original_match,
                    ($generated = 'success') AS generated_match"
        )->fetch(PDO::FETCH_ASSOC);
        auditPerfCheck(is_array($row), 'Could not inspect synthetic JSON literal semantics.');
        $expected = in_array($name, ['exact', 'trailing_space', 'trailing_two_spaces'], true) ? 1 : 0;
        auditPerfCheck((int) $row['original_match'] === $expected && (int) $row['generated_match'] === $expected, 'Generated response-kind literal semantics differ: ' . $name);
        $results[$name] = [
            'json_literal' => $json,
            'collation' => (string) $row['collation_name'],
            'original_match' => (int) $row['original_match'],
            'generated_match' => (int) $row['generated_match'],
        ];
    }
    $invalid = $db->query(
        "SELECT CASE WHEN JSON_VALID('not-json') THEN JSON_UNQUOTE(JSON_EXTRACT('not-json', '$.response_kind')) ELSE NULL END"
    )->fetchColumn();
    auditPerfCheck($invalid === null, 'JSON_VALID guard must reject invalid JSON safely.');
    return ['literal_cases' => $results, 'invalid_json_returns_null' => true];
}

function auditPerfRunFinalCases(
    PDO $db,
    string $targetDatabase,
    string $sentinel,
    int $rowCount,
    string $classColumnName,
    string $kindColumnName,
    string $classIndexName,
    string $kindIndexName
): array
{
    $classColumn = auditPerfColumn($db, $classColumnName);
    $kindColumn = auditPerfColumn($db, $kindColumnName);
    $classIndex = auditPerfIndexColumns($db, $classIndexName);
    $kindIndex = auditPerfIndexColumns($db, $kindIndexName);
    auditPerfCheck(is_array($classColumn) && stripos((string) $classColumn['EXTRA'], 'VIRTUAL') !== false, 'Final class generated column is missing or not virtual.');
    auditPerfCheck($classIndex === [$classColumnName, 'occurred_at', 'id', 'result'], 'Final class index column order is invalid.');
    auditPerfCheck(is_array($kindColumn) && stripos((string) $kindColumn['EXTRA'], 'VIRTUAL') !== false, 'Final kind generated column is missing or not virtual.');
    auditPerfCheck((string) $kindColumn['DATA_TYPE'] === 'varchar' && (int) $kindColumn['CHARACTER_MAXIMUM_LENGTH'] === 10, 'Final kind generated column type is invalid.');
    $kindExpression = strtolower((string) $kindColumn['GENERATION_EXPRESSION']);
    foreach (['json_valid', 'rtrim', 'response_kind', 'success', 'empty', 'error', 'non_json', 'unknown'] as $part) {
        auditPerfCheck(str_contains($kindExpression, $part), 'Final kind expression is missing required semantics: ' . $part);
    }
    auditPerfCheck($kindIndex === [$classColumnName, $kindColumnName, 'object_id', 'actor_id', 'occurred_at', 'id', 'result'], 'Final class+kind index column order is invalid.');

    $classCounts = [];
    foreach ($db->query('SELECT ' . $classColumnName . ' AS class_value, COUNT(*) AS total FROM ay_v2_audit_events GROUP BY ' . $classColumnName)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $classCounts[(int) $row['class_value']] = (int) $row['total'];
    }
    ksort($classCounts, SORT_NUMERIC);
    auditPerfCheck(($classCounts[0] ?? 0) + ($classCounts[1] ?? 0) + ($classCounts[2] ?? 0) === $rowCount, 'Generated class distribution does not cover all events.');

    $onlineWindowSql = 'SELECT UTC_TIMESTAMP(6) AS now_at,
                               DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MONTH) AS minimum_at,
                               DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY) AS thirty_days_ago';
    $window = $db->query($onlineWindowSql)->fetch(PDO::FETCH_ASSOC);
    auditPerfCheck(is_array($window), 'Could not fetch shared database-clock audit windows.');
    $from3m = (string) $window['minimum_at'];
    $from30d = (string) $window['thirty_days_ago'];
    $to = (string) $window['now_at'];
    $dateParams = ['from_at' => $from3m, 'to_at' => $to];
    $ordinaryWhere = $classColumnName . ' = 0 AND occurred_at >= :from_at AND occurred_at <= :to_at';
    $genericVariants = [
        'ordinary_time_only' => ['', []],
        'ordinary_actor_time' => [' AND actor_id = :actor', ['actor' => '1042']],
        'ordinary_book_time' => [' AND book_id = :book', ['book' => '20042']],
        'ordinary_actor_book_time' => [' AND actor_id = :actor AND book_id = :book', ['actor' => '1042', 'book' => '20042']],
    ];
    $genericCases = [];
    foreach ($genericVariants as $name => [$extraWhere, $extraParams]) {
        $where = $ordinaryWhere . $extraWhere;
        $params = $dateParams + $extraParams;
        $countSql = 'SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $where;
        $pageSql = 'SELECT id, event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action,
                           object_type, object_id, object_label, author_id, author_label, book_id, book_label,
                           source, result, description, before_json, after_json, detail_json, ip_address, user_agent, request_id
                    FROM ay_v2_audit_events WHERE ' . $where . '
                    ORDER BY occurred_at DESC, id DESC LIMIT 20 OFFSET 0';
        $genericCases[$name] = [
            'runner' => auditPerfGenericSequence($db, $where, $params),
            'count_sql' => $countSql,
            'page_sql' => $pageSql,
            'params' => $params,
        ];
    }

    $superCountWhere = $classColumnName . ' IN (0, 1, 2) AND occurred_at >= :from_at AND occurred_at <= :to_at';
    $superPageWhere = 'occurred_at >= :from_at AND occurred_at <= :to_at';
    $superCase = [
        'runner' => auditPerfGenericSequence($db, $superCountWhere, $dateParams, $superPageWhere, $dateParams),
        'count_sql' => 'SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $superCountWhere,
        'page_sql' => 'SELECT id, event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action,
                              object_type, object_id, object_label, author_id, author_label, book_id, book_label,
                              source, result, description, before_json, after_json, detail_json, ip_address, user_agent, request_id
                       FROM ay_v2_audit_events WHERE ' . $superPageWhere . '
                       ORDER BY occurred_at DESC, id DESC LIMIT 20 OFFSET 0',
        'params' => $dateParams,
    ];

    $markers = "action = 'channel.api.request' AND source = 'channel_api' AND object_type = 'channel_api'";
    $kindParams = ['from_at' => $from3m, 'to_at' => $to, 'kind' => 'success'];
    $resultParams = ['from_at' => $from30d, 'to_at' => $to, 'endpoint' => 'api/book.php', 'channel' => '2', 'result' => 'success'];
    $filteredKindParams = ['from_at' => $from3m, 'to_at' => $to, 'endpoint' => 'api/book.php', 'channel' => '2', 'kind' => 'success'];
    $channelWhere = [
        'channel_all_window_class1' => [
            $classColumnName . ' = 1 AND occurred_at >= :from_at AND occurred_at <= :to_at',
            $dateParams,
        ],
        'channel_kind_only_composite' => [
            $classColumnName . ' = 1 AND ' . $kindColumnName . ' = :kind AND occurred_at >= :from_at AND occurred_at <= :to_at',
            $kindParams,
        ],
        'channel_endpoint_channel_result' => [
            $markers . ' AND ' . $classColumnName . ' = 1 AND occurred_at >= :from_at AND occurred_at <= :to_at
             AND object_id = :endpoint AND actor_id = :channel AND result = :result',
            $resultParams,
        ],
        'channel_endpoint_channel_kind' => [
            $classColumnName . ' = 1 AND ' . $kindColumnName . ' = :kind
             AND occurred_at >= :from_at AND occurred_at <= :to_at
             AND object_id = :endpoint AND actor_id = :channel',
            $filteredKindParams,
        ],
    ];
    $channelCases = [];
    foreach ($channelWhere as $name => [$where, $params]) {
        $summarySql = "SELECT DATE(occurred_at) AS day, COUNT(*) AS total,
                              SUM(result = 'success') AS success, SUM(result = 'failed') AS failed
                       FROM ay_v2_audit_events WHERE $where
                       GROUP BY DATE(occurred_at) ORDER BY day ASC";
        $pageSql = "SELECT id, event_id, occurred_at, actor_id, object_id, book_id, result, detail_json, ip_address, request_id
                    FROM ay_v2_audit_events WHERE $where
                    ORDER BY occurred_at DESC, id DESC LIMIT 20 OFFSET 0";
        $channelCases[$name] = [
            'runner' => auditPerfChannelSequence($db, $where, $params),
            'summary_sql' => $summarySql,
            'page_sql' => $pageSql,
            'params' => $params,
        ];
    }

    $onlineWindow = auditPerfRunCase('online_window_single_select', auditPerfSingleQuerySequence($db, $onlineWindowSql));
    $genericResults = [];
    foreach ($genericCases as $name => $case) {
        $genericResults[$name] = [
            'result' => auditPerfRunCase($name, $case['runner']),
            'sql' => ['count' => $case['count_sql'], 'page' => $case['page_sql']],
            'explain' => [
                'count' => auditPerfExplain($db, $case['count_sql'], $case['params']),
                'page' => auditPerfExplain($db, $case['page_sql'], $case['params']),
            ],
        ];
    }
    $superResult = [
        'result' => auditPerfRunCase('super_admin_full_count_time_page', $superCase['runner']),
        'sql' => ['count' => $superCase['count_sql'], 'page' => $superCase['page_sql']],
        'explain' => [
            'count' => auditPerfExplain($db, $superCase['count_sql'], $superCase['params']),
            'page' => auditPerfExplain($db, $superCase['page_sql'], $superCase['params']),
        ],
    ];
    $channelResults = [];
    foreach ($channelCases as $name => $case) {
        $channelResults[$name] = [
            'result' => auditPerfRunCase($name, $case['runner']),
            'sql' => ['daily_aggregate' => $case['summary_sql'], 'page' => $case['page_sql']],
            'explain' => [
                'daily_aggregate' => auditPerfExplain($db, $case['summary_sql'], $case['params']),
                'page' => auditPerfExplain($db, $case['page_sql'], $case['params']),
            ],
        ];
    }

    $ordinaryOriginalWhere = "occurred_at >= :from_at AND occurred_at <= :to_at
                              AND action <> 'channel.api.request' AND source <> 'channel_api' AND object_type <> 'channel_api'";
    $ordinaryOriginal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $ordinaryOriginalWhere);
    auditPerfBindAndExecute($ordinaryOriginal, $dateParams);
    $ordinaryOriginalRows = (int) $ordinaryOriginal->fetchColumn();
    $ordinaryFinal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $ordinaryWhere);
    auditPerfBindAndExecute($ordinaryFinal, $dateParams);
    $ordinaryFinalRows = (int) $ordinaryFinal->fetchColumn();
    auditPerfCheck($ordinaryOriginalRows === $ordinaryFinalRows, 'Ordinary class=0 must preserve the original three-NOT-marker count.');

    $timeOnly = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $superPageWhere);
    auditPerfBindAndExecute($timeOnly, $dateParams);
    $timeOnlyRows = (int) $timeOnly->fetchColumn();
    $superFinal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $superCountWhere);
    auditPerfBindAndExecute($superFinal, $dateParams);
    $superFinalRows = (int) $superFinal->fetchColumn();
    auditPerfCheck($timeOnlyRows === $superFinalRows, 'Super-admin class IN count must preserve the full time-window event set.');

    $resultOriginalWhere = $markers . ' AND occurred_at >= :from_at AND occurred_at <= :to_at
                              AND object_id = :endpoint AND actor_id = :channel AND result = :result';
    $resultFinalWhere = $markers . ' AND ' . $classColumnName . ' = 1 AND occurred_at >= :from_at AND occurred_at <= :to_at
                            AND object_id = :endpoint AND actor_id = :channel AND result = :result';
    $resultOriginal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $resultOriginalWhere);
    auditPerfBindAndExecute($resultOriginal, $resultParams);
    $resultOriginalRows = (int) $resultOriginal->fetchColumn();
    $resultFinal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $resultFinalWhere);
    auditPerfBindAndExecute($resultFinal, $resultParams);
    $resultFinalRows = (int) $resultFinal->fetchColumn();
    auditPerfCheck($resultOriginalRows === $resultFinalRows, 'Filtered result plus class must preserve the original marker count.');

    $kindOriginalWhere = $markers . " AND JSON_UNQUOTE(JSON_EXTRACT(detail_json, '$.response_kind')) = :kind
                             AND occurred_at >= :from_at AND occurred_at <= :to_at
                             AND object_id = :endpoint AND actor_id = :channel";
    $kindFinalWhere = $channelWhere['channel_endpoint_channel_kind'][0];
    $kindOriginal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $kindOriginalWhere);
    auditPerfBindAndExecute($kindOriginal, $filteredKindParams);
    $kindOriginalRows = (int) $kindOriginal->fetchColumn();
    $kindFinal = $db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $kindFinalWhere);
    auditPerfBindAndExecute($kindFinal, $filteredKindParams);
    $kindFinalRows = (int) $kindFinal->fetchColumn();
    auditPerfCheck($kindOriginalRows === $kindFinalRows, 'Filtered generated kind plus markers must preserve the original JSON count.');

    $kindOnlyOriginalRows = [];
    foreach (['success', 'empty', 'error', 'non_json', 'unknown'] as $kind) {
        $original = $db->prepare(
            "SELECT COUNT(*) FROM ay_v2_audit_events WHERE $markers
             AND JSON_UNQUOTE(JSON_EXTRACT(detail_json, '$.response_kind')) = :kind
             AND occurred_at >= :from_at AND occurred_at <= :to_at"
        );
        auditPerfBindAndExecute($original, ['kind' => $kind, 'from_at' => $from3m, 'to_at' => $to]);
        $originalRows = (int) $original->fetchColumn();
        $generated = $db->prepare(
            'SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $classColumnName . ' = 1 AND ' . $kindColumnName . ' = :kind
             AND occurred_at >= :from_at AND occurred_at <= :to_at'
        );
        auditPerfBindAndExecute($generated, ['kind' => $kind, 'from_at' => $from3m, 'to_at' => $to]);
        $generatedRows = (int) $generated->fetchColumn();
        auditPerfCheck($originalRows === $generatedRows, 'Kind-only generated predicate differs from the original JSON predicate: ' . $kind);
        $kindOnlyOriginalRows[$kind] = ['original_json' => $originalRows, 'generated_kind' => $generatedRows];
    }
    $jsonLiterals = auditPerfJsonLiteralSemantics($db);

    $storage = auditPerfTableStorage($db);
    $currentClassDistribution = $classCounts;
    return [
        'benchmark' => 'Final Admin V2 audit SQL measurement; the measurement phase is read-only',
        'database' => $targetDatabase,
        'sentinel_verified' => true,
        'ownership_sentinel' => $sentinel,
        'synthetic_rows' => $rowCount,
        'class_distribution' => $currentClassDistribution,
        'index_order' => [
            'class_column' => $classColumnName,
            'kind_column' => $kindColumnName,
            'class_index' => $classIndex,
            'class_kind_index' => $kindIndex,
        ],
        'time_window' => ['from_3_months' => $from3m, 'from_30_days' => $from30d, 'to' => $to],
        'onlineWindow_single_select' => ['sql' => $onlineWindowSql, 'result' => $onlineWindow],
        'final_cases' => [
            'generic' => $genericResults,
            'super_admin' => $superResult,
            'channel' => $channelResults,
        ],
        'equivalence_counts' => [
            'ordinary_three_not_markers' => ['original' => $ordinaryOriginalRows, 'class0' => $ordinaryFinalRows],
            'super_full_time_window' => ['original_time_only' => $timeOnlyRows, 'class_in_0_1_2' => $superFinalRows],
            'endpoint_channel_result' => ['original_markers' => $resultOriginalRows, 'class_and_markers' => $resultFinalRows],
            'endpoint_channel_kind' => ['original_json_markers' => $kindOriginalRows, 'generated_kind_markers' => $kindFinalRows],
            'kind_only_per_kind' => $kindOnlyOriginalRows,
        ],
        'literal_semantics' => $jsonLiterals,
        'historical_reference_run' => [
            'database' => 'shan_admin_v2_test_perf_b63119cec89b',
            'note' => 'Earlier baseline/index experiment on its original synthetic schema; not the current table storage and never subtracted from it.',
            'index_bytes' => [
                'before_generated_indexes' => 501481472,
                'class_only' => 603947008,
                'class_plus_plain_kind' => 640221184,
                'class_plus_composite_kind_before_object_actor' => 641269760,
            ],
            'query_p95_ms' => [
                'ordinary_time_only_count_baseline' => 3400.340,
                'channel_all_daily_plus_page_baseline' => 19381.642,
                'channel_raw_json_kind_sequence_baseline' => 1642.577,
            ],
        ],
        'current_final_query_p95_ms' => [
            'ordinary_class0_count' => $genericResults['ordinary_time_only']['result']['statements']['count']['p95_ms'],
            'super_class_in_all_count' => $superResult['result']['statements']['count']['p95_ms'],
            'channel_class1_daily_plus_page' => $channelResults['channel_all_window_class1']['result']['sequence']['p95_ms'],
            'channel_kind_only_composite' => $channelResults['channel_kind_only_composite']['result']['sequence']['p95_ms'],
            'channel_endpoint_channel_result' => $channelResults['channel_endpoint_channel_result']['result']['sequence']['p95_ms'],
            'channel_endpoint_channel_kind' => $channelResults['channel_endpoint_channel_kind']['result']['sequence']['p95_ms'],
        ],
        'storage' => $storage,
        'environment' => auditPerfHardware($db),
        'measurement_policy' => '3 warmups; 30 samples, extended to 100 when initial p95 <25ms; channel summary+page share one RR transaction; onlineWindow is measured separately.',
    ];
}

function auditPerfGuardEnvironment(): void
{
    auditPerfCheck(getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') === 'shan_admin_v2_test', 'Refusing benchmark without ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test.');
    auditPerfCheck(getenv('ADMIN_V2_DSN') === AUDIT_PERF_BASE_DSN, 'Refusing benchmark unless ADMIN_V2_DSN is the exact localhost:13306 synthetic test DSN.');
    $auditDsn = getenv('ADMIN_V2_AUDIT_DSN');
    auditPerfCheck($auditDsn === false || $auditDsn === '' || $auditDsn === AUDIT_PERF_BASE_DSN, 'Refusing benchmark because the configured audit DSN is not the isolated test DSN.');
    $rootPassword = getenv('MYSQL_ROOT_PASSWORD');
    auditPerfCheck(is_string($rootPassword) && $rootPassword !== '', 'Local isolated MySQL root credential is unavailable.');
}

function auditPerfSeedFresh(PDO $db): float
{
    $routes = [
        'api/list.php', 'api/book.php', 'api/chapter.php', 'api/article.php',
        'api/hy/getBookList.php', 'api/hy/getBookInfo.php',
        'api/hy/getChapterList.php', 'api/hy/getChapterInfo.php',
    ];
    $columns = [
        'event_id', 'occurred_at', 'actor_type', 'actor_id', 'actor_label', 'actor_roles', 'action',
        'object_type', 'object_id', 'object_label', 'author_id', 'author_label', 'book_id', 'book_label',
        'source', 'result', 'description', 'before_json', 'after_json', 'detail_json', 'ip_address',
        'user_agent', 'request_id', 'previous_hash', 'event_hash',
    ];
    $columnSql = implode(', ', $columns);
    $tuple = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
    // Zero/unique hash placeholders are query fixtures; writer/archive tests verify real chain correctness.
    $zeroHash = str_repeat('0', 64);
    $nowEpoch = time();
    $startedAt = hrtime(true);
    $inserted = 0;

    for ($firstId = 1; $firstId <= AUDIT_PERF_ROWS; $firstId += 500) {
        if ((($firstId - 1) % 10_000) === 0) {
            $db->beginTransaction();
        }
        $count = min(500, AUDIT_PERF_ROWS - $firstId + 1);
        $statement = $db->prepare(
            'INSERT INTO ay_v2_audit_events (' . $columnSql . ') VALUES ' . implode(',', array_fill(0, $count, $tuple))
        );
        $values = [];
        for ($id = $firstId; $id < $firstId + $count; ++$id) {
            $sequence = intdiv($id, 10);
            $secondsAgo = ($id * 7919) % (90 * 24 * 60 * 60);
            $microseconds = ($id * 104729) % 1_000_000;
            $occurredAt = gmdate('Y-m-d H:i:s', $nowEpoch - $secondsAgo) . '.' . str_pad((string) $microseconds, 6, '0', STR_PAD_LEFT);
            $eventId = str_pad(dechex($id), 32, '0', STR_PAD_LEFT);
            $requestId = str_pad(dechex($id + AUDIT_PERF_ROWS), 32, '0', STR_PAD_LEFT);
            $eventHash = str_pad(dechex($id), 64, '0', STR_PAD_LEFT);
            if (($id % 10) === 0) {
                $channelId = (string) (1 + ($sequence % 5));
                $endpoint = $routes[(intdiv($sequence, 5)) % count($routes)];
                $kind = match (intdiv($sequence, 40) % 5) {
                    0 => 'empty',
                    1 => 'error',
                    2 => 'non_json',
                    3 => 'unknown',
                    default => 'success',
                };
                $result = in_array($kind, ['success', 'empty'], true) ? 'success' : 'failed';
                $bookId = (string) (100_000 + ($sequence % 50_000));
                $itemId = (string) (300_000 + ($sequence % 100_000));
                $detail = json_encode([
                    'channel_id' => $channelId,
                    'channel_verified' => true,
                    'item_count' => 1,
                    'item_ids' => [$itemId],
                    'http_status' => 200,
                    'content_type' => 'application/json',
                    'app_code' => $result === 'success' ? '200' : '500',
                    'response_kind' => $kind,
                    'response_shape' => 'object',
                    'bytes' => 128,
                    'digest' => str_repeat('a', 64),
                    'digest_algorithm' => 'sha256',
                    'duration_ms' => 5,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                array_push(
                    $values,
                    $eventId, $occurredAt, 'channel', $channelId, '渠道#' . $channelId, '["channel"]', 'channel.api.request',
                    'channel_api', $endpoint, $endpoint, '', '', $bookId, '', 'channel_api', $result,
                    'Synthetic channel API request.', null, null, $detail, '198.51.100.' . (1 + ($sequence % 254)), '',
                    $requestId, $zeroHash, $eventHash
                );
            } else {
                $actorId = (string) (1000 + ($sequence % 10_000));
                $bookId = (string) (20_000 + ($sequence % 50_000));
                $authorId = (string) (30_000 + ($sequence % 10_000));
                $actions = ['book.updated', 'chapter.published', 'auth.login'];
                $action = $actions[$sequence % count($actions)];
                $objectType = $action === 'chapter.published' ? 'chapter' : ($action === 'auth.login' ? 'admin_account' : 'book');
                $objectId = $action === 'chapter.published' ? (string) (400_000 + ($sequence % 100_000)) : $bookId;
                $result = ($sequence % 17) === 0 ? 'denied' : 'success';
                array_push(
                    $values,
                    $eventId, $occurredAt, 'admin', $actorId, 'Synthetic actor ' . $actorId, '["synthetic"]', $action,
                    $objectType, $objectId, 'Synthetic object ' . $objectId, $authorId, 'Synthetic author ' . $authorId,
                    $bookId, 'Synthetic book ' . $bookId, 'admin_v2', $result, 'Synthetic audit event.', null, null, '{}',
                    '192.0.2.' . (1 + ($sequence % 254)), '', $requestId, $zeroHash, $eventHash
                );
            }
        }
        $statement->execute($values);
        $inserted += $count;
        if (($inserted % 10_000) === 0 || $inserted === AUDIT_PERF_ROWS) {
            $db->commit();
        }
    }
    auditPerfCheck($inserted === AUDIT_PERF_ROWS, 'Fresh synthetic seed did not insert exactly 1,000,000 rows.');
    return auditPerfMs($startedAt);
}

function auditPerfApply001Migration(PDO $db): void
{
    $migrationPath = dirname(__DIR__) . '/database/001_admin_v2.sql';
    $migration = file_get_contents($migrationPath);
    auditPerfCheck(is_string($migration) && $migration !== '', 'Could not read the current 001_admin_v2.sql migration.');
    foreach (explode(";\n", $migration) as $sql) {
        $sql = trim($sql);
        if ($sql === '') {
            continue;
        }
        $statement = $db->query($sql);
        if ($statement instanceof PDOStatement) {
            $statement->closeCursor();
        }
    }
}

function auditPerfFresh(string $rootPassword): array
{
    $targetDatabase = 'shan_admin_v2_test_perf_' . bin2hex(random_bytes(6));
    auditPerfCheck((bool) preg_match('/\Ashan_admin_v2_test_perf_[a-f0-9]{12}\z/D', $targetDatabase), 'Generated fresh schema name failed its safety pattern.');
    $root = new PDO('mysql:host=127.0.0.1;port=13306;charset=utf8mb4', 'root', $rootPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $exists = $root->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :schema');
    $exists->execute(['schema' => $targetDatabase]);
    auditPerfCheck((int) $exists->fetchColumn() === 0, 'Fresh synthetic schema unexpectedly exists.');
    $root->exec('CREATE DATABASE `' . $targetDatabase . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = new PDO('mysql:host=127.0.0.1;port=13306;dbname=' . $targetDatabase . ';charset=utf8mb4', 'root', $rootPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $sentinel = bin2hex(random_bytes(16));
    $db->exec('CREATE TABLE audit_perf_owner (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, run_id CHAR(32) NOT NULL, created_at DATETIME(6) NOT NULL) ENGINE=InnoDB');
    $owner = $db->prepare('INSERT INTO audit_perf_owner (id, run_id, created_at) VALUES (1, :run_id, UTC_TIMESTAMP(6))');
    $owner->execute(['run_id' => $sentinel]);
    auditPerfApply001Migration($db);
    $seedMs = auditPerfSeedFresh($db);
    $rowCount = (int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    auditPerfCheck($rowCount === AUDIT_PERF_ROWS, 'Fresh synthetic schema count mismatch after seeding.');
    $results = auditPerfRunFinalCases(
        $db,
        $targetDatabase,
        $sentinel,
        $rowCount,
        'channel_class',
        'channel_response_kind',
        'ix_v2_audit_channel_class_time',
        'ix_v2_audit_channel_kind_time'
    );
    $results['mode'] = 'fresh';
    $results['seed_ms'] = round($seedMs, 3);
    $results['database_policy'] = 'Fresh synthetic schema is intentionally retained; no schema is dropped automatically.';
    return $results;
}

function auditPerfExisting(string $targetDatabase, string $sentinel): array
{
    auditPerfCheck((bool) preg_match('/\Ashan_admin_v2_test_perf_[a-f0-9]{12}\z/D', $targetDatabase), 'Existing schema must match the fixed synthetic performance name.');
    auditPerfCheck((bool) preg_match('/\A[a-f0-9]{32}\z/D', $sentinel), 'Ownership sentinel must be a 32-character hexadecimal value.');
    $rootPassword = getenv('MYSQL_ROOT_PASSWORD');
    auditPerfCheck(is_string($rootPassword) && $rootPassword !== '', 'Local isolated MySQL root credential is unavailable.');
    $db = new PDO('mysql:host=127.0.0.1;port=13306;dbname=' . $targetDatabase . ';charset=utf8mb4', 'root', $rootPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    unset($rootPassword);
    auditPerfCheck($db->query('SELECT DATABASE()')->fetchColumn() === $targetDatabase, 'Connected schema does not match the explicit target.');
    $owner = $db->query('SELECT run_id FROM audit_perf_owner WHERE id = 1')->fetchColumn();
    auditPerfCheck(is_string($owner) && hash_equals($sentinel, $owner), 'Ownership sentinel mismatch; refusing all benchmark SQL.');
    $rowCount = (int) $db->query('SELECT COUNT(*) FROM ay_v2_audit_events')->fetchColumn();
    auditPerfCheck($rowCount === AUDIT_PERF_ROWS, 'Synthetic row count is not exactly 1,000,000; refusing benchmark.');
    $classColumnName = auditPerfColumn($db, 'channel_class') !== null ? 'channel_class' : 'perf_channel_class';
    $kindColumnName = auditPerfColumn($db, 'channel_response_kind') !== null ? 'channel_response_kind' : 'perf_channel_response_kind';
    $classIndexName = $classColumnName === 'channel_class' ? 'ix_v2_audit_channel_class_time' : 'ix_perf_channel_class_time_result';
    $kindIndexName = $kindColumnName === 'channel_response_kind' ? 'ix_v2_audit_channel_kind_time' : 'ix_perf_channel_class_kind_time_result';
    $results = auditPerfRunFinalCases($db, $targetDatabase, $sentinel, $rowCount, $classColumnName, $kindColumnName, $classIndexName, $kindIndexName);
    $results['mode'] = 'existing-read-only';
    $results['database_policy'] = 'Existing schema mode is read-only after target and sentinel verification; no DDL or row writes occur.';
    return $results;
}

$mode = (string) ($argv[1] ?? '');
if (($mode === '--fresh' && count($argv) !== 2) || ($mode === '--existing' && count($argv) !== 4) || !in_array($mode, ['--fresh', '--existing'], true)) {
    fwrite(STDERR, 'Usage: php tests/audit-performance.php --fresh | --existing PERF_SCHEMA RUN_SENTINEL' . "\n");
    exit(2);
}

try {
    auditPerfGuardEnvironment();
    $rootPassword = getenv('MYSQL_ROOT_PASSWORD');
    auditPerfCheck(is_string($rootPassword) && $rootPassword !== '', 'Local isolated MySQL root credential is unavailable.');
    $output = $mode === '--fresh'
        ? auditPerfFresh($rootPassword)
        : auditPerfExisting((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
    fwrite(STDOUT, json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Final audit benchmark failed: ' . get_class($error) . ' (code ' . (string) $error->getCode() . '). No existing schema rows were modified.' . "\n");
    exit(1);
}
