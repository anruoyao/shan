<?php

require_once __DIR__ . '/paragraph-comment.fun.php';

class ShParagraphCommentException extends RuntimeException
{
}

function sh_paragraph_id($value, int $min = 1, int $max = 4294967295)
{
    return is_int($value) || is_string($value)
        ? filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => $min, 'max_range' => $max)))
        : false;
}

function sh_paragraph_text_sql($text, int $limit, bool $allowEmpty = false): string
{
    if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
        throw new ShParagraphCommentException('请输入有效的评论内容', 422);
    }
    $text = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $text);
    if (!$allowEmpty && $text === '') {
        throw new ShParagraphCommentException('请输入评论内容', 422);
    }
    if (mb_strlen($text, 'UTF-8') > $limit) {
        throw new ShParagraphCommentException('内容最多 ' . $limit . ' 字', 422);
    }
    // 旧表使用 MySQL utf8，四字节字符按 HTML 实体存储。
    $encoded = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $encoded = preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', function ($match) {
        return '&#' . mb_ord($match[0], 'UTF-8') . ';';
    }, $encoded);
    if (mb_strlen($encoded, 'UTF-8') > 1000) {
        throw new ShParagraphCommentException('特殊符号过多，请缩短后重试', 422);
    }
    return $encoded === '' ? "''" : "X'" . bin2hex($encoded) . "'";
}

function sh_paragraph_media_ready($dsql): bool
{
    static $ready = null;
    if ($ready === null) {
        $result = $dsql->query("select 1 from information_schema.TABLES
            where TABLE_SCHEMA=database() and TABLE_NAME='ay_member_xidcmt_media' and TABLE_TYPE='BASE TABLE'");
        $ready = (bool) $result->fetch_row();
        $result->free();
    }
    return $ready;
}

function sh_paragraph_image_payload(array $row): array
{
    return array('url' => ico($row['path'], 1), 'width' => (int) $row['width'], 'height' => (int) $row['height']);
}

function sh_paragraph_images($dsql, array $ids): array
{
    if (!$ids || !sh_paragraph_media_ready($dsql)) {
        return array();
    }
    $ids = implode(',', array_map('intval', $ids));
    $visible = sh_paragraph_comment_visible_sql('c');
    $result = $dsql->query("select m.comment_id,m.path,m.width,m.height from ay_member_xidcmt_media m
        inner join ay_member_xidcmt c on c.id=m.comment_id where m.comment_id in ($ids) and $visible");
    $images = array();
    while ($row = $result->fetch_assoc()) {
        $images[(int) $row['comment_id']] = sh_paragraph_image_payload($row);
    }
    $result->free();
    return $images;
}

function sh_paragraph_store_image(array $file, int $xid): array
{
    $tmp = $file['tmp_name'] ?? null;
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
        || !($bytes = filesize($tmp)) || $bytes > 4 * 1024 * 1024) {
        throw new ShParagraphCommentException('请上传 4 MB 以内的图片', 422);
    }
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP), true)
        || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 4096) {
        throw new ShParagraphCommentException('请选择边长不超过 4096 像素的 JPG、PNG 或 WebP 图片', 422);
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp') || !(imagetypes() & IMG_WEBP)) {
        throw new ShParagraphCommentException('图片服务暂不可用', 503);
    }
    $data = @file_get_contents($tmp);
    $source = is_string($data) ? @imagecreatefromstring($data) : false;
    if (!$source) {
        throw new ShParagraphCommentException('无法读取图片，请重新选择', 422);
    }
    $scale = min(1, 1600 / max($info[0], $info[1]));
    $width = max(1, (int) round($info[0] * $scale));
    $height = max(1, (int) round($info[1] * $scale));
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
    imagedestroy($source);

    $dir = '/uploads/paragraph-comments/' . $xid;
    $path = $dir . '/' . bin2hex(random_bytes(16)) . '.webp';
    $absolute = ROOT_PATH . $path;
    if (!is_dir(ROOT_PATH . $dir) && !@mkdir(ROOT_PATH . $dir, 0755, true) && !is_dir(ROOT_PATH . $dir)) {
        throw new ShParagraphCommentException('无法保存图片，请稍后重试', 503);
    }
    // 用独占文件句柄写入，确保不会覆盖已有图片。
    $output = @fopen($absolute, 'xb');
    if (!$output) {
        throw new ShParagraphCommentException('无法保存图片，请稍后重试', 503);
    }
    try {
        $saved = @imagewebp($image, $output, 86);
        $stat = fstat($output);
    } finally {
        fclose($output);
        imagedestroy($image);
        if (empty($saved) || empty($stat['size'])) {
            @unlink($absolute);
        }
    }
    if (!$saved || empty($stat['size'])) {
        throw new ShParagraphCommentException('无法保存图片，请稍后重试', 503);
    }
    return array('path' => $path, 'width' => $width, 'height' => $height, 'byte_size' => $stat['size']);
}

