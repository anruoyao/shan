<?php

function sh_reading_progress_int($value, $min = 0, $max = 4294967295)
{
    if (!is_int($value) && !is_string($value)) {
        return false;
    }
    return filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => $min, 'max_range' => $max)));
}

function sh_reading_progress_now()
{
    return (int) floor(microtime(true) * 1000);
}

function sh_reading_progress_row($dsql, $sql)
{
    $result = $dsql->query($sql, 'master');
    $row = $result->fetch_assoc();
    $result->free();
    return $row;
}

function sh_reading_progress_ready($dsql)
{
    return (bool) sh_reading_progress_row($dsql, "select 1 from information_schema.TABLES
        where TABLE_SCHEMA=database() and TABLE_NAME='ay_reading_progress' and TABLE_TYPE='BASE TABLE'");
}

function sh_reading_progress_legacy($dsql, $uid)
{
    $row = sh_reading_progress_row($dsql, "select www_669977_net_look from ay_member_data where uid=$uid limit 1");
    $history = array();
    foreach (explode(',', (string) ($row['www_669977_net_look'] ?? '')) as $entry) {
        if (preg_match('/^([1-9][0-9]{0,9})-([1-9][0-9]{0,9})$/D', trim($entry), $match)) {
            $bookId = sh_reading_progress_int($match[1], 1);
            $xid = sh_reading_progress_int($match[2], 1);
            if ($bookId && $xid && !isset($history[$bookId])) {
                $history[$bookId] = $xid;
            }
        }
    }
    return $history;
}

function sh_reading_progress_chapter_url_template($xid, $url = null)
{
    $xid = (int) $xid;
    $url = $url ?? pbcode('article', $xid);
    // 只替换末尾的章节编号，保留作品路径及 PC/WAP 前缀。
    return preg_replace('~(?<=/)' . $xid . '(?=(?:\.html)?/?$)~', '{chapter}', $url);
}

function sh_reading_progress_chapter_exists($dsql, $bookId, $xid)
{
    return $xid === 0 || (bool) sh_reading_progress_row($dsql,
        "select xid from ay_article where xid=$xid and id=$bookId and status=1 limit 1");
}

function sh_reading_progress_get($dsql, $uid, $bookId)
{
    $row = sh_reading_progress_row($dsql, "select max(case when book_id=$bookId then chapter_id end) as chapter_id,
            max(case when book_id=$bookId then text_offset end) as text_offset,
            max(case when book_id=$bookId then updated_at end) as updated_at,
            max(case when book_id=0 then updated_at end) as cleared_at
        from ay_reading_progress where ucode=$uid and book_id in (0,$bookId)");
    $updatedAt = (int) $row['updated_at'];
    $clearedAt = (int) $row['cleared_at'];
    if ($updatedAt > $clearedAt && $row['chapter_id'] !== null) {
        $xid = (int) $row['chapter_id'];
        if (sh_reading_progress_chapter_exists($dsql, $bookId, $xid)) {
            return array('progress' => array('book_id' => $bookId, 'chapter_id' => $xid,
                'offset' => (int) $row['text_offset'], 'updated_at' => $updatedAt));
        }
    }
    if ($updatedAt || $clearedAt) {
        return array('progress' => null, 'deleted_at' => max($updatedAt, $clearedAt));
    }

    // 旧历史只有章节编号。以版本 0 返回，真正阅读后再写入精确进度。
    $history = sh_reading_progress_legacy($dsql, $uid);
    $xid = $history[$bookId] ?? 0;
    return array('progress' => $xid && sh_reading_progress_chapter_exists($dsql, $bookId, $xid)
        ? array('book_id' => $bookId, 'chapter_id' => $xid, 'offset' => 0, 'updated_at' => 0)
        : null);
}

function sh_reading_progress_save($dsql, $uid, $bookId, $chapterId, $offset, $updatedAt)
{
    // 同一账号作品的写入由唯一键串行化。先更新位置，再更新版本。
    $dsql->amd("insert into ay_reading_progress (ucode,book_id,chapter_id,text_offset,updated_at)
        values ($uid,$bookId,$chapterId,$offset,$updatedAt)
        on duplicate key update
            chapter_id=if(values(updated_at)>updated_at,values(chapter_id),chapter_id),
            text_offset=if(values(updated_at)>updated_at,values(text_offset),text_offset),
            updated_at=greatest(updated_at,values(updated_at))");
}

function sh_reading_progress_forget($dsql, $uid, $bookId)
{
    // book_id=0 是整份历史的清理标记，也能拦截尚未上传的其他作品。
    $now = sh_reading_progress_now();
    if ($bookId === 0) {
        $row = sh_reading_progress_row($dsql, "select max(updated_at) as latest from ay_reading_progress where ucode=$uid");
        $now = max($now, (int) $row['latest']);
    }
    $dsql->amd("insert into ay_reading_progress (ucode,book_id,chapter_id,text_offset,updated_at)
        values ($uid,$bookId,null,0,$now)
        on duplicate key update chapter_id=null,text_offset=0,updated_at=greatest(updated_at,values(updated_at))");
}

function sh_reading_progress_history($dsql, $uid)
{
    if (!sh_reading_progress_ready($dsql)) {
        return sh_reading_progress_legacy($dsql, $uid);
    }
    $cutoff = sh_reading_progress_row($dsql, "select updated_at from ay_reading_progress where ucode=$uid and book_id=0");
    $clearedAt = (int) ($cutoff['updated_at'] ?? 0);
    $legacy = $clearedAt ? array() : sh_reading_progress_legacy($dsql, $uid);
    $history = array();
    $rows = $dsql->query("select p.book_id,a.xid from ay_reading_progress p
        left join ay_article a on a.xid=p.chapter_id and a.id=p.book_id and a.status=1
        where p.ucode=$uid and p.book_id>0 and p.updated_at>$clearedAt
        order by p.updated_at desc,p.book_id desc", 'master');
    while ($row = $rows->fetch_assoc()) {
        $bookId = (int) $row['book_id'];
        unset($legacy[$bookId]);
        if ($row['xid'] !== null) {
            $history[$bookId] = (int) $row['xid'];
        }
    }
    $rows->free();
    return $history + $legacy;
}

function sh_reading_progress_request($dsql, $uid)
{
    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求');
    }
    $owner = app_api_input('expected_owner', app_api_input('owner', null));
    if ($uid <= 0 || ($owner !== null && sh_reading_progress_int($owner, 1) !== $uid)) {
        app_api_fail(401, '登录状态已变更');
    }
    $bookId = sh_reading_progress_int(app_api_input('book_id'), 1);
    if ($bookId === false) {
        app_api_fail(400, '作品参数有误');
    }
    if (!sh_reading_progress_ready($dsql)) {
        app_api_fail(503, '阅读进度同步暂不可用');
    }
    if (!sh_reading_progress_row($dsql, "select id from ay_content where status=1 and id=$bookId limit 1")) {
        app_api_fail(404, '作品不存在');
    }
    if ($method === 'POST') {
        $xid = sh_reading_progress_int(app_api_input('chapter_id'));
        $offset = sh_reading_progress_int(app_api_input('offset'), 0, 10000000);
        $updatedAt = sh_reading_progress_int(app_api_input('updated_at'), 1, sh_reading_progress_now() + 300000);
        if ($xid === false || $offset === false || $updatedAt === false || ($xid === 0 && $offset !== 0)) {
            app_api_fail(400, '阅读进度参数有误');
        }
        if (!sh_reading_progress_chapter_exists($dsql, $bookId, $xid)) {
            app_api_fail(404, '章节不存在');
        }
        sh_reading_progress_save($dsql, $uid, $bookId, $xid, $offset, $updatedAt);
    }
    app_api_ok(sh_reading_progress_get($dsql, $uid, $bookId));
}
