<?php
/**
 * Restore member scores from a restricted mysqldump export.
 * The file is both the CLI entry point and a small parser used by tests.
 */

function score_recovery_window(): array
{
    return array('start' => '2026-11-17 00:00:00', 'end' => '2026-12-11 00:00:00');
}

function score_recovery_identity(array $row): string
{
    return (string) $row['id'] . "\0" . (string) $row['ucode'] . "\0" . $row['register_time'];
}

function score_recovery_identity_hash(array $row): string
{
    return hash('sha256', score_recovery_identity($row));
}

function score_recovery_unquote(string $value): ?string
{
    $value = trim($value);
    if (strcasecmp($value, 'NULL') === 0) {
        return null;
    }
    if (strlen($value) < 2 || $value[0] !== "'" || substr($value, -1) !== "'") {
        return $value;
    }
    $value = substr($value, 1, -1);
    $decoded = '';
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
        if ($value[$i] === "\\" && $i + 1 < $length) {
            $next = $value[++$i];
            $decoded .= array('0' => "\\0", 'b' => "\\b", 'n' => "\\n", 'r' => "\\r", 't' => "\\t", 'Z' => "\\x1a", "\\" => "\\", "'" => "'")[$next] ?? $next;
        } elseif ($value[$i] === "'" && $i + 1 < $length && $value[$i + 1] === "'") {
            $decoded .= "'";
            $i++;
        } else {
            $decoded .= $value[$i];
        }
    }
    return $decoded;
}

function score_recovery_split_sql(string $text, string $separator = ','): array
{
    $parts = array();
    $start = 0;
    $quote = false;
    $escaped = false;
    $length = strlen($text);
    for ($i = 0; $i < $length; $i++) {
        $char = $text[$i];
        if ($quote) {
            if ($escaped) {
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($char === "'") {
                if ($i + 1 < $length && $text[$i + 1] === "'") {
                    $i++;
                } else {
                    $quote = false;
                }
            }
        } elseif ($char === "'") {
            $quote = true;
        } elseif ($char === $separator) {
            $parts[] = trim(substr($text, $start, $i - $start));
            $start = $i + 1;
        }
    }
    $parts[] = trim(substr($text, $start));
    return $parts;
}

function score_recovery_tuples(string $values): array
{
    $tuples = array();
    $start = null;
    $depth = 0;
    $quote = false;
    $escaped = false;
    $length = strlen($values);
    for ($i = 0; $i < $length; $i++) {
        $char = $values[$i];
        if ($quote) {
            if ($escaped) {
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($char === "'") {
                if ($i + 1 < $length && $values[$i + 1] === "'") {
                    $i++;
                } else {
                    $quote = false;
                }
            }
            continue;
        }
        if ($char === "'") {
            $quote = true;
        } elseif ($char === '(') {
            if ($depth === 0) {
                $start = $i + 1;
            }
            $depth++;
        } elseif ($char === ')' && $depth > 0) {
            $depth--;
            if ($depth === 0) {
                $tuples[] = substr($values, $start, $i - $start);
            }
        }
    }
    return $tuples;
}

function score_recovery_parse_insert(string $statement): array
{
    if (preg_match('/INSERT\\s+INTO\\s+[`]?ay_member[`]?\\s*\\((.*?)\\)\\s*VALUES\\s*(.*)\\s*;?\\s*$/is', $statement, $match)) {
        $columns = array_map(function ($column) {
            return strtolower(trim($column, " `\t\r\n"));
        }, score_recovery_split_sql($match[1]));
        $valuesText = $match[2];
    } elseif (preg_match('/INSERT\\s+INTO\\s+[`]?ay_member[`]?\\s+VALUES\\s*(.*)\\s*;?\\s*$/is', $statement, $match)) {
        // The supplied backup uses INSERT ... VALUES without a column list.
        $columns = array('id', 'ucode', 'username', 'useremail', 'usermobile', 'nickname', 'password', 'headpic', 'status', 'activation', 'gid', 'wxid', 'qqid', 'wbid', 'score', 'register_time', 'login_count', 'last_login_ip', 'last_login_time', 'sex', 'birthday', 'telephone', 'email', 'qq', 'jinbi', 'sign', 'payxx', 'validdate', 'mka', 'mka_date', 'read_xxx', 'autologin', 'xxxaxd', 'last_read_time', 'sutodychapter', 'yinhangkahao', 'xingming', 'yh_ka', 'yh_ming', 'yh_hang', 'wximg');
        $valuesText = $match[1];
    } else {
        return array();
    }
    $needed = array('id', 'ucode', 'register_time', 'score');
    foreach ($needed as $column) {
        if (!in_array($column, $columns, true)) {
            return array();
        }
    }
    $rows = array();
    foreach (score_recovery_tuples($valuesText) as $tuple) {
        $values = score_recovery_split_sql($tuple);
        if (count($values) !== count($columns)) {
            continue;
        }
        $raw = array_combine($columns, array_map('score_recovery_unquote', $values));
        if (!is_array($raw) || !ctype_digit((string) $raw['id']) || !ctype_digit((string) $raw['ucode']) || !is_string($raw['register_time']) || !preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $raw['register_time']) || !preg_match('/^-?\\d+$/', (string) $raw['score'])) {
            continue;
        }
        $rows[] = array('id' => (int) $raw['id'], 'ucode' => (int) $raw['ucode'], 'register_time' => $raw['register_time'], 'score' => (int) $raw['score']);
    }
    return $rows;
}

function score_recovery_statements($handle): Generator
{
    $statement = '';
    $quote = false;
    $escaped = false;
    while (($chunk = fread($handle, 1024 * 1024)) !== false && $chunk !== '') {
        $length = strlen($chunk);
        for ($i = 0; $i < $length; $i++) {
            $char = $chunk[$i];
            $statement .= $char;
            if ($quote) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === "'") {
                    if ($i + 1 < $length && $chunk[$i + 1] === "'") {
                        $statement .= $chunk[++$i];
                    } else {
                        $quote = false;
                    }
                }
            } elseif ($char === "'") {
                $quote = true;
            } elseif ($char === ';') {
                yield $statement;
                $statement = '';
            }
        }
    }
    if (trim($statement) !== '') {
        yield $statement;
    }
}

