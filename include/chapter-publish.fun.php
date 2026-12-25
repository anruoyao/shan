<?php

function sh_chapter_publication_ready($dsql)
{
    static $ready = array();
    $key = spl_object_id($dsql);
    if (!array_key_exists($key, $ready)) {
        $result = $dsql->query("show columns from ay_article like 'first_published_at'");
        $ready[$key] = (bool) $result->fetch_assoc();
        $result->free();
    }
    return $ready[$key];
}

// 章节最后更新时间字段由 20261212 迁移增加；旧库未迁移时跳过写入，避免页面报错。
function sh_article_updated_at_ready($dsql)
{
    static $ready = array();
    $key = spl_object_id($dsql);
    if (!array_key_exists($key, $ready)) {
        $result = $dsql->query("show columns from ay_article like 'updated_at'");
        $ready[$key] = (bool) $result->fetch_assoc();
        $result->free();
    }
    return $ready[$key];
}

// 章节状态：0 未过审，1 公开，2 待审，3 已审待发布，4 预约未完成。
function sh_chapter_has_appointment_sql($article = 'ay_article')
{
    return "exists (select 1 from ay_member_add_update q where q.xid=$article.xid)";
}

function sh_chapter_valid_appointment_time_sql()
{
    // 宽松的 MySQL 模式可能已写入零日期或 2 月 30 日等非法日期。
    return "case when year(q.update_time)>=1000 and month(q.update_time) between 1 and 12
        then day(q.update_time) between 1 and day(last_day(concat(left(q.update_time,7),'-01')))
        else 0 end";
}

// 将作者表单中的预约时间规范化为数据库精度；返回 false 表示格式或日期无效。
function sh_chapter_parse_appointment_time($value)
{
    if (!is_string($value)) {
        return false;
    }
    $value = trim($value);
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(?::[0-9]{2})?$/D', $value)) {
        return false;
    }
    $format = strlen($value) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
    if (!$date || $date->format($format) !== $value || (int) $date->format('Y') < 1000) {
        return false;
    }
    return $date->format('Y-m-d H:i:s');
}

function sh_chapter_appointment_editable($status, $scheduledAt, $now = null)
{
    $scheduledAt = sh_chapter_parse_appointment_time((string) $scheduledAt);
    $now = $now === null ? get_datetime() : (string) $now;
    return in_array((int) $status, array(2, 3), true) && $scheduledAt !== false && $scheduledAt > $now;
}

function sh_chapter_reviewable_sql($article = 'ay_article')
{
    $hasAppointment = sh_chapter_has_appointment_sql($article);
    $validTime = sh_chapter_valid_appointment_time_sql();
    return "($article.status<>4 and ($article.status<>3 or $hasAppointment) and not exists (
        select 1 from ay_member_add_update q where q.xid=$article.xid and ($validTime)<>1
    ))";
}

/** Use only trusted SQL expressions here, never a request parameter. */
function sh_chapter_approval_sql(string $article, string $chapterIdSql, string $nowSql): array
{
    $reviewable = sh_chapter_reviewable_sql($article);
    $future = "exists (select 1 from ay_member_add_update q where q.xid=$chapterIdSql and q.update_time>$nowSql)";
    return [
        'eligible' => "($article.status in(0,2,3) and $reviewable)",
        'future' => $future,
        'nextStatus' => "case when $future then 3 else 1 end",
    ];
}

function sh_chapter_approve($dsql, $xid)
{
    if (!ctype_digit((string) $xid) || (int) $xid < 1) {
        return 0;
    }
    $xid = (int) $xid;
    $now = get_datetime();
    $decision = sh_chapter_approval_sql('ay_article', (string) $xid, "'$now'");
    $future = $decision['future'];
    $publication = sh_chapter_publication_ready($dsql)
        ? "first_published_at=case when $future then first_published_at else coalesce(first_published_at,'$now') end,"
        : '';
    $updated = sh_article_updated_at_ready($dsql)
        ? "updated_at=case when $future then updated_at else '$now' end,"
        : '';
    return $dsql->amd("update ay_article set {$publication}{$updated}status={$decision['nextStatus']}
        where xid=$xid and {$decision['eligible']} limit 1");
}

function sh_chapter_clear_finished_appointments($dsql, int $xid)
{
    return $dsql->amd("delete q from ay_member_add_update q left join ay_article a on a.xid=q.xid
        where q.xid=$xid and (a.status=1 or a.xid is null)");
}

function sh_chapter_status_change_guard_sql($article = 'ay_article')
{
    $hasAppointment = sh_chapter_has_appointment_sql($article);
    $reviewable = sh_chapter_reviewable_sql($article);
    // MyISAM 在同一条写语句内保护章节和预约。尚有预约的公开章必须先清理再改状态。
    return "(($article.status<>1 or not $hasAppointment) and $reviewable)";
}

// $sql 必须包含状态保护条件。清理时也检查当前状态，以免删除仍在等待的预约。
function sh_chapter_write_after_appointment_cleanup($dsql, int $xid, $sql)
{
    $changed = $dsql->amd($sql);
    if ($changed) {
        return $changed;
    }
    sh_chapter_clear_finished_appointments($dsql, $xid);
    return $dsql->amd($sql); // 同时覆盖另一请求已经完成清理的情况。
}

function sh_chapter_withdraw($dsql, $xid, int $status)
{
    if (!ctype_digit((string) $xid) || (int) $xid < 1 || !in_array($status, array(0, 2), true)) {
        return 0;
    }
    $xid = (int) $xid;
    $guard = sh_chapter_status_change_guard_sql();
    return sh_chapter_write_after_appointment_cleanup($dsql, $xid,
        "update ay_article set status=$status where xid=$xid and $guard limit 1");
}

// 历史普通章节沿用各入口原有的可见规则，定时章节仅在公开后可读取。
function sh_chapter_not_awaiting_publication_sql()
{
    $hasAppointment = sh_chapter_has_appointment_sql();
    return "(ay_article.status=1 or (ay_article.status not in(3,4) and not $hasAppointment))";
}

function sh_chapter_visible_title($dsql, $xid)
{
    if (!ctype_digit((string) $xid) || (int) $xid < 1) {
        return null;
    }
    $xid = (int) $xid;
    $filter = sh_chapter_not_awaiting_publication_sql();
    $row = $dsql->query("select xtitle from ay_article where xid=$xid and $filter limit 1")->fetch_assoc();
    return $row['xtitle'] ?? null;
}
