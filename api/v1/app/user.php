<?php
/**
 * App API：个人中心、书架、阅读进度。
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_me()
{
    global $dsql;
    $user = app_api_current_user(true);
    $fresh = $dsql->one("select id,ucode,username,nickname,headpic,gid,status,jinbi,score,sign,validdate,mka,mka_date,register_time
        from ay_member where ucode=" . intval($user['ucode']) . " limit 1", 1);
    if (!$fresh) {
        app_api_fail(401, '账号不存在或已失效');
    }
    app_api_ok(app_api_user_payload($fresh));
}

function app_api_shelf_list()
{
    $user = app_api_current_user(true);
    require_once ROOT_PATH . '/wap/include/reader-ui.fun.php';

    $page = max(1, app_api_int('page', 1));
    $data = sh_reader_shelf('shelf', $page);
    $history = sh_reader_history();
    $books = array();
    foreach ((array) $data['books'] as $book) {
        $bookId = intval($book['id']);
        $books[] = array(
            'id' => $bookId,
            'title' => sh_reader_text($book['title']),
            'author' => sh_reader_text($book['author']),
            'cover' => sh_reader_image($book['ico']),
            'category' => sh_reader_text($book['category']),
            'state' => (string) $book['subtitle'] === '1' ? '完结' : '连载',
            'words' => intval($book['subscode']),
            'latest_chapter' => sh_reader_text($book['latest']),
            'progress_chapter' => sh_reader_text($book['progress']),
            'read_chapter_id' => isset($history[$bookId]) ? intval($history[$bookId]) : 0,
            'update_time' => $book['update_time']
        );
    }
    app_api_ok(array(
        'list' => $books,
        'total' => intval($data['total']),
        'page' => intval($data['page']),
        'page_size' => 10
    ));
}

function app_api_shelf_toggle()
{
    global $dsql;
    $user = app_api_current_user(true);
    app_api_require_post();

    $bookId = app_api_int('book_id');
    if (!$bookId) {
        $bookId = app_api_int('bookId');
    }
    $xid = app_api_int('chapter_id');
    if (!$xid) {
        $xid = app_api_int('chapterId');
    }
    $action = app_api_str('action', 'toggle');
    if ($bookId <= 0) {
        app_api_fail(400, '缺少作品ID');
    }

    $book = $dsql->one("select id from ay_content where status=1 and id=$bookId limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }

    $ucode = intval($user['ucode']);
    $row = $dsql->one("select id from ay_member_stow where uid=$ucode and id=$bookId limit 1", 1);
    if ($row && $action !== 'add') {
        $dsql->amd("delete from ay_member_stow where uid=$ucode and id=$bookId limit 1");
        app_api_ok(array('shelved' => false), '已移出书架');
    }
    if (!$row && $action === 'remove') {
        app_api_ok(array('shelved' => false), '已移出书架');
    }

    $time = get_datetime();
    if ($row) {
        $extra = $xid > 0 ? ",xid=$xid" : '';
        $dsql->amd("update ay_member_stow set create_time='$time'$extra where uid=$ucode and id=$bookId limit 1");
    } else {
        $xid = max(0, $xid);
        $dsql->amd("insert into ay_member_stow (uid,id,xid,create_time) values ($ucode,$bookId,$xid,'$time')");
        // 与 WAP 加入书架保持一致的热度与积分奖励
        $dsql->amd("update ay_content set visits=visits+5,update_time='$time',score=score+1 where id=$bookId limit 1");
        $dsql->amd("update ay_member set score=score+2 where ucode=$ucode limit 1");
    }
    app_api_ok(array('shelved' => true), '已加入书架');
}

/** App 离线队列采用明确的添加/移除操作，网页仍共用原书架。 */
function app_api_shelf_sync()
{
    global $dsql;
    header('Cache-Control: private, no-store');
    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求');
    }
    $user = app_api_current_user(true);
    $uid = intval($user['ucode']);
    if ($uid <= 0 || app_api_shelf_sync_id(app_api_input('account_id')) !== $uid) {
        app_api_fail(401, '登录账号已变化，请重新登录');
    }

    // 旧书架的 uid 是 MEDIUMINT UNSIGNED，超出范围时不能写入。
    if ($uid > 16777215) {
        app_api_fail(422, '当前账号暂无法同步书架');
    }
    if ($method === 'POST') {
        $changes = app_api_input('changes');
        if (!is_array($changes) || !$changes || count($changes) > 100 || array_values($changes) !== $changes) {
            app_api_fail(400, '每次同步请提交 1 到 100 本书的变更');
        }
        $add = array();
        $remove = array();
        foreach ($changes as $change) {
            $id = is_array($change) ? app_api_shelf_sync_id($change['book_id'] ?? null) : false;
            $present = is_array($change) ? ($change['present'] ?? null) : null;
            if ($id === false || !is_bool($present) || isset($add[$id]) || isset($remove[$id])) {
                app_api_fail(400, '书架变更参数有误');
            }
            if ($present) {
                $add[$id] = $id;
            } else {
                $remove[$id] = $id;
            }
        }
        $unavailable = array();
        if ($add) {
            $ids = implode(',', $add);
            $time = get_datetime();
            // 同一条写入语句判重，重试不会重复收藏、覆盖网页书签或发放奖励。
            $dsql->amd("insert into ay_member_stow (uid,id,xid,create_time)
                select $uid,b.id,0,'$time' from ay_content b
                left join ay_member_stow s on s.uid=$uid and s.id=b.id
                where b.status=1 and b.id in ($ids) and s.id is null");
            $result = $dsql->query("select b.id from ay_content b
                where b.status=1 and b.id in ($ids) and exists
                    (select 1 from ay_member_stow s where s.uid=$uid and s.id=b.id)", 'master');
            while ($row = $result->fetch_assoc()) {
                unset($add[intval($row['id'])]);
            }
            $result->free();
            $unavailable = array_values($add);
        }
        if ($remove) {
            $ids = implode(',', $remove);
            $dsql->amd("delete from ay_member_stow where uid=$uid and id in ($ids)");
        }
        app_api_ok(array('account_id' => $uid, 'unavailable_ids' => $unavailable));
    }

    // 在主库读完整快照，避免分页期间他端增删导致遗漏，也能读到刚补传的变更。
    $result = $dsql->query("select b.id,b.scode,b.title,b.author,b.ico,b.description,b.subtitle,b.subscode,b.update_time,
            s.shelved_at,(select a.xtitle from ay_article a where a.id=b.id and a.status=1
                order by a.xid desc limit 1) as latest_chapter
        from (select id,max(create_time) as shelved_at from ay_member_stow where uid=$uid group by id) s
        inner join ay_content b on b.id=s.id and b.status=1
        order by s.shelved_at desc,b.id desc limit 10001", 'master');
    if ($result->num_rows > 10000) {
        $result->free();
        app_api_fail(413, '云书架书籍过多，暂时无法同步');
    }
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $categories = sh_wap_catalog_categories();
    $books = array();
    while ($row = $result->fetch_assoc()) {
        $book = app_api_book_card($row, $categories);
        $book['latest_chapter'] = app_api_text($row['latest_chapter'] ?? '');
        $book['shelved_at_ms'] = max(0, (int) strtotime($row['shelved_at'])) * 1000;
        $books[] = $book;
    }
    $result->free();
    app_api_ok(array('account_id' => $uid, 'list' => $books));
}

function app_api_shelf_sync_id($value)
{
    if (!is_int($value) && !is_string($value)) {
        return false;
    }
    return filter_var($value, FILTER_VALIDATE_INT, array('options' => array(
        'min_range' => 1, 'max_range' => 4294967295
    )));
}

function app_api_progress_get()
{
    app_api_current_user(true);
    require_once ROOT_PATH . '/wap/include/reader-ui.fun.php';

    $page = max(1, app_api_int('page', 1));
    $data = sh_reader_shelf('history', $page);
    $history = sh_reader_history();
    $books = array();
    foreach ((array) $data['books'] as $book) {
        $bookId = intval($book['id']);
        $books[] = array(
            'id' => $bookId,
            'title' => sh_reader_text($book['title']),
            'author' => sh_reader_text($book['author']),
            'cover' => sh_reader_image($book['ico']),
            'latest_chapter' => sh_reader_text($book['latest']),
            'progress_chapter' => sh_reader_text($book['progress']),
            'read_chapter_id' => isset($history[$bookId]) ? intval($history[$bookId]) : 0,
            'update_time' => $book['update_time']
        );
    }
    app_api_ok(array(
        'list' => $books,
        'total' => intval($data['total']),
        'page' => intval($data['page']),
        'page_size' => 10
    ));
}

function app_api_progress_report()
{
    global $dsql;
    $user = app_api_current_user(true);
    app_api_require_post();

    $bookId = app_api_int('book_id');
    if (!$bookId) {
        $bookId = app_api_int('bookId');
    }
    $xid = app_api_int('chapter_id');
    if (!$xid) {
        $xid = app_api_int('chapterId');
    }
    if ($bookId <= 0) {
        app_api_fail(400, '缺少作品ID');
    }
    $book = $dsql->one("select id from ay_content where status=1 and id=$bookId limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }
    if ($xid > 0) {
        $chapter = $dsql->one("select xid from ay_article where xid=$xid and id=$bookId and status=1 limit 1", 1);
        if (!$chapter) {
            app_api_fail(404, '章节不存在');
        }
    } else {
        $xid = 0;
    }

    $ucode = intval($user['ucode']);
    $row = $dsql->one("select www_669977_net_look from ay_member_data where uid=$ucode limit 1", 1);
    $entries = array();
    if ($row) {
        foreach (explode(',', substr((string) $row['www_669977_net_look'], 0, 100000)) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (strpos($entry, $bookId . '-') === 0) {
                continue;
            }
            $entries[] = $entry;
        }
    }
    // www_669977_net_look 为 varchar(255)，按长度截断，避免写入超长
    $raw = $bookId . '-' . $xid;
    foreach ($entries as $entry) {
        if (strlen($raw) + 1 + strlen($entry) > 250) {
            break;
        }
        $raw .= ',' . $entry;
    }
    $time = get_datetime();
    if ($row) {
        $dsql->amd("update ay_member_data set www_669977_net_look='$raw',create_time='$time' where uid=$ucode limit 1");
    } else {
        $dsql->amd("insert into ay_member_data (uid,www_669977_net_look,create_time) values ($ucode,'$raw','$time')");
    }

    app_api_ok(array(
        'book_id' => $bookId,
        'chapter_id' => $xid,
        'update_time' => $time
    ), '进度已同步');
}
