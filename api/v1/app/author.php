<?php
/** Authenticated native author workspace. Never invokes WAP form handlers. */
defined('IS_INDEX') || exit('Forbidden');
class AppApiAuthorException extends RuntimeException {}
function app_api_author_error($code, $message) { throw new AppApiAuthorException($message, $code); }

function app_api_author_header_token()
{
    // Author credentials never fall back to request parameters or cookies.
    $authorization = trim($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '', " \t");
    if (preg_match('/\ABearer[ \t]+([^\x00-\x20\x7f]+)\z/i', $authorization, $matches)) return $matches[1];
    $token = trim($_SERVER['HTTP_X_TOKEN'] ?? '', " \t");
    return preg_match('/\A[^\x00-\x20\x7f]+\z/', $token) ? $token : '';
}

function app_api_author_current_user()
{
    $token = app_api_author_header_token();
    if ($token === '') app_api_author_error(401, '请先登录');
    // The DB driver checks a legacy session setting. Do not start or bind a
    // browser session just to verify an App token.
    if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = array();
    $hash = app_api_token_hash($token);
    $member = app_api_author_one("select t.id as token_id,t.expire_time,t.last_time,m.ucode,m.sign,m.status
        from ay_app_token t inner join ay_member m on m.id=t.uid and m.ucode=t.ucode
        where t.token_hash='$hash' limit 1");
    $now = time();
    if (!$member || (int) $member['status'] !== 1 || strtotime($member['expire_time']) < $now) {
        app_api_author_error(401, '请先登录');
    }
    if (strtotime($member['last_time']) < $now - 300) {
        $last = date('Y-m-d H:i:s', $now);
        $cutoff = date('Y-m-d H:i:s', $now - 300);
        $expires = date('Y-m-d H:i:s', $now + 86400 * 30);
        $tokenId = (int) $member['token_id'];
        app_api_author_query("update ay_app_token set last_time='$last',expire_time='$expires'
            where id=$tokenId and token_hash='$hash' and last_time<'$cutoff' and expire_time>='$last' limit 1");
    }
    return $member;
}

function app_api_author_run($handler, $write = false)
{
    $transaction = false;
    try {
        $user = app_api_author_current_user();
        // member.fun.php initializes legacy route globals: include only after authenticating an author request.
        require_once ROOT_PATH . '/include/member/include/member.fun.php';
        require_once ROOT_PATH . '/include/member/include/author-analytics.fun.php';
        require_once ROOT_PATH . '/wap/include/reader-ui.fun.php';
        $uid = author_object_id($user['ucode']);
        if (!$uid) app_api_author_error(401, '请先登录');
        if ($write) { app_api_author_query('START TRANSACTION'); $transaction = true; }
        $data = $handler($uid, $user);
        if ($transaction) { app_api_author_query('COMMIT'); $transaction = false; }
    } catch (Throwable $e) {
        if ($transaction) { try { app_api_author_query('ROLLBACK'); } catch (Throwable $ignored) {} }
        if ($e instanceof AppApiAuthorException) app_api_fail($e->getCode(), $e->getMessage());
        error_log('App author API failed: ' . get_class($e));
        app_api_fail(500, '操作失败，请稍后重试');
    }
    app_api_ok($data);
}
function app_api_author_query($sql)
{
    global $dsql;
    return $dsql->query($sql, 'master', null, true);
}
function app_api_author_one($sql)
{
    $result = app_api_author_query($sql);
    $row = $result->fetch_assoc();
    $result->free();
    return $row ?: array();
}
function app_api_author_id($raw, $name, $optional = false)
{
    if ($optional && ($raw === 0 || $raw === '0')) return 0;
    $id = author_object_id($raw);
    if (!$id) app_api_author_error(400, $name . '无效');
    return $id;
}
function app_api_author_string($raw, $name, $limit, $required = true, $multiline = false)
{
    if (!is_string($raw) || strlen($raw) > $limit * 4 || !mb_check_encoding($raw, 'UTF-8')) {
        app_api_author_error(400, $name . '格式有误或超过长度限制');
    }
    $value = trim(str_replace(array("\r\n", "\r"), "\n", $raw));
    if (preg_match($multiline ? '/[\x00-\x08\x0b-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value)
        || mb_strlen($value, 'UTF-8') > $limit || ($required && !preg_match('/\S/u', $value))) {
        app_api_author_error(400, $name . '为空、格式有误或超过' . $limit . '字');
    }
    return $value;
}
function app_api_author_store_metadata($value)
{
    return strtr($value, APP_API_LITERAL_METADATA_ENTITIES);
}

// Only chapter bodies pass through the legacy URL/cache and HTML parser.
function app_api_author_store_chapter_body($value)
{
    $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Numeric angle entities avoid the legacy editor interpreting &lt;br&gt; as a break.
    $value = preg_replace_callback('/http/i', function ($match) {
        return '&#' . ord($match[0][0]) . ';' . substr($match[0], 1);
    }, $value);
    $value = str_replace(array('{', '697img', '&lt;', '&gt;'), array('&#123;', '&#54;97img', '&#60;', '&#62;'), $value);
    $value = str_replace('/', '&#47;', $value);
    while (in_array(strlen($value), array(35, 46, 48), true)) $value .= "\n";
    return $value;
}
// Some installations still use narrow VARCHAR/TEXT columns and MySQL's
// non-strict mode. Reject overflow before the driver can silently truncate it.
function app_api_author_checked_storage($table, $field, $stored, $label)
{
    $column = app_api_author_one("show columns from $table where Field='$field'");
    $type = strtolower($column['Type'] ?? '');
    if (preg_match('/^(?:var)?char\((\d+)\)/', $type, $matches)) {
        $maximum = (int) $matches[1];
        if (mb_strlen($stored, 'UTF-8') > $maximum) app_api_author_error(400, "$label 超过存储长度限制（$maximum 字符）");
    } else {
        $limits = array('tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295);
        if (isset($limits[$type]) && strlen($stored) > $limits[$type]) app_api_author_error(400, "$label 超过存储大小限制");
    }
    return author_sql_text($stored);
}
function app_api_author_display_text($value)
{
    return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
function app_api_author_can_write($uid)
{
    $member = app_api_author_one("select ucode,sign,nickname,autologin,status from ay_member where ucode=$uid limit 1 for update");
    if (!$member || (int) $member['status'] !== 1) app_api_author_error(401, '请先登录');
    if (!empty($member['autologin'])) app_api_author_error(403, '游客禁止发布！');
    return $member;
}
function app_api_author_owned_book($uid, $id, $lock = false)
{
    $row = app_api_author_one("select c.*,(select count(*) from ay_article a where a.id=c.id) as chapter_count
        from ay_content c where c.id=$id and c.uid=$uid and c.mcode=18 limit 1" . ($lock ? ' for update' : ''));
    if (!$row) app_api_author_error(404, '作品不存在或无权访问');
    return $row;
}
function app_api_author_book_card($row, $sign)
{
    global $dsql;
    static $directory;
    if ($directory === null) $directory = sh_reader_directory();
    $editor = $directory['editors'][(int) ($row['ucode'] ?? 0)] ?? array();
    return array('id' => (int) $row['id'], 'title' => app_api_author_display_text($row['title']),
        'description' => app_api_author_display_text($row['description'] ?? ''), 'ico' => app_api_cover($row['ico'] ?? ''),
        'status' => (int) $row['status'], 'update_time' => (string) ($row['update_time'] ?? ''),
        'author' => app_api_author_display_text($row['author'] ?? ''), 'editor_name' => sh_reader_text($editor['name'] ?? ''),
        'chapter_count' => (int) ($row['chapter_count'] ?? 0), 'word_count' => max(0, (int) ($row['subscode'] ?? 0)),
        'scode' => (int) $row['scode'], 'subtitle' => (int) ($row['subtitle'] ?? 0),
        'tags' => app_api_author_display_text($row['tags'] ?? ''),
        'signed' => sh_book_contract_is_signed($dsql, (int) $row['id'], $sign));
}
function app_api_author_overview()
{
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 请求');
    app_api_author_run(function ($uid, $user) {
        $result = app_api_author_query("select c.*,(select count(*) from ay_article a where a.id=c.id) as chapter_count
            from ay_content c where c.uid=$uid and c.mcode=18 order by c.update_time desc,c.id desc");
        $books = array();
        $stats = array('book_count' => 0, 'chapter_count' => 0, 'word_count' => 0);
        while ($row = $result->fetch_assoc()) {
            $card = app_api_author_book_card($row, $user['sign']);
            $books[] = $card;
            $stats['book_count']++;
            $stats['chapter_count'] += $card['chapter_count'];
            $stats['word_count'] += $card['word_count'];
        }
        $result->free();
        $result = app_api_author_query("select scode,pcode,name from ay_content_sort where status=1 and mcode=18 order by sorting asc,id asc");
        $categories = array();
        while ($row = $result->fetch_assoc()) $categories[] = array('id' => (int) $row['scode'], 'parent_id' => (int) $row['pcode'], 'name' => app_api_author_display_text($row['name']));
        $result->free();
        return array('books' => $books, 'stats' => $stats, 'categories' => $categories);
    });
}
function app_api_author_book()
{
    if (app_api_method() === 'POST') app_api_author_run('app_api_author_save_book', true);
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 或 POST 请求');
    app_api_author_run(function ($uid, $user) {
        global $dsql;
        $id = app_api_author_id(app_api_input('book_id'), '作品ID');
        $book = app_api_author_book_card(app_api_author_owned_book($uid, $id), $user['sign']);
        $updated = sh_article_updated_at_ready($dsql) ? 'a.updated_at' : 'null as updated_at';
        $result = app_api_author_query("select a.xid,a.id,a.xtitle,a.status,a.content,$updated,
            (select max(q.update_time) from ay_member_add_update q where q.xid=a.xid) as scheduled_at
            from ay_article a inner join ay_content c on c.id=a.id where a.id=$id and c.uid=$uid order by a.xid desc");
        $book['chapters'] = array();
        while ($row = $result->fetch_assoc()) $book['chapters'][] = app_api_author_chapter_card($row);
        $result->free();
        return $book;
    });
}
function app_api_author_book_category($body, $book)
{
    $current = (int) ($book['scode'] ?? 0);
    if ($book && !array_key_exists('scode', $body)) return $current;
    $scode = app_api_author_id($body['scode'] ?? null, '栏目ID', $book && $current === 0);
    if ($book && $scode === $current) return $current;
    if (!app_api_author_one("select s.scode from ay_content_sort s where s.scode=$scode and s.status=1 and s.mcode=18
        and not exists (select 1 from ay_content_sort child where child.pcode=s.scode and child.status=1 and child.mcode=18) limit 1")) {
        app_api_author_error(400, '请选择可发布作品的末级栏目');
    }
    return $scode;
}
function app_api_author_save_book($uid)
{
    global $dsql;
    $body = app_api_body();
    $id = app_api_author_id(array_key_exists('book_id', $body) ? $body['book_id'] : 0, '作品ID', true);
    $book = $id ? app_api_author_owned_book($uid, $id, true) : array();
    $member = app_api_author_can_write($uid);
    $title = app_api_author_string($body['title'] ?? null, '作品标题', 100);
    $description = app_api_author_string($body['description'] ?? null, '作品简介', 2000, true, true);
    $scode = app_api_author_book_category($body, $book);
    $subtitle = $body['subtitle'] ?? ($book['subtitle'] ?? 0);
    if (!in_array($subtitle, array(0, 1, '0', '1'), true)) app_api_author_error(400, '作品连载状态无效');
    $subtitle = (int) $subtitle;
    $tags = app_api_author_string($body['tags'] ?? app_api_author_display_text($book['tags'] ?? ''), '作品标签', 500, false);
    $tags = implode(',', array_filter(array_map('trim', explode(',', str_replace('，', ',', $tags))), 'strlen'));
    $sqlTitle = app_api_author_checked_storage('ay_content', 'title', app_api_author_store_metadata($title), '作品标题');
    $sqlDescription = app_api_author_checked_storage('ay_content', 'description', app_api_author_store_metadata($description), '作品简介');
    $sqlTags = app_api_author_checked_storage('ay_content', 'tags', app_api_author_store_metadata($tags), '作品标签');
    $now = get_datetime();
    if ($id) {
        $dsql->amd("update ay_content set scode=$scode,title=$sqlTitle,description=$sqlDescription,status=2,subtitle=$subtitle,tags=$sqlTags,update_time='$now'
            where id=$id and uid=$uid and mcode=18 limit 1", null, true);
    } else {
        $pending = app_api_author_one("select count(*) as total from ay_content where uid=$uid and status in(0,2)");
        if ((int) $pending['total'] >= 5) app_api_author_error(409, '您有5部或更多作品待审或待处理，暂不能发布新作品');
        require_once ROOT_PATH . '/include/py.php';
        $filename = substr(py($title), 0, 60);
        $sqlFilename = author_sql_text($filename);
        if (app_api_author_one("select id from ay_content where filename=$sqlFilename limit 1")) $sqlFilename = author_sql_text($filename . bin2hex(random_bytes(5)));
        $sqlAuthor = author_sql_text($member['nickname'] ?? '');
        if (!$dsql->amd("insert into ay_content (acode,scode,title,titlecolor,author,source,date,content,description,sorting,status,create_time,update_time,gtype,uid,mcode,subtitle,filename,tags)
            values ('cn',$scode,$sqlTitle,'#333333',$sqlAuthor,'','$now','',$sqlDescription,255,2,'$now','$now',4,$uid,18,$subtitle,$sqlFilename,$sqlTags)", null, true)) app_api_author_error(500, '发布作品失败');
        $id = (int) $dsql->insertId();
        $dsql->amd("update ay_member set sign=1 where ucode=$uid and sign=0 limit 1", null, true);
    }
    return app_api_author_book_card(app_api_author_owned_book($uid, $id), $member['sign']);
}
function app_api_author_chapter_card($row)
{
    return array('id' => (int) $row['xid'], 'title' => app_api_author_display_text($row['xtitle']), 'status' => (int) $row['status'],
        'words' => (int) $row['status'] === 4 ? 0 : app_api_author_chapter_words($row['content']),
        'update_time' => (string) ($row['updated_at'] ?? ''), 'scheduled_at' => (string) ($row['scheduled_at'] ?? ''));
}
function app_api_author_owned_chapter($uid, $id, $xid, $lock = false)
{
    global $dsql;
    $updated = sh_article_updated_at_ready($dsql) ? 'a.updated_at' : 'null as updated_at';
    $row = app_api_author_one("select a.xid,a.id,a.xtitle,a.content,a.author_say,a.status,$updated,
        (select max(q.update_time) from ay_member_add_update q where q.xid=a.xid) as scheduled_at
        from ay_article a inner join ay_content c on c.id=a.id where a.xid=$xid and a.id=$id and c.uid=$uid limit 1" . ($lock ? ' for update' : ''));
    if (!$row) app_api_author_error(404, '章节不存在或无权访问');
    return $row;
}
// Recognize legacy references without looking up their targets. The stored
// reference itself is not proof that the target belongs to this work.
function app_api_author_inline_chapter($value)
{
    $reference = trim($value);
    return !in_array(strlen($value), array(35, 46, 48), true)
        && strpos($value, '{697}') === false
        && !preg_match('~\A(?:(?:[a-z][a-z0-9+.-]*:)?//|https?:)~i', $reference)
        && !preg_match('~\A[0-9]{4}(?:/[0-9]{1,2}){1,3}/[a-f0-9]{32}\z~i', $reference);
}

function app_api_author_chapter_body($value)
{
    $value = (string) $value;
    if (!app_api_author_inline_chapter($value) || !mb_check_encoding($value, 'UTF-8')) {
        app_api_author_error(409, '非本地纯文本章节正文暂不可编辑');
    }
    return trim(author_chapter_editor_text(author_chapter_editor_html($value)));
}

function app_api_author_chapter_words($value)
{
    $value = (string) $value;
    if (!app_api_author_inline_chapter($value) || !mb_check_encoding($value, 'UTF-8')) return null;
    return author_chapter_length($value);
}

// The caller holds the work row lock. When older chapters use references,
// preserve the existing total and apply only the caller's known delta.
function app_api_author_book_words($uid, $bookId, $fallback)
{
    $result = app_api_author_query("select a.content from ay_article a inner join ay_content c on c.id=a.id
        where a.id=$bookId and c.uid=$uid and a.status in(0,1,2,3)");
    $total = 0;
    while ($row = $result->fetch_assoc()) {
        $words = app_api_author_chapter_words($row['content']);
        if ($words === null) {
            $total = $fallback;
            break;
        }
        $total += $words;
    }
    $result->free();
    return max(0, $total);
}
function app_api_author_chapter_detail($row)
{
    $card = app_api_author_chapter_card($row);
    $card['book_id'] = (int) $row['id'];
    $card['content'] = app_api_author_chapter_body($row['content']);
    $card['author_say'] = app_api_author_display_text($row['author_say'] ?? '');
    return $card;
}
function app_api_author_chapter()
{
    if (app_api_method() === 'POST') app_api_author_run('app_api_author_save_chapter', true);
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 或 POST 请求');
    app_api_author_run(function ($uid) {
        $id = app_api_author_id(app_api_input('book_id'), '作品ID');
        $xid = app_api_author_id(app_api_input('chapter_id'), '章节ID');
        app_api_author_owned_book($uid, $id);
        return app_api_author_chapter_detail(app_api_author_owned_chapter($uid, $id, $xid));
    });
}
function app_api_author_save_chapter($uid)
{
    global $dsql;
    $body = app_api_body();
    $id = app_api_author_id($body['book_id'] ?? null, '作品ID');
    $xid = app_api_author_id(array_key_exists('chapter_id', $body) ? $body['chapter_id'] : 0, '章节ID', true);
    $book = app_api_author_owned_book($uid, $id, true);
    $member = app_api_author_can_write($uid);
    $chapter = $xid ? app_api_author_owned_chapter($uid, $id, $xid, true) : array();
    $title = app_api_author_string($body['title'] ?? null, '章节标题', 100);
    $content = app_api_author_string($body['content'] ?? null, '章节正文', 50000, true, true);
    $say = app_api_author_string($body['author_say'] ?? app_api_author_display_text($chapter['author_say'] ?? ''), '作者的话', 500, false, true);
    $sqlTitle = app_api_author_checked_storage('ay_article', 'xtitle', app_api_author_store_metadata($title), '章节标题');
    $stored = app_api_author_store_chapter_body($content);
    $sqlContent = app_api_author_checked_storage('ay_article', 'content', $stored, '章节正文');
    $sqlSay = app_api_author_checked_storage('ay_article', 'author_say', app_api_author_store_metadata($say), '作者的话');
    $words = author_chapter_length($stored);
    if (!$words) app_api_author_error(400, '章节正文不能为空');
    $now = get_datetime();
    $scheduled = '';
    $scheduleSubmitted = array_key_exists('scheduled_at', $body);
    if ($scheduleSubmitted) {
        $scheduled = sh_chapter_parse_appointment_time($body['scheduled_at']);
        if (!$scheduled || $scheduled <= $now) app_api_author_error(400, '预约时间必须是有效的未来时间');
    }
    if (app_api_author_one("select xid from ay_article where id=$id and xtitle=$sqlTitle and xid<>$xid limit 1")) app_api_author_error(409, '已存在相同标题');
    $signed = sh_book_contract_is_signed($dsql, $id, $member['sign'], true);
    $publicationReady = sh_chapter_publication_ready($dsql);
    $updatedReady = sh_article_updated_at_ready($dsql);
    $previousWords = $xid && (int) $chapter['status'] !== 4 ? app_api_author_chapter_words($chapter['content']) : 0;
    if (!$xid) {
        $status = $scheduled !== '' ? 4 : ($signed ? 1 : 2);
        $columns = $values = '';
        if ($status === 1 && $publicationReady) { $columns .= ',first_published_at'; $values .= ",'$now'"; }
        if ($updatedReady) { $columns .= ',updated_at'; $values .= ",'$now'"; }
        if (sh_author_writing_ready($dsql)) { $columns .= ',writing_submitted_at,writing_words'; $values .= ",'$now',$words"; }
        if (!$dsql->amd("insert into ay_article (id,xtitle,content,sorting,status,pmk,wmk,ts,errid,cjid,author_say$columns)
            select id,$sqlTitle,$sqlContent,255,$status,0,0,0,0,0,$sqlSay$values from ay_content where id=$id and uid=$uid", null, true)) app_api_author_error(500, '发布章节失败');
        $xid = (int) $dsql->insertId();
        if ($scheduled !== '') {
            $appointmentStatus = $signed ? 3 : 2;
            $sqlSchedule = author_sql_text($scheduled);
            if (!$dsql->amd("insert into ay_member_add_update (xid,update_time) values ($xid,$sqlSchedule)", null, true)
                || !$dsql->amd("update ay_article a inner join ay_content c on c.id=a.id set a.status=$appointmentStatus where a.xid=$xid and a.id=$id and a.status=4 and c.uid=$uid", null, true)) app_api_author_error(500, '预约发布失败，请稍后重试');
        }
        $monthly = explode(',', (string) ($book['num_zs_month'] ?? ''));
        $month = date('Y-m');
        $monthlyWords = (($monthly[1] ?? '') === $month ? (int) $monthly[0] : 0) + $words;
        $dsql->amd("update ay_content set num_zs_month='$monthlyWords,$month' where id=$id and uid=$uid limit 1", null, true);
    } else {
        $guard = sh_chapter_status_change_guard_sql('a');
        $validTime = sh_chapter_valid_appointment_time_sql();
        $status = "case when a.status=4 then 4 else 2 end";
        if ($signed) $status = "case when a.status=4 then 4 when exists (select 1 from ay_member_add_update q where q.xid=a.xid and q.update_time>'$now' and ($validTime)=1) then 3 else 1 end";
        $from = 'ay_article a inner join ay_content c on c.id=a.id';
        $target = "a.xid=$xid and a.id=$id and c.uid=$uid and (a.status=4 or $guard)";
        $scheduleSet = '';
        if ($scheduleSubmitted) {
            $appointments = app_api_author_query("select idx,update_time from ay_member_add_update where xid=$xid for update");
            $appointment = $appointments->num_rows === 1 ? $appointments->fetch_assoc() : null;
            $appointments->free();
            if (!$appointment || !sh_chapter_appointment_editable($chapter['status'], $appointment['update_time'], $now)) app_api_author_error(409, '当前章节没有唯一可修改的未来预约');
            $idx = (int) $appointment['idx'];
            $oldSchedule = author_sql_text($appointment['update_time']);
            $from .= ' inner join ay_member_add_update q on q.xid=a.xid';
            $target = "a.xid=$xid and a.id=$id and c.uid=$uid and a.status in(2,3) and q.idx=$idx and q.update_time=$oldSchedule and q.update_time>'$now' and ($validTime)=1";
            $status = $signed ? '3' : '2';
            $scheduleSet = ',q.update_time=' . author_sql_text($scheduled);
        }
        $publication = $signed && $publicationReady ? "a.first_published_at=case when a.status<>1 and ($status)=1 then coalesce(a.first_published_at,'$now') else a.first_published_at end," : '';
        $updated = $updatedReady ? "a.updated_at='$now'," : '';
        $sql = "update $from set a.xtitle=$sqlTitle,a.content=$sqlContent,a.author_say=$sqlSay,{$publication}{$updated}a.status=$status,a.pmk=0,a.wmk=0,a.ts=0,a.errid=0,a.cjid=0$scheduleSet where $target";
        $changed = $dsql->amd($sql, null, true);
        if (!$changed && !$scheduleSubmitted) {
            $dsql->amd("delete q from ay_member_add_update q inner join ay_article a on a.xid=q.xid inner join ay_content c on c.id=a.id where a.xid=$xid and a.id=$id and c.uid=$uid and a.status=1", null, true);
            $changed = $dsql->amd($sql, null, true);
        }
        if (!$changed && !app_api_author_one("select a.xid from $from where $target")) app_api_author_error(409, '章节不能修改，请检查预约发布状态');
    }
    $saved = app_api_author_owned_chapter($uid, $id, $xid);
    $newWords = (int) $saved['status'] === 4 ? 0 : $words;
    $fallback = (int) ($book['subscode'] ?? 0) + ($previousWords === null ? 0 : $newWords - $previousWords);
    $bookWords = app_api_author_book_words($uid, $id, $fallback);
    $dsql->amd("update ay_content set subscode=$bookWords,update_time='$now' where id=$id and uid=$uid limit 1", null, true);
    $dsql->amd("update ay_member set sign=1 where ucode=$uid and sign=0 limit 1", null, true);
    return app_api_author_chapter_detail($saved);
}
function app_api_author_chapter_delete()
{
    app_api_require_post();
    app_api_author_run(function ($uid) {
        global $dsql;
        $body = app_api_body();
        $id = app_api_author_id($body['book_id'] ?? null, '作品ID');
        $raw = $body['chapter_ids'] ?? null;
        if (!is_array($raw) || !$raw || array_keys($raw) !== range(0, count($raw)-1) || count($raw) > 100) app_api_author_error(400, '请选择1至100个章节');
        $ids = array();
        foreach ($raw as $value) $ids[] = app_api_author_id($value, '章节ID');
        $ids = array_values(array_unique($ids));
        $idSql = implode(',', $ids);
        $book = app_api_author_owned_book($uid, $id, true);
        app_api_author_can_write($uid);
        $rows = app_api_author_query("select a.xid,a.content,a.status from ay_article a inner join ay_content c on c.id=a.id where a.id=$id and a.xid in($idSql) and c.uid=$uid for update");
        if ($rows->num_rows !== count($ids)) { $rows->free(); app_api_author_error(404, '章节不存在或无权访问'); }
        $removedWords = 0;
        while ($row = $rows->fetch_assoc()) if ((int) $row['status'] !== 4) $removedWords += app_api_author_chapter_words($row['content']) ?? 0;
        $rows->free();
        $deleted = $dsql->amd("delete a from ay_article a inner join ay_content c on c.id=a.id where a.id=$id and a.xid in($idSql) and c.uid=$uid", null, true);
        if ($deleted !== count($ids)) app_api_author_error(409, '章节状态已变化，请刷新后重试');
        $dsql->amd("delete q from ay_member_add_update q left join ay_article a on a.xid=q.xid where q.xid in($idSql) and a.xid is null", null, true);
        $bookWords = app_api_author_book_words($uid, $id, (int) ($book['subscode'] ?? 0) - $removedWords);
        $now = get_datetime();
        $dsql->amd("update ay_content set subscode=$bookWords,update_time='$now' where id=$id and uid=$uid limit 1", null, true);
        return array('deleted' => $deleted, 'book_id' => $id);
    }, true);
}
