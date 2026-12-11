<?php

require_once dirname(__DIR__) . '/include/gf/tips.php';

function tip_settlement_usage()
{
    return "用法 php scripts/tip-settlement.php --period YYYY-MM [--db-config /path/to/database.php] [--apply]\n默认 dry-run，只读取已结束月份。--apply 创建待支付结算单。\n财务完成付款后，可使用 --mark-paid=作者编号 --amount-fen=结算单金额分 登记付款。\n";
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $options = getopt('', array('period:', 'db-config:', 'apply', 'mark-paid:', 'amount-fen:', 'help'), $nextArgument);
    if (isset($options['help'])) {
        fwrite(STDOUT, tip_settlement_usage());
        exit(0);
    }
    $markPaid = isset($options['mark-paid']);
    if ($nextArgument !== count($argv) || !isset($options['period']) || !is_string($options['period']) ||
        $markPaid !== isset($options['amount-fen']) || ($markPaid && isset($options['apply']))) {
        fwrite(STDERR, tip_settlement_usage());
        exit(2);
    }
    try {
        gf_tips_period_window($options['period']);
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(2);
    }
    $configPath = $options['db-config'] ?? dirname(__DIR__) . '/config/database.php';
    if (!is_string($configPath) || !is_file($configPath) || !is_readable($configPath)) {
        fwrite(STDERR, "数据库配置文件无法读取。\n");
        exit(2);
    }
    try {
        $config = require $configPath;
        if (!is_array($config) || !isset($config['database']) || !is_array($config['database'])) {
            throw new RuntimeException('Invalid database config');
        }
        $config = $config['database'];
        foreach (array('host', 'user', 'passwd', 'dbname', 'port') as $key) {
            if (!array_key_exists($key, $config)) {
                throw new RuntimeException('Incomplete database config');
            }
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli($config['host'], $config['user'], $config['passwd'], $config['dbname'], intval($config['port']), $config['socket'] ?? null);
        $db->set_charset('utf8mb4');
        $report = $markPaid
            ? gf_tips_mark_paid($db, $options['period'], $options['mark-paid'], $options['amount-fen'])
            : gf_tips_settle($db, $options['period'], isset($options['apply']));
        fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        $db->close();
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(2);
    } catch (Throwable $exception) {
        // Connection and SQL exceptions can contain credentials or deployment details.
        fwrite(STDERR, "打赏结算未完成，请检查数据库连接、打赏表结构及执行权限后重试。\n");
        exit(3);
    }
}
