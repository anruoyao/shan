<?php
require_once dirname(__DIR__, 2) . '/paragraph-comment.fun.php';

function author_comment_text($value)
{
    return htmlspecialchars(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// 书评沿用会员 id，章节评论和段评沿用会员 ucode，不能混用。
function author_comments_source($uid, $bookId, $type)
{
    $uid = author_object_id($uid);
    $bookId = author_object_id($bookId);
    if (!$uid || !$bookId || !in_array($type, array('book', 'chapter', 'paragraph'), true)) {
        throw new InvalidArgumentException('评论参数有误');
    }
    if ($type === 'book') {
        return array('table' => 'ay_member_comment', 'reply' => 'ay_member_comment_re',
            'join' => 'inner join ay_content b on b.id=c.contentid',
            'where' => "b.id=$bookId and b.uid=$uid", 'visible' => 'c.status=1',
            'fields' => "c.create_time as created_at,c.status,0 as xid,0 as idx,'' as xtitle",
            'member' => 'm.id=c.uid');
    }
    return array('table' => 'ay_member_xidcmt', 'reply' => 'ay_member_xidcmt_re',
        'join' => 'inner join ay_article a on a.xid=c.xid inner join ay_content b on b.id=a.id',
        'where' => "b.id=$bookId and b.uid=$uid and c.idx" . ($type === 'chapter' ? '=0' : '>0 and c.idx<' . SH_PARAGRAPH_COMMENT_DELETED_BIT),
        'visible' => sh_paragraph_comment_visible_sql('c'),
        'fields' => 'c.update_time as created_at,1 as status,c.xid,c.idx,a.xtitle',
        'member' => 'm.ucode=c.uid');
}

function author_comments_data($dsql, $uid, $bookId, $type, $requestedPage = 1, $focusId = 0)
{
    $source = author_comments_source($uid, $bookId, $type);
    $where = $source['where'];
    if ($type !== 'book') {
        $where .= ' and ' . $source['visible'];
    }
    $from = $source['table'] . ' c ' . $source['join'];
    // A link from the inbox can outlive page one. Locate it within the same owned, visible set.
    $focusId = author_object_id($focusId);
    $position = $focusId ? ",count(case when c.id>$focusId then 1 end) as newer,max(c.id=$focusId) as matched" : '';
    $count = $dsql->one("select count(*) as total$position from $from where $where", 1);
    if (!empty($count['matched'])) $requestedPage = 1 + intdiv((int)$count['newer'], 20);
    $total = (int) ($count['total'] ?? 0);
    $pages = max(1, (int) ceil($total / 20));
    $current = min(max(1, author_object_id($requestedPage)), $pages);
    $offset = ($current - 1) * 20;
    $rows = (array) $dsql->all("select c.id,c.comment,c.uid,m.nickname," . $source['fields'] . ",
        (select count(*) from " . $source['reply'] . " r where r.id=c.id and r.status=1) as replies
        from $from left join ay_member m on " . $source['member'] . "
        where $where order by c.id desc limit $offset,20", 1);
    return array('type' => $type, 'total' => $total, 'current' => $current, 'pages' => $pages, 'rows' => $rows,
        'missingFocus' => $focusId && !in_array($focusId, array_map('intval',array_column($rows,'id')), true));
}

function author_comments_mutate($dsql, $uid, $bookId, $type, $input)
{
    author_require_csrf();
    $source = author_comments_source($uid, $bookId, $type);
    $id = author_object_id($input['comment_id'] ?? null);
    $action = $input['comment_action'] ?? '';
    if (!$id || !in_array($action, array('reply', 'remove'), true)) {
        throw new InvalidArgumentException('评论操作参数有误');
    }
    $where = $source['where'] . ' and ' . $source['visible'] . " and c.id=$id";
    if ($action === 'remove') {
        // 保留书评及其回复供后台审核，作者只能关闭，不能重新审核通过。
        $set = $type === 'book' ? 'c.status=0' : 'c.idx=c.idx+' . SH_PARAGRAPH_COMMENT_DELETED_BIT;
        $result = $dsql->amd('update ' . $source['table'] . ' c ' . $source['join'] . " set $set where $where");
        if (!$result) {
            throw new RuntimeException('评论已移除、未通过审核或无权操作');
        }
        return '评论已移除';
    }
    $text = $input['comment'] ?? '';
    if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || trim($text) === ''
        || mb_strlen(trim($text), 'UTF-8') > 200 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
        throw new InvalidArgumentException('请输入 1 至 200 字的回复');
    }
    $text = htmlspecialchars(trim($text), ENT_QUOTES, 'UTF-8');
    $text = preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', function ($match) {
        return '&#' . mb_ord($match[0], 'UTF-8') . ';';
    }, $text);
    if (mb_strlen($text, 'UTF-8') > 1000) {
        throw new InvalidArgumentException('特殊符号过多，请缩短回复');
    }
    $hex = bin2hex($text);
    // 重新关联当前作品作者和当前评论可见性，避免失效表单越权。
    $authorKey = $type === 'book' ? 'author.id' : 'author.ucode';
    $result = $dsql->amd('insert into ' . $source['reply'] . " (id,re_id,comment,uid,status,update_time)
        select c.id,0,X'$hex',$authorKey,1,NOW() from " . $source['table'] . ' c ' . $source['join'] . "
        inner join ay_member author on author.ucode=b.uid where $where
        and not exists (select 1 from " . $source['reply'] . " r where r.id=c.id and r.uid=$authorKey
            and binary r.comment=X'$hex' and r.update_time>=date_sub(NOW(),interval 1 minute))");
    if (!$result) {
        throw new RuntimeException('评论不可回复或刚刚已提交相同回复，请刷新页面');
    }
    return '回复已发表';
}

// MemberController 接入时调用此函数，将返回值交给全局 $authorComments。
function author_comments_page($dsql, $uid, $bookId)
{
    $type = $_GET['type'] ?? 'book';
    if (!is_string($type) || !in_array($type, array('book', 'chapter', 'paragraph'), true)) {
        $type = 'book';
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_once dirname(__DIR__, 2) . '/site-notice.fun.php';
        try {
            $message = author_comments_mutate($dsql, $uid, $bookId, $type, $_POST);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            sh_site_notice_error($exception->getMessage(), author_book_url('yc_comments', $bookId) . '&type=' . $type, 3);
            return array();
        }
        sh_site_notice_success($message, author_book_url('yc_comments', $bookId) . '&type=' . $type, 1);
    }
    return author_comments_data($dsql, $uid, $bookId, $type, $_GET['comment_page'] ?? 1, $_GET['focus'] ?? 0);
}
