<?php

require_once __DIR__ . '/paragraph-comment-write.fun.php';

function sh_paragraph_web_token(): string
{
    $uid = (int) session('pboot_ucode');
    $token = session('paragraph_comment_csrf');
    if (!is_array($token) || ($token['uid'] ?? 0) !== $uid) {
        $token = array('uid' => $uid, 'value' => bin2hex(random_bytes(32)));
        session('paragraph_comment_csrf', $token);
    }
    return $token['value'];
}

function sh_paragraph_web_require_post(): int
{
    $uid = (int) session('pboot_ucode');
    if (!$uid) {
        throw new ShParagraphCommentException('请先登录', 401);
    }
    $token = $_POST['paragraph_csrf'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token)
        || !hash_equals(sh_paragraph_web_token(), $token)) {
        throw new ShParagraphCommentException('请刷新阅读页后重试', 403);
    }
    return $uid;
}

function sh_paragraph_web_check_chapter($dsql, int $xid, bool $wap): void
{
    global $vip_all, $free_chapter, $AUTO_STATIC;
    $chapter = $dsql->one("select a.id,b.mcode,b.gid from ay_article a
        inner join ay_content b on b.id=a.id and b.status=1 where a.xid=$xid and a.status=1 limit 1", 1);
    if (!$chapter) {
        throw new ShParagraphCommentException('章节不存在', 404);
    }
    if ((int) $chapter['gid'] <= 0 && empty($vip_all)) {
        return;
    }
    $bookId = (int) $chapter['id'];
    // 正文按同一作品已发布章节的 xid 顺序提供试读，试读不依赖会员有效期。
    $free = max(0, (int) $free_chapter);
    if ($free > 0) {
        $preceding = $dsql->one("select count(*) as total from ay_article
            where id=$bookId and status=1 and xid<$xid", 1);
        if (isset($preceding['total']) && (int) $preceding['total'] < $free) {
            return;
        }
    }

    $uid = (int) session('pboot_ucode');
    if ($uid > 0) {
        $member = $dsql->one("select validdate from ay_member where ucode=$uid limit 1", 1);
        $validDate = $member ? strtotime((string) $member['validdate']) : false;
        if ($validDate !== false && $validDate < time()) {
            throw new ShParagraphCommentException('会员已到期，请重新订阅后查看段评', 403);
        }
    }
    $oldAutoStatic = $AUTO_STATIC;
    $AUTO_STATIC = '0';
    try {
        // 段评鉴权不清理过期会员的余额或订单，即使检查期间有效期刚好变化。
        $checked = checkuid($chapter['mcode'], $bookId, $xid, 'paragraph-comment', $wap ? 'wap' : null, false);
    } finally {
        $AUTO_STATIC = $oldAutoStatic;
    }
    if (strpos((string) $checked, '{697}') !== false) {
        throw new ShParagraphCommentException('请先解锁本章后查看段评', 403);
    }
}

function sh_paragraph_web_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sh_paragraph_web_text($value): string
{
    return sh_paragraph_web_escape(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function sh_paragraph_web_name($value): string
{
    $name = trim((string) $value);
    return $name === '' || filter_var($name, FILTER_VALIDATE_EMAIL) ? '读者' : sh_paragraph_web_escape($name);
}

function sh_paragraph_web_image(?array $image): string
{
    if (!$image) {
        return '';
    }
    $url = sh_paragraph_web_escape($image['url']);
    return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer"><img src="' . $url
        . '" alt="段评图片" loading="lazy" width="' . (int) $image['width'] . '" height="' . (int) $image['height']
        . '" style="display:block;width:auto;height:auto;max-width:100%;max-height:240px;object-fit:contain"></a>';
}

function sh_paragraph_web_display($dsql, bool $wap): string
{
    try {
        $xid = sh_paragraph_id($_GET['xid'] ?? null);
        $idx = sh_paragraph_id($_GET['idx'] ?? null, 1, SH_PARAGRAPH_COMMENT_DELETED_BIT - 1);
        if (!$xid || !$idx) {
            throw new ShParagraphCommentException('章节或段落参数有误', 400);
        }
        sh_paragraph_web_check_chapter($dsql, $xid, $wap);
    } catch (ShParagraphCommentException $exception) {
        http_response_code($exception->getCode());
        return sh_paragraph_web_escape($exception->getMessage());
    }
    $visible = sh_paragraph_comment_visible_sql('c');
    $rows = (array) $dsql->all("select c.id,c.comment,c.update_time,m.nickname,m.headpic,
        (select count(*) from ay_member_xidcmt_re r where r.id=c.id and r.status=1) as replies
        from ay_member_xidcmt c left join ay_member m on m.ucode=c.uid
        where c.xid=$xid and c.idx=$idx and $visible order by c.id desc", 1);
    if (!$rows) {
        return $wap ? '<li class="norec">暂无评论</li>' : '<p class="sh-paracomment-message">这一段还没有评论</p>';
    }
    $images = sh_paragraph_images($dsql, array_column($rows, 'id'));
    $html = '';
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $name = sh_paragraph_web_name($row['nickname']);
        $avatar = sh_paragraph_web_escape(ico((string) $row['headpic'], 1));
        $date = sh_paragraph_web_escape(substr($row['update_time'], 0, 10));
        $text = $row['comment'] === '' ? '' : '<p>' . nl2br(sh_paragraph_web_text($row['comment'])) . '</p>';
        $count = (int) $row['replies'];
        $label = $count ? $count . ' 条回复' : '回复';
        $html .= '<li><div class="pic"><img src="' . $avatar . '" alt="" loading="lazy"></div>'
            . '<div class="info">' . $name . ' <time datetime="' . $date . '">' . $date . '</time></div>'
            . '<div class="words" style="overflow-wrap:anywhere">' . $text . sh_paragraph_web_image($images[$id] ?? null) . '</div>'
            . '<div class="cbtn"><a class="hf" href="ajax.php?my=hf&amp;pp=1&amp;id=' . $id . '">' . $label . '</a></div></li>';
    }
    return $wap ? $html : '<ul class="ulc">' . $html . '</ul>';
}

function sh_paragraph_web_publish($dsql, bool $wap): void
{
    require_once ROOT_PATH . '/include/site-notice.fun.php';
    $xid = sh_paragraph_id($_GET['xid'] ?? $_POST['xid'] ?? null);
    $idx = sh_paragraph_id($_POST['idx'] ?? null, 1, SH_PARAGRAPH_COMMENT_DELETED_BIT - 1);
    $url = $xid && $idx ? pbcode('article', $xid) . '#xidcmt_' . $xid . '_' . $idx : './';
    try {
        $uid = sh_paragraph_web_require_post();
        if (!$xid || !$idx) {
            throw new ShParagraphCommentException('章节或段落参数有误', 400);
        }
        sh_paragraph_web_check_chapter($dsql, $xid, $wap);
    } catch (ShParagraphCommentException $exception) {
        error($exception->getMessage(), $url, 3);
    }
    try {
        sh_paragraph_publish($dsql, $xid, $idx, $uid, $_POST['comment'] ?? '', 360, $_FILES['image'] ?? null);
    } catch (ShParagraphCommentException $exception) {
        sh_site_notice_error($exception->getMessage(), $url, 3);
    }
    sh_site_notice_success('评论已发表', $url, 3);
}

function sh_paragraph_web_thread($dsql, bool $wap): void
{
    $id = sh_paragraph_id($_GET['id'] ?? null);
    $before = sh_paragraph_id($_GET['before'] ?? 0, 0);
    $replyTo = sh_paragraph_id($_GET['reply_to'] ?? 0, 0, 2147483647);
    $uid = (int) session('pboot_ucode');
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    try {
        if (!$id || $before === false || $replyTo === false) {
            throw new ShParagraphCommentException('回复参数有误', 400);
        }
        $visible = sh_paragraph_comment_visible_sql('c');
        $root = $dsql->one("select c.xid,c.idx,c.comment,c.update_time,m.nickname from ay_member_xidcmt c
            left join ay_member m on m.ucode=c.uid where c.id=$id and $visible limit 1", 1);
        if (!$root) {
            throw new ShParagraphCommentException('评论已删除或不存在', 404);
        }
        $xid = (int) $root['xid'];
        $idx = (int) $root['idx'];
        sh_paragraph_web_check_chapter($dsql, $xid, $wap);
    } catch (ShParagraphCommentException $exception) {
        http_response_code($exception->getCode());
        exit(sh_paragraph_web_escape($exception->getMessage()));
    }
    // 旧弹层提交返回原有刷新信号，回复写入仅接受带会话令牌的 POST。
    if (!$isPost && in_array($_GET['go'] ?? '', array('go', 'del'), true)) {
        exit('reload');
    }
    require_once ROOT_PATH . '/include/site-notice.fun.php';
    $url = 'ajax.php?my=hf&pp=1&id=' . $id;
    $back = $idx ? pbcode('article', $xid) . '#xidcmt_' . $xid . '_' . $idx : 'ajax.php?my=chapter_discussion&xid=' . $xid;
    $message = '';
    $draft = '';
    if ($isPost) {
        $draft = is_string($_POST['text'] ?? null) ? $_POST['text'] : '';
        try {
            $uid = sh_paragraph_web_require_post();
            if (isset($_POST['delete_reply'])) {
                $deleteId = sh_paragraph_id($_POST['delete_reply']);
                if (!$deleteId || !$dsql->amd("update ay_member_xidcmt_re set status=0
                    where reid=$deleteId and id=$id and uid=$uid and status=1 limit 1")) {
                    throw new ShParagraphCommentException('回复已删除或无权删除', 404);
                }
            } else {
                sh_paragraph_reply_save($dsql, $id, $replyTo, $uid, $_POST['text'] ?? null, $xid, $idx);
            }
            if (!sh_site_notice_legacy_json()) {
                sh_site_notice_success(isset($_POST['delete_reply']) ? '回复已删除' : '回复已发表', $url);
            }
            header('Location: ' . $url, true, 303);
            exit;
        } catch (ShParagraphCommentException $exception) {
            $message = $exception->getMessage();
            if (sh_site_notice_requested()) {
                sh_site_notice_error($message);
            }
        }
    }
    $images = sh_paragraph_images($dsql, array($id));
    $replies = sh_paragraph_replies($dsql, $id, $before);
    $quote = null;
    if ($replyTo) {
        $quote = $dsql->one("select r.comment,m.nickname from ay_member_xidcmt_re r
            left join ay_member m on m.ucode=r.uid where r.reid=$replyTo and r.id=$id and r.status=1 limit 1", 1);
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    sh_site_notice_flash();
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>评论回复</title><style>body{margin:0;background:#f7f5f1;color:#292623;font:16px/1.6 system-ui,sans-serif}main{max-width:720px;margin:24px auto;padding:0 16px}article,form{background:#fff;padding:16px;margin:12px 0;border-radius:10px}time{font-size:.85rem;color:#626262}p,blockquote{white-space:pre-wrap;overflow-wrap:anywhere}blockquote{margin:8px 0;padding-left:12px;border-left:3px solid #c5b7a5;color:#56514b}a{color:#843c32}textarea{display:block;width:100%;box-sizing:border-box;font:inherit;margin:8px 0;padding:8px}button{font:inherit;padding:6px 18px}nav{display:flex;gap:16px}</style>';
    sh_site_notice_assets();
    echo '</head><body>';
    sh_site_notice_noscript();
    echo '<main><a href="' . sh_paragraph_web_escape($back) . '">返回' . ($idx ? '段评' : '本章说') . '</a><h1>评论回复</h1>'
        . '<article><strong>' . sh_paragraph_web_name($root['nickname']) . '</strong> <time>' . sh_paragraph_web_escape($root['update_time']) . '</time>'
        . ($root['comment'] === '' ? '' : '<p>' . sh_paragraph_web_text($root['comment']) . '</p>') . sh_paragraph_web_image($images[$id] ?? null) . '</article>';
    if ($message !== '') {
        echo '<p role="alert">' . sh_paragraph_web_escape($message) . '</p>';
    }
    if ($uid && (!$replyTo || $quote)) {
        $action = $url . ($replyTo ? '&reply_to=' . $replyTo : '');
        echo '<form method="post" id="reply" action="' . sh_paragraph_web_escape($action) . '" data-sh-notice-form><input type="hidden" name="paragraph_csrf" value="'
            . sh_paragraph_web_escape(sh_paragraph_web_token()) . '">';
        if ($quote) {
            echo '<blockquote>' . sh_paragraph_web_name($quote['nickname']) . '：' . sh_paragraph_web_text($quote['comment']) . '</blockquote> '
                . '<a href="' . sh_paragraph_web_escape($url) . '#reply">取消引用</a>';
        }
        echo '<label>写回复<textarea name="text" required maxlength="200" rows="3">' . sh_paragraph_web_escape($draft) . '</textarea></label><button>发表回复</button></form>';
    } elseif ($uid) {
        echo '<p>引用的回复已不可用。 <a href="' . sh_paragraph_web_escape($url) . '#reply">直接回复</a></p>';
    } else {
        echo '<p>请先<a href="' . sh_paragraph_web_escape(pbcode('member', 'login')) . '">登录</a>后回复。</p>';
    }
    if (!$replies) {
        echo '<p>暂无回复</p>';
    }
    foreach (array_slice($replies, 0, 20) as $row) {
        echo '<article><strong>' . sh_paragraph_web_name($row['nickname']) . '</strong> <time>' . sh_paragraph_web_escape($row['update_time']) . '</time>';
        if ((int) $row['re_id']) {
            echo '<blockquote>' . ($row['quote_comment'] === null ? '原回复已不可用'
                : sh_paragraph_web_name($row['quote_nickname']) . '：' . sh_paragraph_web_text($row['quote_comment'])) . '</blockquote>';
        }
        echo '<p>' . sh_paragraph_web_text($row['comment']) . '</p>';
        if ($uid && (int) $row['reid'] <= 2147483647) {
            $link = $url . ($before ? '&before=' . $before : '') . '&reply_to=' . (int) $row['reid'] . '#reply';
            echo '<a href="' . sh_paragraph_web_escape($link) . '">引用回复</a>';
        }
        if ($uid && $uid === (int) $row['uid']) {
            $deleteUrl = $url . ($before ? '&before=' . $before : '');
            echo '<form method="post" action="' . sh_paragraph_web_escape($deleteUrl)
                . '" data-sh-notice-form><input type="hidden" name="paragraph_csrf" value="' . sh_paragraph_web_escape(sh_paragraph_web_token())
                . '"><button name="delete_reply" value="' . (int) $row['reid'] . '">删除回复</button></form>';
        }
        echo '</article>';
    }
    echo '<nav>';
    if ($before) {
        echo '<a href="' . sh_paragraph_web_escape($url) . '">最新回复</a>';
    }
    if (count($replies) > 20) {
        echo '<a href="' . sh_paragraph_web_escape($url . '&before=' . (int) $replies[19]['reid']) . '">更早回复</a>';
    }
    echo '</nav></main></body></html>';
    exit;
}
