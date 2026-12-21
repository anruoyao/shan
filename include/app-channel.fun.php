<?php

/**
 * Per-work App channel assignment.
 *
 * 0 is deliberately kept as "unassigned".  App catalogue queries must never
 * treat an unassigned work as either channel: editors (or an explicit data
 * migration) have to choose 1 (male) or 2 (female) first.
 */
function sh_app_channel_value($value, $default = 0)
{
    if (is_string($value)) {
        $value = strtolower(trim($value));
        if ($value === 'boy' || $value === 'male' || $value === 'man' || $value === '男频') {
            return 1;
        }
        if ($value === 'girl' || $value === 'female' || $value === 'woman' || $value === '女频') {
            return 2;
        }
        if ($value === '' || !preg_match('/^\d+$/', $value)) {
            return (int) $default;
        }
    }

    $channel = (int) $value;
    return in_array($channel, array(0, 1, 2), true) ? $channel : (int) $default;
}

function sh_app_channel_name($value)
{
    $channel = sh_app_channel_value($value);
    if ($channel === 1) {
        return 'boy';
    }
    if ($channel === 2) {
        return 'girl';
    }
    return '';
}

/**
 * Probe the same connection that will execute the catalogue query.
 *
 * The column is intentionally checked through information_schema instead of
 * SHOW ... LIKE so an underscore in a table/column name cannot act as a
 * wildcard.  A missing or unreadable schema is not cached as ready: a later
 * request after migration/replication can probe again.
 */
function sh_app_channel_column_exists($dsql, $connection = 'slave')
{
    static $cache = array();
    $connection = $connection === 'master' ? 'master' : 'slave';
    $key = (is_object($dsql) ? spl_object_id($dsql) : 'non-object') . ':' . $connection;
    if (array_key_exists($key, $cache) && $cache[$key] === true) {
        return true;
    }

    if (!is_object($dsql) || (!method_exists($dsql, 'query') && !method_exists($dsql, 'one'))) {
        return null;
    }

    $sql = "select 1 as present from information_schema.COLUMNS
            where TABLE_SCHEMA=database() and TABLE_NAME='ay_content'
              and COLUMN_NAME='app_channel' limit 1";
    try {
        if (method_exists($dsql, 'query')) {
            $result = $dsql->query($sql, $connection, null, true);
            if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
                return null;
            }
            $row = $result->fetch_assoc();
            if (method_exists($result, 'free')) {
                $result->free();
            }
        } else {
            // Minimal test doubles and older adapters expose only one().
            $row = $dsql->one($sql, 1);
        }
    } catch (Throwable $exception) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }
    $exists = !empty($row);
    if ($exists) {
        $cache[$key] = true;
        return true;
    }
    return false;
}

/**
 * Build a fail-closed SQL predicate for a validated App channel.
 *
 * Returning `and 1=0` for an invalid channel or an unavailable migration is
 * intentional: no legacy/category heuristic may silently mix channels.
 */
function sh_app_channel_scope_sql($channel, $alias = '')
{
    $channel = sh_app_channel_value($channel, 0);
    if (!in_array($channel, array(1, 2), true)) {
        return ' and 1=0';
    }

    global $dsql;
    if (sh_app_channel_column_exists($dsql, 'slave') !== true) {
        return ' and 1=0';
    }

    $alias = (string) $alias;
    if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        $alias = '';
    }
    $column = $alias === '' ? 'app_channel' : $alias . '.app_channel';
    return ' and ' . $column . '=' . $channel;
}
