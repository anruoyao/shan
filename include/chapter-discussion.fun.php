<?php
require_once __DIR__ . '/paragraph-comment.fun.php';

// idx=0 专供 Web 本章说，idx>=1 继续作为正文段落索引。App 的 paragraph=0 计数接口保持原契约。
function sh_chapter_discussion_page($dsql)
{
    $xid = filter_var($_GET['xid'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    if (!$xid) {
        http_response_code(400);
        exit('章节参数有误');
    }
    $chapter = $dsql->one("select a.xid,a.id,a.xtitle,a.content,b.mcode,b.gid from ay_article a
        inner join ay_content b on b.id=a.id and b.status=1
        where a.xid=$xid and a.status=1 limit 1", 1);
    if (!$chapter) {
        http_response_code(404);
        exit('章节不存在');
    }
    global $vip_all, $free_chapter, $AUTO_STATIC;
    if ((int) $chapter['gid'] > 0 || $vip_all !== '') {
        // 讨论入口必须走与正文相同的权限判断；关闭静态快捷分支，并使用哨兵正文，
        // 避免正文中的字面量 {697} 被误当作权限标记。
        $oldAutoStatic = $AUTO_STATIC;
        $AUTO_STATIC = '0';
        $checked = checkuid($chapter['mcode'], $chapter['id'], $xid, 'chapter-discussion', 'wap');
        $AUTO_STATIC = $oldAutoStatic;
        $parts = explode('{697}', (string) $checked, 2);
        if (!empty($parts[1])) {
            $first = $dsql->one('select xid from ay_article where status=1 and id=' . (int) $chapter['id'] . ' order by xid asc limit ' . max(0, (int) $free_chapter) . ',1', 1);
            if ($first && $xid >= (int) $first['xid']) {
                http_response_code(403);
                exit('请先解锁本章后查看本章说');
            }
        }
    }
    $uid = (int) session('pboot_ucode');
    $token = session('chapter_discussion_csrf');
    if (!is_array($token) || ($token['uid'] ?? 0) !== $uid) {
        $token = array('uid' => $uid, 'value' => bin2hex(random_bytes(32)));
        session('chapter_discussion_csrf', $token);
    }
    $visible = sh_paragraph_comment_visible_sql('c');
    $message = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $submitted = $_POST['csrf'] ?? '';
        if (!$uid || !is_string($submitted) || !hash_equals($token['value'], $submitted)) {
            http_response_code(403);
            exit('请登录并刷新页面后重试');
        }
        $text = $_POST['comment'] ?? '';
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || trim($text) === '' || mb_strlen(trim($text), 'UTF-8') > 200
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            $message = '请输入 1 至 200 字的评论';
        } else {
            $encoded = htmlspecialchars(trim($text), ENT_QUOTES, 'UTF-8');
            $encoded = preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', function ($match) {
                return '&#' . mb_ord($match[0], 'UTF-8') . ';';
            }, $encoded);
            if (mb_strlen($encoded, 'UTF-8') > 1000) {
                $message = '特殊符号过多，请缩短评论';
            } else {
                $hex = bin2hex($encoded);
                $saved = $dsql->amd("insert into ay_member_xidcmt (xid,idx,comment,uid,update_time)
                    select a.xid,0,X'$hex',$uid,NOW() from ay_article a
                    inner join ay_content b on b.id=a.id and b.status=1 where a.xid=$xid and a.status=1
                    and not exists(select 1 from ay_member_xidcmt c where c.uid=$uid and
                        (c.update_time>=date_sub(NOW(),interval 10 second) or
                        (c.xid=$xid and c.idx in (0," . SH_PARAGRAPH_COMMENT_DELETED_BIT . ") and binary c.comment=X'$hex'
                        and c.update_time>=date_sub(NOW(),interval 1 minute))))");
                if ($saved) {
                    header('Location: ?my=chapter_discussion&xid=' . $xid, true, 303);
                    exit;
                }
                $message = '刚刚已发表评论，请稍后再试';
            }
        }
    }
    $before = filter_var($_GET['before'] ?? 0, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0))) ?: 0;
    $older = $before ? "and c.id<$before" : '';
    $rows = (array) $dsql->all("select c.id,c.comment,c.update_time,m.nickname from ay_member_xidcmt c
        left join ay_member m on m.ucode=c.uid where c.xid=$xid and c.idx=0 and $visible $older order by c.id desc limit 21", 1);
    $e = static function ($value) {
        return htmlspecialchars(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>本章说</title><style>body{margin:0;background:#f7f5f1;color:#292623;font:16px/1.7 system-ui,sans-serif}main{max-width:760px;margin:32px auto;padding:0 16px}article,form{background:#fff;padding:20px;margin:16px 0;border-radius:12px}p{white-space:pre-wrap;overflow-wrap:anywhere}textarea{box-sizing:border-box;width:100%;padding:12px;font:inherit}button{padding:10px 20px;cursor:pointer}time{font-size:13px;color:#777}a{color:#963f37}nav{display:flex;gap:20px}</style><main><a href="' . $e(pbcode('article', $xid)) . '">返回章节</a><h1>本章说</h1><p>' . $e($chapter['xtitle']) . '</p>';
    if ($message) {
        echo '<p role="alert">' . $e($message) . '</p>';
    }
    if ($uid) {
        echo '<form method="post" action="?my=chapter_discussion&amp;xid=' . $xid . '"><input type="hidden" name="csrf" value="' . $e($token['value']) . '"><label>发表本章说<textarea name="comment" maxlength="200" rows="3" required></textarea></label><button>发表评论</button></form>';
    } else {
        echo '<p>请先<a href="' . $e(pbcode('member', 'login')) . '">登录</a>后评论。</p>';
    }
    if (!$rows) {
        echo '<p>本章还没有讨论，来分享你的看法吧。</p>';
    }
    foreach (array_slice($rows, 0, 20) as $row) {
        $name = trim((string) ($row['nickname'] ?? ''));
        if ($name === '' || filter_var($name, FILTER_VALIDATE_EMAIL)) {
            $name = '读者';
        }
        echo '<article><strong>' . $e($name) . '</strong> <time>' . $e($row['update_time']) . '</time><p>' . $e($row['comment']) . '</p>';
        $id = (int) $row['id'];
        $replies = (array) $dsql->all("select r.comment,r.update_time,m.nickname from ay_member_xidcmt_re r left join ay_member m on m.ucode=r.uid
            where r.id=$id and r.status=1 order by r.reid desc limit 10", 1);
        foreach ($replies as $reply) {
            $replyName = trim((string) ($reply['nickname'] ?? ''));
            if ($replyName === '' || filter_var($replyName, FILTER_VALIDATE_EMAIL)) {
                $replyName = '读者';
            }
            echo '<blockquote><strong>' . $e($replyName) . '</strong><p>' . $e($reply['comment']) . '</p></blockquote>';
        }
        echo '</article>';
    }
    echo '<nav>';
    if ($before) {
        echo '<a href="?my=chapter_discussion&amp;xid=' . $xid . '">最新讨论</a>';
    }
    if (count($rows) > 20) {
        echo '<a href="?my=chapter_discussion&amp;xid=' . $xid . '&amp;before=' . (int) $rows[19]['id'] . '">更早讨论</a>';
    }
    echo '</nav></main></html>';
    exit;
}