function score_recovery_dump_rows($handle): array
{
    $rows = array();
    foreach (score_recovery_statements($handle) as $statement) {
        foreach (score_recovery_parse_insert($statement) as $row) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function score_recovery_plan(array $rows, array $liveRows = null): array
{
    $window = score_recovery_window();
    $plan = array(
        'backup_rows' => $rows,
        'live_rows' => $liveRows,
        'candidates' => array(),
        'older' => 0,
        'newer' => 0,
        'invalid' => 0,
        'ambiguous' => 0,
        'unmatched_older' => 0,
        'backup_only_older' => 0,
        'live_only_window' => 0
    );
    $backupGroups = array();
    $backupIdGroups = array();
    $backupUcodeGroups = array();
    foreach ($rows as $row) {
        if ($row['score'] < 0) {
            $plan['invalid']++;
            continue;
        }
        $key = score_recovery_identity_hash($row);
        $backupGroups[$key][] = $row;
        $backupIdGroups[(string) $row['id']][] = $key;
        $backupUcodeGroups[(string) $row['ucode']][] = $key;
    }
    $ambiguousBackup = array();
    foreach ($backupGroups as $key => $group) {
        if (count($group) > 1) {
            $ambiguousBackup[$key] = true;
        }
    }
    foreach (array($backupIdGroups, $backupUcodeGroups) as $index) {
        foreach ($index as $group) {
            $keys = array_values(array_unique($group));
            if (count($keys) > 1) {
                foreach ($keys as $key) {
                    $ambiguousBackup[$key] = true;
                }
            }
        }
    }
    $backupByIdentity = array();
    foreach ($backupGroups as $key => $group) {
        if (!isset($ambiguousBackup[$key]) && count($group) === 1) {
            $backupByIdentity[$key] = $group[0];
        }
    }
    $newerKeys = array();
    foreach ($rows as $backup) {
        if ($backup['register_time'] >= $window['end']) {
            $newerKeys[score_recovery_identity_hash($backup)] = true;
        }
    }
    $plan['newer'] = count($newerKeys);
    if ($liveRows === null) {
        $liveRows = $rows;
    }
    $liveByIdentity = array();
    foreach ($liveRows as $live) {
        $key = score_recovery_identity_hash($live);
        if ($live['register_time'] >= $window['end']) {
            if (!isset($newerKeys[$key])) {
                $plan['newer']++;
            }
            continue;
        }
        if (isset($liveByIdentity[$key])) {
            continue;
        }
        $liveByIdentity[$key] = true;
        if (isset($ambiguousBackup[$key])) {
            $plan['ambiguous']++;
            continue;
        }
        $backup = $backupByIdentity[$key] ?? null;
        if ($live['register_time'] < $window['start']) {
            $plan['older']++;
            if (!$backup) {
                $plan['unmatched_older']++;
                continue;
            }
            $targetScore = $backup['score'];
        } else {
            $targetScore = 0;
            if (!$backup) {
                $plan['live_only_window']++;
            }
        }
        $plan['candidates'][] = array(
            'row' => $live,
            'source_score' => $backup ? $backup['score'] : 0,
            'target_score' => $targetScore
        );
    }
    foreach ($backupByIdentity as $key => $backup) {
        if ($backup['register_time'] < $window['start'] && !isset($liveByIdentity[$key])) {
            $plan['backup_only_older']++;
        }
    }
    return $plan;
}

function score_recovery_db_config(string $path): array
{
    $config = require $path;
    if (!isset($config['database']) || !is_array($config['database'])) {
        throw new RuntimeException('数据库配置格式无效');
    }
    return $config['database'];
}

function score_recovery_live_rows(mysqli $db, bool $lock = false): array
{
    $locking = $lock ? ' FOR UPDATE' : '';
    $result = $db->query("SELECT id,ucode,register_time,score FROM ay_member ORDER BY id$locking");
    $rows = array();
    while ($row = $result->fetch_assoc()) {
        $rows[] = array(
            'id' => (int) $row['id'],
            'ucode' => (int) $row['ucode'],
            'register_time' => (string) $row['register_time'],
            'score' => (int) $row['score']
        );
    }
    $result->free();
    return $rows;
}

function score_recovery_apply(mysqli $db, array $plan, string $sourceHash): array
{
    $engine = $db->query("SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ay_member','ay_score_recovery_run','ay_score_recovery_item') AND ENGINE='InnoDB'")->fetch_assoc();
    if ((int) $engine['total'] !== 3) {
        throw new RuntimeException('会员表及恢复审计表必须使用 InnoDB');
    }
    $db->begin_transaction();
    try {
        $now = date('Y-m-d H:i:s');
        if ($db->query('SELECT run_id FROM ay_score_recovery_run WHERE run_id=1 FOR UPDATE')->fetch_assoc()) {
            throw new RuntimeException('该积分恢复任务已经执行过');
        }

        $freshPlan = score_recovery_plan($plan['backup_rows'], score_recovery_live_rows($db, true));
        if ($freshPlan['ambiguous'] || $freshPlan['invalid'] || $freshPlan['unmatched_older']) {
            throw new RuntimeException('存在重复、无效或无法匹配的历史账号，拒绝写入');
        }
        $plan = $freshPlan;
        $count = count($plan['candidates']);
        $run = $db->prepare("INSERT INTO ay_score_recovery_run (run_id,source_sha256,mode,status,candidate_count,created_at) VALUES (1,?, 'apply', 'planned', ?, ?)");
        $run->bind_param('sis', $sourceHash, $count, $now);
        $run->execute();
        $runId = 1;
        $run->close();

        $update = $db->prepare('UPDATE ay_member SET score=? WHERE id=? AND ucode=? AND register_time=?');
        $item = $db->prepare("INSERT INTO ay_score_recovery_item (run_id,identity_sha256,member_id,ucode,register_time,source_score,prior_score,result,created_at) VALUES (?,?,?,?,?,?,?,?,?)");
        $changed = 0;
        foreach ($plan['candidates'] as $candidate) {
            $row = $candidate['row'];
            $id = $row['id']; $ucode = $row['ucode']; $registered = $row['register_time'];
            $prior = $row['score'];
            $targetScore = $candidate['target_score'];
            $update->bind_param('iiis', $targetScore, $id, $ucode, $registered);
            $update->execute();
            $changed += $update->affected_rows;
            $window = score_recovery_window();
            $result = $registered >= $window['end'] ? 'preserved' : ($prior === $targetScore ? 'already-scored' : ($registered >= $window['start'] ? 'zeroed' : 'restored'));
            $identityHash = score_recovery_identity_hash($row);
            $item->bind_param('isiisiiss', $runId, $identityHash, $id, $ucode, $registered, $targetScore, $prior, $result, $now);
            $item->execute();
        }
        $update->close(); $item->close();
        $finish = $db->prepare("UPDATE ay_score_recovery_run SET status='applied',finished_at=? WHERE run_id=?");
        $finish->bind_param('si', $now, $runId); $finish->execute(); $finish->close();
        $db->commit();
        return array('run_id' => $runId, 'accounts' => $count, 'changed' => $changed);
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function score_recovery_usage(): string
{
    return "用法：php scripts/score-recovery.php --dump /path/to/backup.sql.gz [--apply] [--db-config config/database.php]\n默认仅解析和报告。只有 --apply 才会在站点库事务中写入。\n";
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $options = getopt('', array('dump:', 'apply', 'db-config:', 'help'), $nextArgument);
    if ($nextArgument !== count($argv) || (isset($options['apply']) && !isset($options['db-config']))) {
        fwrite(STDERR, score_recovery_usage());
        exit(2);
    }
    if (isset($options['help']) || !isset($options['dump'])) {
        fwrite(STDERR, score_recovery_usage());
        exit(isset($options['help']) ? 0 : 2);
    }
    $dump = $options['dump'];
    if (!is_file($dump) || !is_readable($dump)) {
        fwrite(STDERR, "无法读取 dump 文件\n"); exit(2);
    }
    $sourceHash = hash_file('sha256', $dump);
    $raw = fopen('compress.zlib://' . $dump, 'rb');
    if (!$raw) { fwrite(STDERR, "无法打开 dump 文件\n"); exit(2); }
    $backupRows = score_recovery_dump_rows($raw);
    fclose($raw);
    if (!$backupRows) {
        fwrite(STDERR, "备份没有可识别的会员记录\n");
        exit(3);
    }
    $configPath = $options['db-config'] ?? dirname(__DIR__) . '/config/database.php';
    if (!is_string($configPath) || $configPath === '' || !is_readable($configPath)) {
        fwrite(STDERR, "数据库配置路径无效\n");
        exit(2);
    }
    $config = score_recovery_db_config($configPath);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($config['host'], $config['user'], $config['passwd'], $config['dbname'], (int) $config['port'], $config['socket'] ?? null);
    $db->set_charset('utf8mb4');
    $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_member'")->fetch_assoc();
    if (!$engine || strtoupper((string) $engine['ENGINE']) !== 'INNODB') {
        fwrite(STDERR, "ay_member 必须使用 InnoDB 才能执行恢复\n"); exit(3);
    }
    $plan = score_recovery_plan($backupRows, score_recovery_live_rows($db));
    $report = array(
        'source_sha256' => $sourceHash,
        'candidates' => count($plan['candidates']),
        'matched_pre_window' => $plan['older'] - $plan['unmatched_older'],
        'window_accounts' => count($plan['candidates']) - $plan['older'] + $plan['unmatched_older'],
        'window_accounts_absent_from_backup' => $plan['live_only_window'],
        'unmatched_older' => $plan['unmatched_older'],
        'backup_only_older' => $plan['backup_only_older'],
        'newer_preserved' => $plan['newer'],
        'ambiguous' => $plan['ambiguous'],
        'invalid' => $plan['invalid'],
        'mode' => isset($options['apply']) ? 'apply' : 'dry-run'
    );
    fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_UNICODE) . "\n");
    if (!isset($options['apply'])) { exit(0); }
    if ($plan['ambiguous'] || $plan['invalid'] || $plan['unmatched_older']) {
        fwrite(STDERR, "存在未解决候选，未写入数据库\n"); exit(3);
    }
    try { $result = score_recovery_apply($db, $plan, $sourceHash); fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE) . "\n"); }
    catch (Throwable $exception) { fwrite(STDERR, "恢复未完成：" . $exception->getMessage() . "\n"); exit(4); }
}
