<?php
/**
 * App API：个人中心、书架、阅读进度。
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_me()
{
    global $dsql;
    $user = app_api_current_user(true);
    $fresh = $dsql->one("select id,ucode,username,nickname,headpic,gid,status,jinbi,score,sign,validdate,mka,mka_date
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
