<?php

require_once __DIR__.'/chapter-publish.fun.php';

class ShChapterPublishJobDatabase extends \core\database\Mysqli
{
    protected function error($sql, $conn)
    {
        // MYSQLI_REPORT_OFF 下父类会调用全局 error() 结束请求。
        // 仅任务连接把这条路径变成异常，和 mysqli 严格模式一致。
        throw new \mysqli_sql_exception($this->$conn->error, $this->$conn->errno);
    }

    /** A positive affected-row count only proves a committed write on this autocommit connection. */
    public function publicationWritesWereAutocommitted(): bool
    {
        if ($this->begin || !$this->master) {
            return false;
        }
        try {
            $result = @$this->master->query('SELECT @@SESSION.autocommit');
            if (!$result) {
                return false;
            }
            try {
                return (int) ($result->fetch_row()[0] ?? 0) === 1;
            } finally {
                $result->free();
            }
        } catch (\Throwable $error) {
            return false;
        }
    }
}

function sh_chapter_run_publish_job($dsql, $time)
{
    $published = array();
    $validTime = sh_chapter_valid_appointment_time_sql();
    $publication = sh_chapter_publication_ready($dsql) ? ",first_published_at=coalesce(first_published_at,'$time')" : '';
    $updated = sh_article_updated_at_ready($dsql) ? ",updated_at='$time'" : '';
    // 走写库。单章失败后当前轮继续，下一轮仍从库中读取该条记录。
    $rows = $dsql->query("select q.xid,a.status from ay_member_add_update q left join ay_article a on a.xid=q.xid
        where a.status in(1,3) or a.xid is null
        group by q.xid,a.status
        having a.status is null or a.status=1 or (max(q.update_time)<='$time' and min($validTime)=1)
        order by q.xid");
    // PHP 7.4/mysqlnd 在严格模式下可能把同连接的写入错误再次抛给 fetch_assoc()。
    $candidates = array();
    while ($row = $rows->fetch_assoc()) {
        $candidates[(int) $row['xid']] = (int) $row['status'];
    }
    $rows->free();
    foreach ($candidates as $xid => $status) {
        try {
            if ($status === 3 && $dsql->amd("update ay_article set status=1$publication$updated where xid=$xid and status=3 and (
                select max(q.update_time) from ay_member_add_update q where q.xid=$xid
                having min($validTime)=1
            )<='$time' limit 1")) {
                $published[] = $xid;
            }
            sh_chapter_clear_finished_appointments($dsql, $xid);
        } catch (\mysqli_sql_exception $e) {
            error_log('定时章节处理失败 xid='.$xid.'，MySQL 错误码 '.$e->getCode());
        }
    }
    return $published;
}
