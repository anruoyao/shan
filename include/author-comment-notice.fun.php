<?php
declare(strict_types=1);

require_once __DIR__ . '/author-notice.fun.php';
require_once __DIR__ . '/public-profile.fun.php';
require_once __DIR__ . '/paragraph-comment.fun.php';

// 书评 uid 是会员 id。直接发表要与登录身份再次匹配；审核通过时只能从原记录还原读者。
function sh_author_notice_review(object $db, int $id, int $bookId, ?int $memberId = null, ?int $readerUcode = null): ?ShAuthorNoticeReceipt
{
    if ($id < 1 || $bookId < 1) {
        return null;
    }
    try {
        $row = sh_author_notice_rows($db, "select b.uid as author_uid,m.id as member_id,m.ucode,c.comment
            from ay_member_comment c inner join ay_content b on b.id=c.contentid and b.mcode=18 and b.status=1
            inner join ay_member m on m.id=c.uid and m.status=1
            where c.id=$id and b.id=$bookId and c.status='1' and c.pid=0 and coalesce(c.puid,0)=0
              and c.uid>0 and m.ucode>0 and b.uid>0 and m.ucode<>b.uid limit 1")[0] ?? null;
        if (!$row || ($memberId !== null && $memberId !== (int) $row['member_id'])
            || ($readerUcode !== null && $readerUcode !== (int) $row['ucode'])) {
            return null;
        }
        // 旧 Web 表单没有服务端必填及字数检查。正文只用于判定有效性，不进入通知。
        $text = sh_public_review_text($row['comment']);
        if (!preg_match('/[^\p{Z}\s\p{Cf}]/u', $text) || mb_strlen($text, 'UTF-8') > 360
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            return null;
        }
        return sh_author_notice_reader($db, 'review', $bookId, (int) $row['ucode'], "review:$id", 0, (int) $row['author_uid']);
    } catch (Throwable $error) {
        // 主评已经写入，提醒服务不可用不能让用户重发。
        error_log('Review notice lookup failed: ' . get_class($error));
        return null;
    }
}

// 段评 uid 已是 ucode；作品一律由已公开的章节反查，不接受客户端指定的作品或作者。
function sh_author_notice_paragraph(object $db, int $id, int $xid, int $idx, int $readerUcode): ?ShAuthorNoticeReceipt
{
    if ($id < 1 || $xid < 1 || $idx < 1 || $idx >= SH_PARAGRAPH_COMMENT_DELETED_BIT || $readerUcode < 1) {
        return null;
    }
    try {
        $visible = sh_paragraph_comment_visible_sql('c');
        $row = sh_author_notice_rows($db, "select b.id,b.uid from ay_member_xidcmt c
            inner join ay_article a on a.xid=c.xid and a.status=1
            inner join ay_content b on b.id=a.id and b.mcode=18 and b.status=1
            inner join ay_member m on m.ucode=c.uid and m.status=1
            where c.id=$id and c.xid=$xid and c.idx=$idx and c.uid=$readerUcode and $visible
              and b.uid>0 and c.uid<>b.uid limit 1")[0] ?? null;
        if ($row) {
            return sh_author_notice_reader($db, 'paragraph', (int) $row['id'], $readerUcode, "paragraph:$id", 0, (int) $row['uid']);
        }
    } catch (Throwable $error) {
        // 提醒失败不影响已公开的段评（含纯图片段评）。
        error_log('Paragraph notice lookup failed: ' . get_class($error));
    }
    return null;
}
