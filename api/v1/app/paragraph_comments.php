<?php

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/include/paragraph-comment.fun.php';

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
        'created_at' => $row['update_time']
    );
}

function app_api_paragraph_comments()
{
    global $dsql;

    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求');
    }
    $xid = filter_var(app_api_input('chapter_id'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    $idx = filter_var(app_api_input('paragraph', 0), FILTER_VALIDATE_INT, array('options' => array(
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
        app_api_ok(array('paragraphs' => $paragraphs));
    }

    if (!isset($hashes[$idx]) || !hash_equals($hashes[$idx], app_api_str('hash'))) {
        app_api_fail(409, '段落内容已有变化，请重新打开本章');
    }

    if ($method === 'POST') {
        $deletedIdx = $idx + SH_PARAGRAPH_COMMENT_DELETED_BIT;
        if (app_api_str('action') === 'delete') {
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
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            app_api_fail(422, '请输入评论内容');
        }
        $text = trim($text);
        if (app_api_paragraph_hash($text) === '' || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            app_api_fail(422, '请输入有效的评论内容');
        }
        if (mb_strlen($text, 'UTF-8') > 200) {
            app_api_fail(422, '评论最多 200 字');
        }
        $encoded = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        // 旧表使用 MySQL utf8，四字节字符以 HTML 实体保存，兼容网页展示。
        $encoded = preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', function ($match) {
            return '&#' . mb_ord($match[0], 'UTF-8') . ';';
        }, $encoded);
        if (mb_strlen($encoded, 'UTF-8') > 1000) {
            app_api_fail(422, '评论中的表情或特殊符号过多，请缩短后重试');
        }
        $hex = bin2hex($encoded);
        $now = get_datetime();
        // 删除后仍按原段落和发布时间限流。
        $saved = $dsql->amd("insert into ay_member_xidcmt (xid,idx,comment,uid,update_time)
            select a.xid,$idx,X'$hex',$viewerId,'$now' from ay_article a
            inner join ay_content b on b.id=a.id and b.status=1
            where a.xid=$xid and a.status=1 and (select count(*) from ay_member_xidcmt c
                where c.uid=$viewerId and c.update_time >= date_sub('$now', interval 1 minute)
                and ((c.xid=$xid and c.idx in ($idx,$deletedIdx) and binary c.comment=X'$hex')
                    or c.update_time >= date_sub('$now', interval 10 second)))=0");
        if (!$saved) {
            app_api_fail(429, '请稍后再试，避免重复发表');
        }
        app_api_ok(app_api_paragraph_comment_payload(array(
            'id' => $dsql->insertId(),
            'uid' => $viewerId,
            'nickname' => $user['nickname'] ?? '',
            'headpic' => $user['headpic'] ?? '',
            'comment' => $encoded,
            'update_time' => $now
        ), $viewerId));
    }

    $cursor = max(0, app_api_int('before'));
    $older = $cursor > 0 ? "and c.id<$cursor" : '';
    $visibleList = sh_paragraph_comment_visible_sql('c');
    $rows = (array) $dsql->all("select c.id,c.uid,c.comment,c.update_time,m.nickname,m.headpic
        from ay_member_xidcmt c left join ay_member m on m.ucode=c.uid
        where c.xid=$xid and c.idx=$idx and $visibleList $older
        order by c.id desc limit 21", 1);
    $page = array_map(function ($row) use ($viewerId) {
        return app_api_paragraph_comment_payload($row, $viewerId);
    }, array_slice($rows, 0, 20));
    $total = $dsql->one("select count(*) as total from ay_member_xidcmt
        where xid=$xid and idx=$idx and $visible", 1);
    app_api_ok(array(
        'total' => intval($total['total'] ?? 0),
        'list' => $page,
        'next_before' => count($rows) > 20 ? $page[19]['id'] : null
    ));
}
