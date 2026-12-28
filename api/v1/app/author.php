<?php
/** Authenticated native author workspace. Never invokes WAP form handlers. */
defined('IS_INDEX') || exit('Forbidden');
require_once ROOT_PATH . '/include/book-description.fun.php';
class AppApiAuthorException extends RuntimeException {}
function app_api_author_error($code, $message) { throw new AppApiAuthorException($message, $code); }

function app_api_author_private_headers(): void
{
    if (headers_sent()) return;
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Vary: Authorization, X-Token');
}

function app_api_author_file_path_is_owned(string $path): bool
{
    return preg_match('~\A/uploads/author/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\.(?:jpg|png|webp)\z~', $path) === 1
        || preg_match('~\A/uploads/thumb/characters/[0-9]+/[a-f0-9]{32}\.png\z~', $path) === 1;
}

function app_api_author_schedule_file_cleanup($path, bool $afterCommit): void
{
    if (!is_string($path) || !app_api_author_file_path_is_owned($path)) return;
    $key = $afterCommit ? 'app_api_author_commit_files' : 'app_api_author_abort_files';
    if (!isset($GLOBALS[$key]) || !is_array($GLOBALS[$key])) $GLOBALS[$key] = array();
    $GLOBALS[$key][$path] = true;
}

function app_api_author_cleanup_files(string $key): void
{
    foreach (array_keys((array) ($GLOBALS[$key] ?? array())) as $path) {
        if (app_api_author_file_path_is_owned($path)) @unlink(ROOT_PATH . $path);
    }
    $GLOBALS[$key] = array();
}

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
    $member = app_api_author_one("select t.id as token_id,t.expire_time,t.last_time,m.ucode,m.nickname,m.sign,m.status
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

// Never serialize author-entered long-form text to the audit store. A digest
// and byte count are enough to distinguish revisions without retaining prose.
function app_api_author_audit_body_summary($value)
{
    $text = (string) $value;
    return array('bytes' => strlen($text), 'sha256' => hash('sha256', $text));
}

function app_api_author_audit_queue($event)
{
    if (!is_array($event)) return;
    if (!isset($GLOBALS['app_api_author_audit_events']) || !is_array($GLOBALS['app_api_author_audit_events'])) {
        $GLOBALS['app_api_author_audit_events'] = array();
    }
    $GLOBALS['app_api_author_audit_events'][] = $event;
}

function app_api_author_audit_flush($uid, $user)
{
    $events = (array) ($GLOBALS['app_api_author_audit_events'] ?? array());
    $GLOBALS['app_api_author_audit_events'] = array();
    $actorId = is_array($user) ? author_object_id($user['ucode'] ?? null) : 0;
    if (!$actorId || $actorId !== (int) $uid) {
        error_log('App author audit skipped: authenticated actor identity mismatch');
        return;
    }
    $actorLabel = is_array($user) ? (string) ($user['nickname'] ?? '') : '';
    foreach ($events as $event) {
        try {
            // These optional actor arguments are trusted server-side token/member
            // data; the helper continues to fix source=legacy_author.
            sh_author_audit_append($event, $actorId, $actorLabel);
        } catch (Throwable $error) {
            error_log('App author audit dispatch failed: ' . get_class($error));
        }
    }
}

function app_api_author_run($handler, $write = false)
{
    app_api_author_private_headers();
    $transaction = false;
    $GLOBALS['app_api_author_commit_files'] = array();
    $GLOBALS['app_api_author_abort_files'] = array();
    $GLOBALS['app_api_author_audit_events'] = array();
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
        // Audit externally only after the business transaction has committed.
        app_api_author_audit_flush($uid, $user);
        app_api_author_cleanup_files('app_api_author_commit_files');
        $GLOBALS['app_api_author_abort_files'] = array();
    } catch (Throwable $e) {
        if ($transaction) { try { app_api_author_query('ROLLBACK'); } catch (Throwable $ignored) {} }
        $GLOBALS['app_api_author_audit_events'] = array();
        app_api_author_cleanup_files('app_api_author_abort_files');
        $GLOBALS['app_api_author_commit_files'] = array();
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
function app_api_author_audit_book_snapshot($book)
{
    if (!$book) return null;
    return array(
        'id' => (int) ($book['id'] ?? 0),
        'title' => app_api_author_display_text($book['title'] ?? ''),
        'status' => (int) ($book['status'] ?? 0),
        'scode' => (int) ($book['scode'] ?? 0),
        'subtitle' => (int) ($book['subtitle'] ?? 0),
        'tags' => app_api_author_display_text($book['tags'] ?? ''),
        'description' => app_api_author_audit_body_summary(sh_book_description_text($book['description'] ?? '', true)),
        'chapter_count' => (int) ($book['chapter_count'] ?? 0),
        'word_count' => max(0, (int) ($book['subscode'] ?? 0)),
    );
}
function app_api_author_audit_chapter_snapshot($chapter)
{
    if (!$chapter) return null;
    return array(
        'id' => (int) ($chapter['xid'] ?? 0),
        'book_id' => (int) ($chapter['id'] ?? 0),
        'title' => app_api_author_display_text($chapter['xtitle'] ?? ''),
        'status' => (int) ($chapter['status'] ?? 0),
        'content' => app_api_author_audit_body_summary($chapter['content'] ?? ''),
        'author_say' => app_api_author_audit_body_summary(app_api_author_display_text($chapter['author_say'] ?? '')),
        'words' => app_api_author_chapter_words($chapter['content'] ?? ''),
    );
}
function app_api_author_audit_character_cards($cards)
{
    $summary = array();
    foreach ((array) $cards as $card) {
        if (!is_array($card)) continue;
        $summary[] = array(
            'name' => (string) ($card['name'] ?? ''),
            'role' => (string) ($card['role'] ?? ''),
            'description' => app_api_author_audit_body_summary($card['description'] ?? ''),
            'avatar_present' => !empty($card['avatar']),
        );
    }
    return $summary;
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
function app_api_author_book_card($row, $sign, $contractState = null)
{
    global $dsql;
    static $directory;
    if ($directory === null) $directory = sh_reader_directory();
    $editor = $directory['editors'][(int) ($row['ucode'] ?? 0)] ?? array();
    if ($contractState === null) {
        $states = author_work_contract_states((int) ($row['uid'] ?? 0), array((int) $row['id']), (int) $sign);
        $contractState = (string) ($states[(int) $row['id']] ?? 'unknown');
    }
    return array('id' => (int) $row['id'], 'title' => app_api_author_display_text($row['title']),
        'description' => sh_book_description_text($row['description'] ?? '', true), 'ico' => app_api_cover($row['ico'] ?? ''),
        'status' => (int) $row['status'], 'update_time' => (string) ($row['update_time'] ?? ''),
        'author' => app_api_author_display_text($row['author'] ?? ''), 'editor_name' => sh_reader_text($editor['name'] ?? ''),
        'chapter_count' => (int) ($row['chapter_count'] ?? 0), 'word_count' => max(0, (int) ($row['subscode'] ?? 0)),
        'scode' => (int) $row['scode'], 'subtitle' => (int) ($row['subtitle'] ?? 0),
        'tags' => app_api_author_display_text($row['tags'] ?? ''),
        'app_channel' => isset($row['app_channel']) ? (int) $row['app_channel'] : 0,
        'signed' => $contractState === 'signed' || $contractState === 'legacy_signed',
        'contract_status' => $contractState);
}
function app_api_author_book_characters($bookId, $book)
{
    global $dsql;
    require_once ROOT_PATH . '/include/book-characters.fun.php';
    if (!sh_book_characters_ready($dsql, 'master')) {
        $book['characters_available'] = false;
        $book['characters_revision'] = 0;
        $book['characters'] = array();
        return $book;
    }
    $editor = sh_book_characters_editor($dsql, (int) $bookId);
    $book['characters_available'] = true;
    $book['characters_revision'] = (int) ($editor['revision'] ?? 0);
    $book['characters'] = array_values((array) ($editor['cards'] ?? array()));
    return $book;
}
// Legacy installations index (status,id,xid), not (id,xid). Supply the leading
// column for range scans, including historical states not known to this App.
function app_api_author_chapter_statuses(): string
{
    $states = array(0, 1, 2, 3, 4);
    $result = app_api_author_query('select distinct status from ay_article');
    while ($row = $result->fetch_assoc()) $states[] = (int) $row['status'];
    $result->free();
    return implode(',', array_unique($states));
}

function app_api_author_chapter_counts(array $bookIds, string $statuses): array
{
    $counts = array();
    foreach (array_chunk($bookIds, 100) as $group) {
        $ids = implode(',', array_map('intval', $group));
        $result = app_api_author_query("select id,count(*) as n from ay_article
            where status in ($statuses) and id in ($ids) group by id");
        while ($row = $result->fetch_assoc()) $counts[(int) $row['id']] = (int) $row['n'];
        $result->free();
    }
    return $counts;
}

function app_api_author_overview()
{
    app_api_author_private_headers();
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 请求');
    app_api_author_run('app_api_author_overview_data');
}

// Read paths need only the card fields, never the work's long-form content.
function app_api_author_book_rows(int $uid, ?int $id = null): array
{
    global $dsql;
    $channel = function_exists('sh_app_channel_column_exists') && sh_app_channel_column_exists($dsql, 'master') ? ',app_channel' : '';
    $scope = $id === null ? 'order by update_time desc,id desc' : "and id=$id limit 1";
    $result = app_api_author_query("select id,uid,ucode,title,description,ico,status,update_time,author,subscode,scode,subtitle,tags$channel
        from ay_content where uid=$uid and mcode=18 $scope");
    $rows = array();
    while ($row = $result->fetch_assoc()) $rows[(int) $row['id']] = $row;
    $result->free();
    if ($id !== null && !$rows) app_api_author_error(404, '作品不存在或无权访问');
    return $rows;
}

function app_api_author_overview_data(int $uid, array $user): array
{
    $rows = app_api_author_book_rows($uid);
    $ids = array_keys($rows);
    $counts = $ids ? app_api_author_chapter_counts($ids, app_api_author_chapter_statuses()) : array();
    $contracts = author_work_contract_states($uid, $ids, $user['sign']);
    $books = array();
    $stats = array('book_count' => count($ids), 'chapter_count' => 0, 'word_count' => 0);
    foreach ($rows as $id => $row) {
        $row['chapter_count'] = $counts[$id] ?? 0;
        $card = app_api_author_book_card($row, $user['sign'], $contracts[$id] ?? 'unknown');
        $books[] = $card;
        $stats['chapter_count'] += $card['chapter_count'];
        $stats['word_count'] += $card['word_count'];
    }
    $result = app_api_author_query("select scode,pcode,name from ay_content_sort where status=1 and mcode=18 order by sorting asc,id asc");
    $categories = array();
    while ($row = $result->fetch_assoc()) $categories[] = array('id' => (int) $row['scode'], 'parent_id' => (int) $row['pcode'], 'name' => app_api_author_display_text($row['name']));
    $result->free();
    return array('books' => $books, 'stats' => $stats, 'categories' => $categories);
}
function app_api_author_book()
{
    app_api_author_private_headers();
    if (app_api_method() === 'POST') app_api_author_run('app_api_author_save_book', true);
    if (app_api_method() !== 'GET') app_api_fail(405, '请使用 GET 或 POST 请求');
    app_api_author_run('app_api_author_book_detail');
}

function app_api_author_book_detail(int $uid, array $user): array
{
    $id = app_api_author_id(app_api_input('book_id'), '作品ID');
    $include = app_api_input('include_chapters', '1');
    $limitValue = app_api_input('chapter_limit', null);
    $beforeValue = app_api_input('chapter_before', null);
    if (!in_array($include, array('0', '1', 0, 1), true)) app_api_author_error(400, '章节列表选项无效');
    $limit = $limitValue === null ? null : app_api_author_id($limitValue, '每页章节数');
    $before = $beforeValue === null ? null : app_api_author_id($beforeValue, '章节分页游标');
    if (($limit !== null && $limit > 100) || ($before !== null && $limit === null) || (!(int) $include && $limit !== null)) {
        app_api_author_error(400, '章节分页参数无效');
    }

    $row = app_api_author_book_rows($uid, $id)[$id];
    $statuses = app_api_author_chapter_statuses();
    $row['chapter_count'] = app_api_author_chapter_counts(array($id), $statuses)[$id] ?? 0;
    $book = app_api_author_book_characters($id, app_api_author_book_card($row, $user['sign']));
    $book['chapters'] = array();
    if (!(int) $include) return $book;

    // Sort only IDs. The extra ID indicates another page and never loads a body.
    $range = $before === null ? '' : " and xid<$before";
    $fetch = $limit === null ? '' : ' limit ' . ($limit + 1);
    $result = app_api_author_query("select xid from ay_article where status in ($statuses) and id=$id$range order by xid desc$fetch");
    $ids = array();
    while ($chapter = $result->fetch_assoc()) $ids[] = (int) $chapter['xid'];
    $result->free();
    if ($limit !== null) {
        $more = count($ids) > $limit;
        if ($more) array_pop($ids);
        $book['chapter_next_before'] = $more ? end($ids) : null;
    }
    // Legacy clients still get the entire list, without buffering all prose at once.
    foreach (array_chunk($ids, 50) as $batch) {
        foreach (app_api_author_chapter_cards($uid, $id, $batch) as $card) $book['chapters'][] = $card;
    }
    return $book;
}

function app_api_author_chapter_cards(int $uid, int $id, array $chapterIds): array
{
    global $dsql;
    $updated = sh_article_updated_at_ready($dsql) ? 'a.updated_at' : 'null as updated_at';
    $ids = implode(',', array_map('intval', $chapterIds));
    $result = app_api_author_query("select a.xid,a.xtitle,a.status,case when a.status=4 then null else a.content end as content,$updated,
        q.scheduled_at from ay_article a inner join ay_content c on c.id=a.id
        left join (select xid,max(update_time) as scheduled_at from ay_member_add_update where xid in ($ids) group by xid) q on q.xid=a.xid
        where a.xid in ($ids) and a.id=$id and c.uid=$uid and c.mcode=18 order by a.xid desc");
    $chapters = array();
    try {
        while ($row = $result->fetch_assoc()) $chapters[] = app_api_author_chapter_card($row);
    } finally {
        $result->free();
    }
    return $chapters;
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
function app_api_author_assert_book_editable($book, $contractState)
{
    if ((int) ($book['status'] ?? -1) === 2) {
        app_api_author_error(409, '作品审核中，暂时不能修改作品信息');
    }
    if (!in_array((string) $contractState, array('none', 'rejected'), true)) {
        app_api_author_error(403, '签约中或已签约作品不能修改作品信息');
    }
}
function app_api_author_channel_value($raw, $name = '目标读者')
{
    if (is_int($raw)) $value = $raw;
    elseif (is_string($raw) && preg_match('/\A[12]\z/D', $raw)) $value = (int) $raw;
    else app_api_author_error(400, $name . '请选择男频或女频');
    if (!in_array($value, array(1, 2), true)) app_api_author_error(400, $name . '请选择男频或女频');
    return $value;
}
function app_api_author_character_rows($raw, $current)
{
    $oldByName = array();
    foreach ((array) ($current['cards'] ?? array()) as $index => $card) {
        $oldByName[(string) ($card['name'] ?? '')] = array('index' => (int) $index, 'card' => $card);
    }
    $rows = array();
    foreach ($raw as $name) {
        if (!is_string($name)) app_api_author_error(400, '主角名称格式有误');
        $name = app_api_author_string($name, '主角名', 40, true);
        $old = $oldByName[$name] ?? null;
        $rows[] = array(
            'name' => $name,
            'role' => (string) ($old['card']['role'] ?? '主角'),
            'description' => (string) ($old['card']['description'] ?? ''),
            'avatar_source_index' => (int) ($old['index'] ?? -1),
        );
    }
    return $rows;
}
function app_api_author_save_characters($uid, $bookId, $body, $isNew, $bookTitle = '')
{
    global $dsql;
    if (!array_key_exists('characters', $body)) return;
    $raw = $body['characters'];
    if (!is_array($raw) || !array_is_list($raw) || count($raw) > SH_BOOK_CHARACTER_LIMIT) {
        app_api_author_error(400, '主角名格式有误，最多填写12位');
    }
    if (!$raw && $isNew) return;
    if (!sh_book_characters_ready($dsql, 'master')) {
        if (!$raw) return;
        app_api_author_error(503, '主角资料功能尚未升级，请稍后重试');
    }
    $current = $isNew ? array('revision' => 0, 'cards' => array()) : sh_book_characters_editor($dsql, (int) $bookId);
    $beforeCards = app_api_author_audit_character_cards($current['cards'] ?? array());
    if (!$isNew) {
        $revision = $body['characters_revision'] ?? null;
        $validRevision = is_int($revision) && $revision >= 0;
        $validRevision = $validRevision || (is_string($revision) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $revision));
        if (!$validRevision || (int) $revision !== (int) ($current['revision'] ?? 0)) {
            app_api_author_error(409, '主角资料已更新，请刷新作品后重试');
        }
    }
    $rows = app_api_author_character_rows($raw, $current);
    $post = array(
        'characters_complete' => '1',
        'characters_revision' => (string) ($current['revision'] ?? 0),
        'characters' => $rows,
    );
    try {
        if ($isNew) {
            $post['character_editor'] = '1';
            sh_book_characters_save_new($dsql, (int) $bookId, (int) $uid, $post, array());
        } else {
            $removed = sh_book_characters_save($dsql, (int) $bookId, (int) $uid, $post, array(), false);
            foreach ($removed as $path) app_api_author_schedule_file_cleanup($path, true);
        }
    } catch (ShBookCharacterEditException $error) {
        app_api_author_error(409, $error->getMessage());
    }
    $saved = sh_book_characters_editor($dsql, (int) $bookId);
    app_api_author_audit_queue(array(
        'action' => $isNew ? 'author.character_cards.create' : 'author.character_cards.update',
        'object_type' => 'character_cards', 'object_id' => (string) $bookId,
        'object_label' => app_api_author_display_text($bookTitle),
        'book_id' => (string) $bookId, 'book_label' => app_api_author_display_text($bookTitle),
        'description' => $isNew ? '作者为新作品创建角色卡。' : '作者更新作品角色卡。',
        'before' => $beforeCards,
        'after' => app_api_author_audit_character_cards($saved['cards'] ?? array()),
    ));
}
function app_api_author_preflight_characters($uid, $bookId, $body, $isNew)
{
    if (!array_key_exists('characters', $body)) return;
    $raw = $body['characters'];
    if (!is_array($raw) || !array_is_list($raw) || count($raw) > SH_BOOK_CHARACTER_LIMIT) {
        app_api_author_error(400, '主角名格式有误，最多填写12位');
    }
    if (!$raw && $isNew) return;
    global $dsql;
    if (!sh_book_characters_ready($dsql, 'master')) {
        if (!$raw) return;
        app_api_author_error(503, '主角资料功能尚未升级，请稍后重试');
    }
    if ($isNew) {
        $current = array('revision' => 0, 'cards' => array());
    } else {
        $result = app_api_author_query("select revision,cards from ay_book_characters where book_id=" . (int) $bookId . " limit 1 for update");
        $row = $result->fetch_assoc();
        $result->free();
        $current = array(
            'revision' => (int) ($row['revision'] ?? 0),
            'cards' => sh_book_characters_decode($row['cards'] ?? '', (int) $bookId),
        );
        $revision = $body['characters_revision'] ?? null;
        $validRevision = (is_int($revision) && $revision >= 0)
            || (is_string($revision) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $revision));
        if (!$validRevision || (int) $revision !== $current['revision']) {
            app_api_author_error(409, '主角资料已更新，请刷新作品后重试');
        }
    }
    $rows = app_api_author_character_rows($raw, $current);
    try {
        sh_book_characters_form(array(
            'characters_complete' => '1',
            'characters_revision' => (string) $current['revision'],
            'characters' => $rows,
        ), $current);
    } catch (ShBookCharacterEditException $error) {
        app_api_author_error(400, $error->getMessage());
    }
}
function app_api_author_store_cover_upload()
{
    $file = $_FILES['cover'] ?? null;
    if ($file === null) return '';
    if (!is_array($file)) app_api_author_error(400, '封面文件格式有误');
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) return '';
    if ($error !== UPLOAD_ERR_OK) app_api_author_error(400, '封面上传失败，请检查文件大小后重试');
    $tmp = $file['tmp_name'] ?? '';
    $size = is_string($tmp) && is_file($tmp) ? filesize($tmp) : false;
    if (!is_string($tmp) || !is_uploaded_file($tmp) || $size === false || $size < 1 || $size > 5 * 1024 * 1024) {
        app_api_author_error(400, '封面须为 5 MB 以内的 JPG、PNG 或 WebP 图片');
    }
    $image = @getimagesize($tmp);
    $types = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp');
    $mime = is_array($image) ? (string) ($image['mime'] ?? '') : '';
    if (!$image || !isset($types[$mime]) || (int) $image[0] < 1 || (int) $image[1] < 1
        || max((int) $image[0], (int) $image[1]) > 4096) {
        app_api_author_error(400, '封面须为边长不超过 4096 像素的 JPG、PNG 或 WebP 图片');
    }
    $relativeDir = '/uploads/author/' . date('Y/m');
    $absoluteDir = ROOT_PATH . $relativeDir;
    if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
        app_api_author_error(500, '无法保存封面，请稍后重试');
    }
    $relative = $relativeDir . '/' . bin2hex(random_bytes(16)) . '.' . $types[$mime];
    if (!@move_uploaded_file($tmp, ROOT_PATH . $relative)) {
        app_api_author_error(500, '封面保存失败，请稍后重试');
    }
    app_api_author_schedule_file_cleanup($relative, false);
    return $relative;
}
function app_api_author_save_book($uid)
{
    global $dsql;
    $body = app_api_body();
    if (array_key_exists('characters_json', $body)) {
        if (!is_string($body['characters_json'])) app_api_author_error(400, '主角名格式有误');
        $characters = json_decode($body['characters_json'], true);
        if (!is_array($characters) || !array_is_list($characters)) app_api_author_error(400, '主角名格式有误');
        $body['characters'] = $characters;
    }
    $id = app_api_author_id(array_key_exists('book_id', $body) ? $body['book_id'] : 0, '作品ID', true);
    $isNew = $id === 0;
    if (array_key_exists('characters', $body)) {
        require_once ROOT_PATH . '/include/book-characters.fun.php';
        $rawCharacters = $body['characters'];
        if (!is_array($rawCharacters) || !array_is_list($rawCharacters) || count($rawCharacters) > SH_BOOK_CHARACTER_LIMIT) {
            app_api_author_error(400, '主角名格式有误，最多填写12位');
        }
        if ($rawCharacters && !sh_book_characters_ready($dsql, 'master')) {
            app_api_author_error(503, '主角资料功能尚未升级，请稍后重试');
        }
    }
    $member = app_api_author_can_write($uid);
    $book = $id ? app_api_author_owned_book($uid, $id, true) : array();
    if ($id) {
        $states = author_work_contract_states($uid, array($id), (int) $member['sign'], true);
        app_api_author_assert_book_editable($book, $states[$id] ?? 'unknown');
    }
    app_api_author_preflight_characters($uid, $id, $body, $isNew);
    $channelColumnReady = function_exists('sh_app_channel_column_exists')
        && sh_app_channel_column_exists($dsql, 'master') === true;
    $channelSubmitted = array_key_exists('app_channel', $body);
    if ($channelSubmitted && !$channelColumnReady) app_api_author_error(503, '作品频道字段尚未升级，请稍后重试');
    $channel = $channelSubmitted
        ? app_api_author_channel_value($body['app_channel'])
        : (int) ($book['app_channel'] ?? 0);
    $title = app_api_author_string($body['title'] ?? null, '作品标题', 100);
    $description = app_api_author_string($body['description'] ?? null, '作品简介', 2000, true, true);
    $scode = app_api_author_book_category($body, $book);
    $subtitle = $body['subtitle'] ?? ($book['subtitle'] ?? 0);
    if (!in_array($subtitle, array(0, 1, '0', '1'), true)) app_api_author_error(400, '作品连载状态无效');
    $subtitle = (int) $subtitle;
    $tags = app_api_author_string($body['tags'] ?? app_api_author_display_text($book['tags'] ?? ''), '作品标签', 500, false);
    $tags = implode(',', array_filter(array_map('trim', explode(',', str_replace('，', ',', $tags))), 'strlen'));
    $sqlTitle = app_api_author_checked_storage('ay_content', 'title', app_api_author_store_metadata($title), '作品标题');
    $priorDescription = (string) ($book['description'] ?? '');
    $storedDescription = $id && sh_book_description_text($priorDescription, true) === $description
        ? $priorDescription : sh_book_description_store($description);
    $sqlDescription = app_api_author_checked_storage('ay_content', 'description', $storedDescription, '作品简介');
    $sqlTags = app_api_author_checked_storage('ay_content', 'tags', app_api_author_store_metadata($tags), '作品标签');
    $now = get_datetime();
    $coverPath = app_api_author_store_cover_upload();
    try {
        $sqlCover = $coverPath !== '' ? author_sql_text($coverPath) : '';
        if ($id) {
            $channelSet = $channelSubmitted ? ",app_channel=$channel" : '';
            $coverSet = $coverPath !== '' ? ",ico=$sqlCover" : '';
            $changed = $dsql->amd("update ay_content set scode=$scode,title=$sqlTitle,description=$sqlDescription,status=2,subtitle=$subtitle,tags=$sqlTags,update_time='$now'$channelSet$coverSet
                where id=$id and uid=$uid and mcode=18 limit 1", null, true);
            if ($changed === false) app_api_author_error(500, '保存作品失败');
            if ($coverPath !== '') app_api_author_schedule_file_cleanup((string) ($book['ico'] ?? ''), true);
        } else {
            $pending = app_api_author_one("select count(*) as total from ay_content where uid=$uid and status in(0,2)");
            if ((int) $pending['total'] >= 5) app_api_author_error(409, '您有5部或更多作品待审或待处理，暂不能发布新作品');
            require_once ROOT_PATH . '/include/py.php';
            $filename = substr(py($title), 0, 60);
            $sqlFilename = author_sql_text($filename);
            if (app_api_author_one("select id from ay_content where filename=$sqlFilename limit 1")) $sqlFilename = author_sql_text($filename . bin2hex(random_bytes(5)));
            $sqlAuthor = author_sql_text($member['nickname'] ?? '');
            $channelColumn = $channelSubmitted ? ',app_channel' : '';
            $channelValue = $channelSubmitted ? ",$channel" : '';
            $coverColumn = $coverPath !== '' ? ',ico' : '';
            $coverValue = $coverPath !== '' ? ",$sqlCover" : '';
            if (!$dsql->amd("insert into ay_content (acode,scode,title,titlecolor,author,source,date,content,description,sorting,status,create_time,update_time,gtype,uid,mcode,subtitle,filename,tags$channelColumn$coverColumn)
                values ('cn',$scode,$sqlTitle,'#333333',$sqlAuthor,'','$now','',$sqlDescription,255,2,'$now','$now',4,$uid,18,$subtitle,$sqlFilename,$sqlTags$channelValue$coverValue)", null, true)) app_api_author_error(500, '发布作品失败');
            $id = (int) $dsql->insertId();
            $dsql->amd("update ay_member set sign=1 where ucode=$uid and sign=0 limit 1", null, true);
        }
    } catch (Throwable $error) {
        if ($coverPath !== '' && is_file(ROOT_PATH . $coverPath)) @unlink(ROOT_PATH . $coverPath);
        throw $error;
    }
    app_api_author_save_characters($uid, $id, $body, $isNew, $title);
    $savedBook = app_api_author_owned_book($uid, $id);
    app_api_author_audit_queue(array(
        'action' => $isNew ? 'author.work.create' : 'author.work.update',
        'object_type' => 'work', 'object_id' => (string) $id,
        'object_label' => app_api_author_display_text($savedBook['title'] ?? $title),
        'book_id' => (string) $id,
        'book_label' => app_api_author_display_text($savedBook['title'] ?? $title),
        'description' => $isNew ? '作者通过旧版 App 创建作品。' : '作者通过旧版 App 更新作品信息。',
        'before' => $isNew ? null : app_api_author_audit_book_snapshot($book),
        'after' => app_api_author_audit_book_snapshot($savedBook),
    ));
    return app_api_author_book_characters($id, app_api_author_book_card($savedBook, $member['sign']));
}

function app_api_author_book_delete()
{
    app_api_author_private_headers();
    app_api_require_post();
    app_api_author_run(function ($uid, $user) {
        global $dsql;
        $body = app_api_body();
        $id = app_api_author_id($body['book_id'] ?? null, '作品ID');
        $member = app_api_author_can_write($uid);
        $book = app_api_author_owned_book($uid, $id, true);
        $states = author_work_contract_states($uid, array($id), (int) ($member['sign'] ?? $user['sign'] ?? 0), true);
        $contractState = (string) ($states[$id] ?? 'unknown');
        if (author_work_contract_protected($contractState)) {
            app_api_author_error(409, '作品存在有效或待处理签约记录，不能删除');
        }
        app_api_author_schedule_file_cleanup((string) ($book['ico'] ?? ''), true);
        if (sh_book_characters_ready($dsql, 'master')) {
            $characterRow = app_api_author_one("select cards from ay_book_characters where book_id=$id limit 1 for update");
            foreach (sh_book_characters_decode($characterRow['cards'] ?? '', $id) as $character) {
                app_api_author_schedule_file_cleanup((string) ($character['avatar'] ?? ''), true);
            }
            app_api_author_query("delete from ay_book_characters where book_id=$id");
        }
        $chapterIds = app_api_author_query("select xid from ay_article where id=$id order by xid asc");
        $ids = array();
        while ($row = $chapterIds->fetch_assoc()) $ids[] = (int) $row['xid'];
        $chapterIds->free();
        if ($ids) {
            $chapterSql = implode(',', $ids);
            app_api_author_query("delete from ay_member_add_update where xid in($chapterSql)");
        }
        $deletedChapters = $dsql->amd("delete a from ay_article a inner join ay_content c on c.id=a.id
            where a.id=$id and c.uid=$uid and c.mcode=18", null, true);
        $deletedBook = $dsql->amd("delete from ay_content where id=$id and uid=$uid and mcode=18 limit 1", null, true);
        if ($deletedBook !== 1) app_api_author_error(409, '作品状态已变化，请刷新后重试');
        $bookSnapshot = app_api_author_audit_book_snapshot($book);
        $bookLabel = app_api_author_display_text($book['title'] ?? '');
        app_api_author_audit_queue(array(
            'action' => 'author.work.delete', 'object_type' => 'work',
            'object_id' => (string) $id, 'object_label' => $bookLabel,
            'book_id' => (string) $id, 'book_label' => $bookLabel,
            'description' => '作者通过旧版 App 删除作品。',
            'before' => $bookSnapshot, 'after' => null,
            'detail' => array('deleted_chapters' => (int) $deletedChapters),
        ));
        return array('book_id' => $id, 'deleted' => true, 'deleted_chapters' => (int) $deletedChapters);
    }, true);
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
    app_api_author_private_headers();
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
    $draftCreateKey = $body['draft_create_key'] ?? '';
    if ($draftCreateKey !== '' && (!is_string($draftCreateKey) || !preg_match('/\A[a-f0-9]{32}\z/D', $draftCreateKey))) {
        app_api_author_error(400, '草稿标识格式有误');
    }
    $isNewChapter = $xid === 0;
    $draftRevision = null;
    if ($draftCreateKey !== '') {
        if (!array_key_exists('draft_revision', $body)) app_api_author_error(400, '缺少草稿版本号');
        $draftRevision = app_api_author_draft_revision($body['draft_revision']);
    }
        $member = app_api_author_can_write($uid);
        $book = app_api_author_owned_book($uid, $id, true);
    if ($draftCreateKey !== '' && !app_api_author_draft_matches_revision($uid, $id, $draftCreateKey, $draftRevision)) {
        app_api_author_error(409, '草稿已在其他设备更新，请同步后再提交');
    }
    $chapter = $xid ? app_api_author_owned_chapter($uid, $id, $xid, true) : array();
    $chapterBefore = $xid ? app_api_author_audit_chapter_snapshot($chapter) : null;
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
    if ($isNewChapter && $draftCreateKey !== '') {
        if (!author_draft_delete_submitted($uid, $id, 0, $draftCreateKey, $draftRevision)) {
            app_api_author_error(409, '草稿已在其他设备更新，请同步后再提交');
        }
    }
    $bookLabel = app_api_author_display_text($book['title'] ?? '');
    app_api_author_audit_queue(array(
        'action' => $isNewChapter ? 'author.chapter.create' : 'author.chapter.update',
        'object_type' => 'chapter', 'object_id' => (string) $xid,
        'object_label' => app_api_author_display_text($saved['xtitle'] ?? $title),
        'book_id' => (string) $id, 'book_label' => $bookLabel,
        'description' => $isNewChapter ? '作者通过旧版 App 创建章节。' : '作者通过旧版 App 更新章节。',
        'before' => $chapterBefore,
        'after' => app_api_author_audit_chapter_snapshot($saved),
    ));
    return app_api_author_chapter_detail($saved);
}
function app_api_author_chapter_delete()
{
    app_api_author_private_headers();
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
        app_api_author_can_write($uid);
        $book = app_api_author_owned_book($uid, $id, true);
        $rows = app_api_author_query("select a.xid,a.id,a.xtitle,a.content,a.author_say,a.status from ay_article a inner join ay_content c on c.id=a.id where a.id=$id and a.xid in($idSql) and c.uid=$uid for update");
        if ($rows->num_rows !== count($ids)) { $rows->free(); app_api_author_error(404, '章节不存在或无权访问'); }
        $removedWords = 0;
        $chapterSnapshots = array();
        while ($row = $rows->fetch_assoc()) {
            $chapterSnapshots[] = $row;
            if ((int) $row['status'] !== 4) $removedWords += app_api_author_chapter_words($row['content']) ?? 0;
        }
        $rows->free();
        $deleted = $dsql->amd("delete a from ay_article a inner join ay_content c on c.id=a.id where a.id=$id and a.xid in($idSql) and c.uid=$uid", null, true);
        if ($deleted !== count($ids)) app_api_author_error(409, '章节状态已变化，请刷新后重试');
        $dsql->amd("delete q from ay_member_add_update q left join ay_article a on a.xid=q.xid where q.xid in($idSql) and a.xid is null", null, true);
        $bookWords = app_api_author_book_words($uid, $id, (int) ($book['subscode'] ?? 0) - $removedWords);
        $now = get_datetime();
        $dsql->amd("update ay_content set subscode=$bookWords,update_time='$now' where id=$id and uid=$uid limit 1", null, true);
        $bookLabel = app_api_author_display_text($book['title'] ?? '');
        foreach ($chapterSnapshots as $chapterSnapshot) {
            $chapterLabel = app_api_author_display_text($chapterSnapshot['xtitle'] ?? '');
            app_api_author_audit_queue(array(
                'action' => 'author.chapter.delete', 'object_type' => 'chapter',
                'object_id' => (string) $chapterSnapshot['xid'], 'object_label' => $chapterLabel,
                'book_id' => (string) $id, 'book_label' => $bookLabel,
                'description' => '作者通过旧版 App 删除章节。',
                'before' => app_api_author_audit_chapter_snapshot($chapterSnapshot), 'after' => null,
            ));
        }
        return array('deleted' => $deleted, 'book_id' => $id);
    }, true);
}
