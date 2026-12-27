<?php

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/include/paragraph-comment.fun.php';
require_once dirname(__DIR__, 3) . '/include/paragraph-comment-report.fun.php';
require_once dirname(__DIR__, 3) . '/include/paragraph-comment-write.fun.php';

function app_api_paragraph_hash($text)
{
    $text = preg_replace('/[\p{Z}\x09-\x0d]+/u', '', $text);
    return $text === '' ? '' : hash('sha256', $text);
}

function app_api_paragraph_hashes($html)
{
    if (strpos($html, 'url2disk(') !== false) {
        return array();
    }

    // PC 按 </p> 的位置编号，保留纯图片段占用的序号。
    $hashes = array();
    foreach (explode('</p>', $html) as $offset => $fragment) {
        if (strpos($fragment, '<p>') === false) {
            continue;
        }
        $text = substr($fragment, strpos($fragment, '<p>') + 3);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $hash = app_api_paragraph_hash($text);
        if ($hash !== '') {
            $hashes[$offset + 1] = $hash;
        }
    }
    return $hashes;
}

function app_api_paragraph_comment_payload($row, $viewerId)
{
    $author = app_api_text($row['nickname'] ?? '', 60);
    $avatar = trim((string) ($row['headpic'] ?? ''));
    if (strpos($avatar, '//') === 0) {
        $avatar = 'https:' . $avatar;
    }
    return array(
        'id' => intval($row['id']),
        'author' => $author === '' ? '读者' : $author,
        'avatar' => $avatar === '' ? '' : app_api_cover($avatar),
        'is_mine' => $viewerId > 0 && $viewerId === intval($row['uid'] ?? 0),
        'text' => html_entity_decode(strip_tags($row['comment']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'created_at' => $row['update_time'],
        'image' => $row['image'] ?? null
    );
}

function app_api_paragraph_comment_report($xid, $idx, $hash, $viewerId)
{
    global $dsql;

    $inputId = app_api_input('comment_id');
    $id = is_int($inputId) || is_string($inputId)
        ? filter_var($inputId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))
        : false;
    if ($id === false) {
        app_api_fail(400, '段评参数有误');
    }
    $reason = app_api_str('reason');
    if (!isset(sh_paragraph_report_reasons()[$reason])) {
        app_api_fail(422, '请选择有效的举报原因');
    }
    if (!sh_paragraph_report_ready($dsql, 'master')) {
        app_api_fail(503, '段评举报暂不可用');
    }

    $visible = sh_paragraph_comment_visible_sql('c');
    $scope = "c.id=$id and c.xid=$xid and c.idx=$idx and $visible";
    $result = $dsql->query("select c.uid,c.comment,m.nickname from ay_member_xidcmt c
        left join ay_member m on m.ucode=c.uid where $scope limit 1");
    $target = $result->fetch_assoc();
    $result->free();
    if (!$target) {
        app_api_fail(404, '段评不存在或已删除');
    }
    $authorId = intval($target['uid']);
    if ($authorId === $viewerId) {
        app_api_fail(403, '不能举报自己的段评');
    }

    $author = app_api_text($target['nickname'] ?? '', 60);
    $text = html_entity_decode(strip_tags((string) $target['comment']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $authorHex = bin2hex($author === '' ? '读者' : $author);
    $textHex = bin2hex(mb_substr($text, 0, 1000, 'UTF-8'));
    $now = get_datetime();

    // 落库时再次匹配可见段评，避免并发删除。重复举报保留首次原因和快照。
    $saved = $dsql->amd("insert into ay_member_xidcmt_report
        (comment_id,reporter_ucode,author_ucode,book_id,chapter_id,paragraph,paragraph_hash,
            reason,author_name,comment_text,comment_created_at,created_at)
        select c.id,$viewerId,$authorId,a.id,c.xid,c.idx,'$hash','$reason',
            convert(X'$authorHex' using utf8mb4),convert(X'$textHex' using utf8mb4),c.update_time,'$now'
        from ay_member_xidcmt c inner join ay_article a on a.xid=c.xid and a.status=1
        inner join ay_content b on b.id=a.id and b.status=1
        where $scope and coalesce(c.uid,0)=$authorId limit 1
        on duplicate key update id=LAST_INSERT_ID(ay_member_xidcmt_report.id)");
    // 重复举报仍返回已有记录 ID，目标不可见时返回 0。
    if (!$saved && !$dsql->insertId()) {
        app_api_fail(404, '段评不存在或已删除');
    }
    app_api_ok(array('already_reported' => !$saved), $saved ? '举报已提交' : '已举报');
}

function app_api_paragraph_comments()
{
    global $dsql;

    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求');
    }
    $action = app_api_str('action');
    if ($action === 'report' || $action === 'reply') {
        app_api_require_post();
    }
    if ($action === 'replies' && $method !== 'GET') {
        app_api_fail(405, '请使用 GET 请求');
    }
    $inputChapter = app_api_input('chapter_id');
    $inputParagraph = app_api_input('paragraph', 0);
    if ($action === 'report' && ((!is_int($inputChapter) && !is_string($inputChapter))
        || (!is_int($inputParagraph) && !is_string($inputParagraph)))) {
        app_api_fail(400, '章节或段落参数有误');
    }
    $xid = filter_var($inputChapter, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    $idx = filter_var($inputParagraph, FILTER_VALIDATE_INT, array('options' => array(
        'min_range' => 0, 'max_range' => SH_PARAGRAPH_COMMENT_DELETED_BIT - 1
    )));
    if ($xid === false || $idx === false || ($method === 'POST' && $idx === 0)) {
        app_api_fail(400, '章节或段落参数有误');
    }
    $user = app_api_current_user($method === 'POST');
    $viewerId = intval($user['ucode'] ?? 0);
    if ($method === 'POST' && $viewerId <= 0) {
        app_api_fail(401, '请先登录');
    }
    $chapter = app_api_chapter_payload($xid, false);
    if ($chapter['locked']) {
        app_api_fail(403, $chapter['tip'] ?: '请解锁本章后查看段评');
    }

    $hashes = app_api_paragraph_hashes($chapter['content']);
    $visible = sh_paragraph_comment_visible_sql();
    if ($idx === 0) {
        $counts = array();
        if ($hashes) {
            $rows = $dsql->all("select idx,count(*) as total from ay_member_xidcmt
                where xid=$xid and $visible group by idx", 1);
            foreach ((array) $rows as $row) {
                $counts[intval($row['idx'])] = intval($row['total']);
            }
        }
        $paragraphs = array();
        foreach ($hashes as $number => $hash) {
            $paragraphs[] = array('paragraph' => $number, 'hash' => $hash, 'count' => $counts[$number] ?? 0);
        }
        app_api_ok(array('paragraphs' => $paragraphs), 'ok', $chapter);
    }

    if (!isset($hashes[$idx]) || !hash_equals($hashes[$idx], app_api_str('hash'))) {
        app_api_fail(409, '段落内容已有变化，请重新打开本章');
    }

    if ($action === 'replies' || $action === 'reply') {
        $id = sh_paragraph_id(app_api_input('comment_id'));
        $cursor = $action === 'replies'
            ? sh_paragraph_id(app_api_input('before', 0), 0, 2147483647) : 0;
        $replyTo = $action === 'reply'
            ? sh_paragraph_id(app_api_input('reply_to', 0), 0, 2147483647) : 0;
        if ($id === false || $cursor === false || $replyTo === false) {
            app_api_fail(400, '段评或回复参数有误');
        }
        $target = $dsql->one("select id from ay_member_xidcmt
            where id=$id and xid=$xid and idx=$idx and $visible limit 1", 1);
        if (!$target) {
            app_api_fail(404, '段评不存在或已删除');
        }
        try {
            if ($action === 'reply') {
                if ($replyTo > 0 && !$dsql->one("select reid from ay_member_xidcmt_re
                    where reid=$replyTo and id=$id and status=1 limit 1", 1)) {
                    app_api_fail(404, '回复不存在或已删除');
                }
                $text = app_api_input('text');
                if (!is_string($text)) {
                    app_api_fail(422, '请输入回复内容');
                }
                $replyId = sh_paragraph_reply_save($dsql, $id, $replyTo, $viewerId, $text, $xid, $idx);
                app_api_ok(array('id' => $replyId, 'comment_id' => $id, 'reply_to' => $replyTo));
                return;
            }
            $rows = sh_paragraph_replies($dsql, $id, $cursor);
            $page = array();
            foreach (array_slice($rows, 0, 20) as $row) {
                $reply = app_api_paragraph_comment_payload(array_merge($row, array('id' => $row['reid'])), $viewerId);
                $reply['comment_id'] = intval($row['id']);
                $reply['reply_to'] = intval($row['re_id']);
                $reply['quote'] = $row['quote_comment'] === null ? null : array(
                    'author' => app_api_text($row['quote_nickname'] ?? '', 60) ?: '读者',
                    'text' => html_entity_decode(strip_tags($row['quote_comment']), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                );
                $page[] = $reply;
            }
            app_api_ok(array(
                'list' => $page,
                'next_before' => count($rows) > 20 ? $page[19]['id'] : null
            ));
        } catch (ShParagraphCommentException $exception) {
            app_api_fail($exception->getCode(), $exception->getMessage());
        }
        return;
    }

    if ($method === 'POST') {
        if ($action === 'report') {
            app_api_paragraph_comment_report($xid, $idx, $hashes[$idx], $viewerId);
            return;
        }
        $deletedIdx = $idx + SH_PARAGRAPH_COMMENT_DELETED_BIT;
        if ($action === 'delete') {
            $inputId = app_api_input('comment_id');
            $id = is_int($inputId) || is_string($inputId)
                ? filter_var($inputId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))
                : false;
            if ($id === false) {
                app_api_fail(400, '段评参数有误');
            }
            $deleted = $dsql->amd("update ay_member_xidcmt set idx=$deletedIdx
                where id=$id and xid=$xid and idx=$idx and uid=$viewerId and $visible limit 1");
            if (!$deleted) {
                app_api_fail(404, '段评不存在或已删除');
            }
            app_api_ok();
        }

        $text = app_api_input('text');
        if (!is_string($text)) {
            app_api_fail(422, '请输入评论内容');
        }
        $file = null;
        if (array_key_exists('image', $_FILES)) {
            $file = $_FILES['image'];
            if (!is_array($file)
                || !isset($file['name'], $file['type'], $file['tmp_name'], $file['error'], $file['size'])
                || !is_string($file['name']) || !is_string($file['type']) || !is_string($file['tmp_name'])
                || !is_int($file['error']) || !is_int($file['size'])) {
                app_api_fail(422, '图片上传参数有误');
            }
        }
        try {
            $saved = sh_paragraph_publish($dsql, $xid, $idx, $viewerId, $text, 200, $file, false);
        } catch (ShParagraphCommentException $exception) {
            app_api_fail($exception->getCode(), $exception->getMessage());
            return;
        }
        app_api_ok(app_api_paragraph_comment_payload(array_merge($saved, array(
            'uid' => $viewerId,
            'nickname' => $user['nickname'] ?? '',
            'headpic' => $user['headpic'] ?? ''
        )), $viewerId));
    }

    $cursor = max(0, app_api_int('before'));
    $older = $cursor > 0 ? "and c.id<$cursor" : '';
    $visibleList = sh_paragraph_comment_visible_sql('c');
    $rows = (array) $dsql->all("select c.id,c.uid,c.comment,c.update_time,m.nickname,m.headpic
        from ay_member_xidcmt c left join ay_member m on m.ucode=c.uid
        where c.xid=$xid and c.idx=$idx and $visibleList $older
        order by c.id desc limit 21", 1);
    $pageRows = array_slice($rows, 0, 20);
    try {
        $images = sh_paragraph_images($dsql, array_column($pageRows, 'id'));
    } catch (ShParagraphCommentException $exception) {
        app_api_fail($exception->getCode(), $exception->getMessage());
        return;
    }
    $page = array_map(function ($row) use ($viewerId, $images) {
        $row['image'] = $images[$row['id']] ?? null;
        return app_api_paragraph_comment_payload($row, $viewerId);
    }, $pageRows);
    $total = $dsql->one("select count(*) as total from ay_member_xidcmt
        where xid=$xid and idx=$idx and $visible", 1);
    app_api_ok(array(
        'total' => intval($total['total'] ?? 0),
        'list' => $page,
        'next_before' => count($rows) > 20 ? $page[19]['id'] : null
    ));
}
