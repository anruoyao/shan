<?php

/**
 * Return whether the per-book contract table is available.
 *
 * A missing table is expected on installations that have not run the contract
 * migration yet, so callers can retain the legacy member-level sign fallback.
 * A failed probe is returned as null rather than being treated as an empty
 * table; this keeps the distinction between "no contract" and "cannot read".
 */
function sh_book_contract_table_exists($dsql, $connection = 'master')
{
    static $cache = array();
    $connection = $connection === 'slave' ? 'slave' : 'master';
    $key = (is_object($dsql) ? spl_object_id($dsql) : 'non-object') . ':' . $connection;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        // Use exact metadata matching; underscores are wildcards in SHOW ... LIKE.
        $result = $dsql->query("select 1 from information_schema.TABLES
            where TABLE_SCHEMA=database() and TABLE_NAME='ay_book_contract' limit 1",
            $connection, null, true);
    } catch (Throwable $exception) {
        return null;
    }
    if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
        return null;
    }
    $row = $result->fetch_assoc();
    if (method_exists($result, 'free')) {
        $result->free();
    }
    $exists = is_array($row) && !empty($row);
    // Do not pin a missing/failed replica probe for the lifetime of an FPM
    // worker; migrations and replication can make the table appear later.
    if ($exists) {
        $cache[$key] = true;
    }
    return $exists;
}

/**
 * Read the newest contract state for a work from the master connection.
 *
 * null means that the work has no contract row. false means that the table
 * could not be queried. A string is the latest contract status.
 */
function sh_book_contract_current_status($dsql, $bookId, $forUpdate = false)
{
    $bookId = (int) $bookId;
    if (!$bookId || sh_book_contract_table_exists($dsql) !== true) {
        return null;
    }
    try {
        // query() is intentional: publication decisions must not use a lagging
        // read replica immediately after an editor/author signs or cancels.
        $result = $dsql->query("select status from ay_book_contract where book_id=$bookId order by id desc limit 1"
            . ($forUpdate ? ' for update' : ''), 'master', null, true);
    } catch (Throwable $exception) {
        return false;
    }
    if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
        return false;
    }
    $row = $result->fetch_assoc();
    if (method_exists($result, 'free')) {
        $result->free();
    }
    return is_array($row) && array_key_exists('status', $row) ? (string) $row['status'] : null;
}

/**
 * Return whether a work is currently signed, with legacy compatibility.
 *
 * A per-book contract is authoritative whenever a current row exists: only
 * the newest `signed` state qualifies. If the contract table is unavailable or
 * the work has no contract row, legacy member sign=3 remains the fallback for
 * pre-migration works. A query failure cannot make a sign=2 author signed.
 */
function sh_book_contract_is_signed($dsql, $bookId, $memberSign = null, $forUpdate = false)
{
    $bookId = (int) $bookId;
    if (!$bookId) {
        return false;
    }
    if ($memberSign === null) {
        try {
            $result = $dsql->query("select sign from ay_member where ucode=(select uid from ay_content where id=$bookId limit 1) limit 1"
                . ($forUpdate ? ' for update' : ''), 'master', null, true);
            if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
                return false;
            }
            $member = $result->fetch_assoc();
            if (method_exists($result, 'free')) {
                $result->free();
            }
            $memberSign = is_array($member) ? ($member['sign'] ?? 0) : 0;
        } catch (Throwable $exception) {
            return false;
        }
    }
    $table = sh_book_contract_table_exists($dsql);
    if ($table === false) {
        return (int) $memberSign === 3;
    }
    if ($table !== true) {
        return false;
    }
    $status = sh_book_contract_current_status($dsql, $bookId, $forUpdate);
    if ($status === false) {
        return false;
    }
    return $status === null ? (int) $memberSign === 3 : $status === 'signed';
}

/**
 * Build the signed-work predicate used by catalog queries.
 *
 * The latest per-book row wins, while a work with no contract row keeps the
 * old author-level sign=3 behavior. If the migration is absent, callers
 * receive the legacy predicate; a failed availability probe fails closed.
 */
function sh_book_contract_signed_scope_sql($alias = 'ay_content', $connection = 'slave')
{
    global $dsql;
    $alias = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $alias) ? $alias : 'ay_content';
    $connection = $connection === 'slave' ? 'slave' : 'master';
    // The generated predicate is executed by catalog all()/one() calls on the
    // same connection, so probe that connection too. This avoids a master-only
    // schema probe followed by a replica query against a table not yet present.
    $table = sh_book_contract_table_exists($dsql, $connection);
    if ($table === false) {
        return " and exists (select 1 from ay_member m where m.ucode=$alias.uid and m.sign=3)";
    }
    if ($table !== true) {
        return ' and 1=0';
    }
    return " and (exists (
        select 1 from ay_book_contract bc
        where bc.book_id=$alias.id and bc.status='signed'
          and bc.id=(select max(current_bc.id) from ay_book_contract current_bc where current_bc.book_id=$alias.id)
    ) or (exists (select 1 from ay_member m where m.ucode=$alias.uid and m.sign=3)
        and not exists (select 1 from ay_book_contract any_bc where any_bc.book_id=$alias.id)))";
}