function sh_paragraph_publish($dsql, int $xid, int $idx, int $uid, $text, int $limit, ?array $file, bool $web = true): array
{
    if ($uid < 1 || $xid < 1 || $idx < 1 || $idx >= SH_PARAGRAPH_COMMENT_DELETED_BIT) {
        throw new ShParagraphCommentException('章节、段落或账号参数有误', 400);
    }
    $hasImage = $file !== null && ($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE;
    $literal = sh_paragraph_text_sql($text, $limit, $hasImage);
    if ($hasImage && !sh_paragraph_media_ready($dsql)) {
        throw new ShParagraphCommentException('图片功能暂不可用，可先发送文字评论', 503);
    }
    $now = get_datetime();
    $deletedIdx = $idx + SH_PARAGRAPH_COMMENT_DELETED_BIT;
    $storedIdx = $hasImage ? $deletedIdx : $idx;
    $duplicate = $literal === "''" ? '' : "or (c.xid=$xid and c.idx in ($idx,$deletedIdx) and binary c.comment=$literal)";
    $image = $hasImage ? sh_paragraph_store_image($file, $xid) : null;
    $keepFile = false;
    if ($image) {
        $absolute = ROOT_PATH . $image['path'];
        register_shutdown_function(static function () use ($absolute, &$keepFile) {
            if (!$keepFile) {
                @unlink($absolute);
            }
        });
    }
    try {
        // 有图片时先写入隐藏主评，图片记录就绪后再公开，避免出现无图的半成品。
        $saved = $dsql->amd("insert into ay_member_xidcmt (xid,idx,comment,uid,update_time)
            select a.xid,$storedIdx,$literal,$uid,'$now' from ay_article a
            inner join ay_content b on b.id=a.id and b.status=1
            where a.xid=$xid and a.status=1 and not exists (select 1 from ay_member_xidcmt c
                where c.uid=$uid and c.update_time>=date_sub('$now', interval 1 minute)
                and (c.update_time>=date_sub('$now', interval 10 second) $duplicate))");
        if (!$saved) {
            throw new ShParagraphCommentException('章节不可评论或发布过于频繁，请稍后重试', 429);
        }
        $id = (int) $dsql->insertId();
        if ($image) {
            $pathHex = bin2hex($image['path']);
            $linked = $dsql->amd("insert into ay_member_xidcmt_media
                (comment_id,path,mime_type,width,height,byte_size,created_at)
                values ($id,X'$pathHex','image/webp',{$image['width']},{$image['height']},{$image['byte_size']},'$now')");
            if (!$linked) {
                throw new ShParagraphCommentException('无法关联图片，请稍后重试', 503);
            }
            // 媒体表先提交，避免旧 MyISAM 主评公开时还读不到 InnoDB 媒体记录。
            $dsql->query('COMMIT');
            $keepFile = true;
            $published = $dsql->amd("update ay_member_xidcmt c inner join ay_article a on a.xid=c.xid and a.status=1
                inner join ay_content b on b.id=a.id and b.status=1
                set c.idx=$idx where c.id=$id and c.idx=$deletedIdx and c.uid=$uid");
            if (!$published) {
                throw new ShParagraphCommentException('章节已不可评论', 404);
            }
        }
    } finally {
        if ($image && !$keepFile) {
            @unlink($absolute);
        }
    }
    require_once __DIR__ . '/author-comment-notice.fun.php';
    sh_author_notice_paragraph($dsql, $id, $xid, $idx, $uid)?->auditReader($dsql, $web);
    return array('id' => $id, 'comment' => $literal === "''" ? '' : hex2bin(substr($literal, 2, -1)),
        'update_time' => $now, 'image' => $image ? sh_paragraph_image_payload($image) : null);
}

function sh_paragraph_reply_save($dsql, int $id, int $replyTo, int $uid, $text, int $xid, int $idx): int
{
    if ($id < 1 || $uid < 1 || $xid < 1 || $idx < 0 || $idx >= SH_PARAGRAPH_COMMENT_DELETED_BIT
        || $replyTo < 0 || $replyTo > 2147483647) {
        throw new ShParagraphCommentException('回复参数有误', 400);
    }
    $literal = sh_paragraph_text_sql($text, 200);
    $visible = sh_paragraph_comment_visible_sql('c');
    $quote = $replyTo ? "inner join ay_member_xidcmt_re q on q.reid=$replyTo and q.id=c.id and q.status=1" : '';
    $saved = $dsql->amd("insert into ay_member_xidcmt_re (id,re_id,comment,uid,status,update_time)
        select c.id,$replyTo,$literal,$uid,1,NOW() from ay_member_xidcmt c
        inner join ay_article a on a.xid=c.xid and a.status=1
        inner join ay_content b on b.id=a.id and b.status=1 $quote
        where c.id=$id and c.xid=$xid and c.idx=$idx and $visible
        and not exists (select 1 from ay_member_xidcmt_re r where r.id=$id and r.uid=$uid
            and r.re_id=$replyTo and binary r.comment=$literal and r.update_time>=date_sub(NOW(), interval 1 minute))");
    if (!$saved) {
        throw new ShParagraphCommentException('评论或引用已不可用，或刚刚已提交相同回复', 409);
    }
    return (int) $dsql->insertId();
}

function sh_paragraph_replies($dsql, int $id, int $before = 0): array
{
    $older = $before ? "and r.reid<$before" : '';
    $visible = sh_paragraph_comment_visible_sql('c');
    $result = $dsql->query("select r.reid,r.id,r.re_id,r.uid,r.comment,r.update_time,m.nickname,m.headpic,
        q.comment as quote_comment,qm.nickname as quote_nickname from ay_member_xidcmt_re r
        inner join ay_member_xidcmt c on c.id=r.id and $visible
        left join ay_member m on m.ucode=r.uid
        left join ay_member_xidcmt_re q on q.reid=r.re_id and q.id=r.id and q.status=1
        left join ay_member qm on qm.ucode=q.uid
        where r.id=$id and r.status=1 $older order by r.reid desc limit 21");
    $rows = array();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}
