<?php

function author_fee_database_type(): string
{
    if (class_exists('\\core\\basic\\Config')) {
        $type = \core\basic\Config::get('database.type');
        if (is_string($type) && $type !== '') {
            return strtolower($type);
        }
    }
    return 'mysqli';
}

function author_fee_schema_exists(string $table, string $column = '', $connection = null): bool
{
    global $dsql;
    $connection = is_object($connection) ? $connection : $dsql;
    if (!is_object($connection) || !method_exists($connection, 'isExist')) {
        return false;
    }
    $type = author_fee_database_type();
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    if ($table === '') {
        return false;
    }
    if ($type === 'sqlite' || $type === 'pdo_sqlite') {
        $sql = "PRAGMA table_info('$table')";
        if ($column !== '') {
            $sql = "select 1 from pragma_table_info('$table') where name='$column' limit 1";
        }
    } elseif ($type === 'pdo_pgsql' || $type === 'pgsql' || $type === 'postgresql') {
        $sql = $column !== ''
            ? "select 1 from information_schema.columns where table_schema=current_schema() and table_name='$table' and column_name='$column' limit 1"
            : "select 1 from information_schema.tables where table_schema=current_schema() and table_name='$table' limit 1";
    } else {
        // information_schema makes a missing table a normal false result instead
        // of raising an error from SHOW COLUMNS, which is important for legacy DBs.
        $sql = $column !== ''
            ? "select 1 from information_schema.columns where table_schema=database() and table_name='$table' and column_name='$column' limit 1"
            : "select 1 from information_schema.tables where table_schema=database() and table_name='$table' and table_type='BASE TABLE' limit 1";
    }
    return (bool) $connection->isExist($sql);
}

// 旧库未执行 author_uid 归属迁移时，禁止按当前作品作者临时推算历史稿费。
function author_fee_points_schema_available($connection = null): bool
{
    if (is_object($connection)) {
        return author_fee_schema_exists('ay_gf', 'author_uid', $connection);
    }
    static $available = null;
    if ($available === null) {
        $available = author_fee_schema_exists('ay_gf', 'author_uid');
    }
    return (bool) $available;
}

// 月度自动统计是可选升级；缺表时只跳过该区块，不影响已迁移的正式稿费单。
function author_fee_monthly_schema_available($connection = null): bool
{
    if (is_object($connection)) {
        return author_fee_schema_exists('ay_gf_monthly_stat', '', $connection);
    }
    static $available = null;
    if ($available === null) {
        $available = author_fee_schema_exists('ay_gf_monthly_stat');
    }
    return (bool) $available;
}

function author_fee_monthly_tables_available($connection = null): bool
{
    if (!in_array(author_fee_database_type(), array('mysqli', 'pdo_mysql'), true)) {
        return false;
    }
    return author_fee_monthly_schema_available($connection)
        && author_fee_schema_exists('ay_gf_subscription_event', '', $connection);
}

// 只读取正式稿费记录。金额以分累计，最后再取整为稿费分。
function author_fee_points_data($uid = 0)
{
    global $dsql;
    $uid = max(0, (int) $uid);
    $total = $yearTotal = 0;
    $year = date('Y');
    if ($uid && author_fee_points_schema_available()) {
        $rows = $dsql->all("select je,yf from ay_gf where author_uid=$uid", 1);
        foreach ((array) $rows as $row) {
            $fen = (int) round((float) str_replace(',', '', $row['je']) * 100);
            $total += $fen;
            if (preg_match('/^\s*' . $year . '(?:年|-)/', $row['yf'])) {
                $yearTotal += $fen;
            }
        }
    }
    return array('total' => max(0, intdiv($total, 100)), 'year' => max(0, intdiv($yearTotal, 100)));
}

function author_fee_level($points, $sign)
{
    if ((int) $sign !== 3) return 0;
    foreach (array(50000 => 5, 30000 => 4, 10000 => 3, 5000 => 2) as $threshold => $level) {
        if ($points >= $threshold) return $level;
    }
    return 1;
}
