<?php
declare(strict_types=1);

require_once __DIR__ . '/book-review-text.fun.php';
require_once __DIR__ . '/public-profile.fun.php';

final class ShBookReviewWebException extends RuntimeException
{
}

function sh_book_review_web_id(mixed $value, int $max = 4294967295): int
{
    if (is_string($value)) {
        if (!preg_match('/\A[1-9][0-9]{0,18}\z/D', $value) || (string) (int) $value !== $value) {
            return 0;
        }
        $value = (int) $value;
    }
    return is_int($value) && $value > 0 && $value <= $max ? $value : 0;
}

function sh_book_review_web_rows($db, string $sql): array
{
    $result = $db->query($sql, 'master', null, true);
    try {
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally {
        $result->free();
    }
}

/** Only the server-managed Web session is considered, never request credentials. */
function sh_book_review_web_member($db): ?array
{
    $uid = sh_book_review_web_id(session('pboot_uid'));
    // The legacy public user code is not the review table's member ID.
    $ucode = sh_book_review_web_id(session('pboot_ucode'), PHP_INT_MAX);
    if (!$uid || !$ucode) {
        return null;
    }
    $scope = sh_book_review_web_member_scope(['id' => $uid, 'ucode' => $ucode]);
    return sh_book_review_web_rows($db, "select m.id from ay_member m where $scope limit 1")
        ? ['id' => $uid, 'ucode' => $ucode] : null;
}

function sh_book_review_web_member_scope(array $member): string
{
    return "m.id={$member['id']} and m.ucode={$member['ucode']} and m.status=1 and coalesce(cast(m.autologin as binary),'') in ('','0')";
}

function sh_book_review_web_session_proof(array $member): array
{
    return [$member['id'], $member['ucode'], session_id()];
}

function sh_book_review_web_csrf(array $member, bool $issue = false): string
{
    $proof = sh_book_review_web_session_proof($member);
    $saved = session('book_review_web_csrf');
    if (is_array($saved) && ($saved['proof'] ?? null) === $proof && is_string($saved['token'] ?? null)) {
        return $saved['token'];
    }
    if (!$issue) {
        return '';
    }
    $token = bin2hex(random_bytes(32));
    session('book_review_web_csrf', ['proof' => $proof, 'token' => $token]);
    return $token;
}

function sh_book_review_web_config($db, string $name, string $default): mixed
{
    $configured = class_exists('\core\basic\Config') ? \core\basic\Config::get($name) : null;
    return $configured ?? (sh_book_review_web_rows($db, "select value from ay_config where name='$name' limit 1")[0]['value'] ?? $default);
}

function sh_book_review_web_off(mixed $value): bool
{
    return in_array($value, ['0', 0, false], true);
}

function sh_book_review_web_reply_enabled($db): bool
{
    return !sh_book_review_web_off($GLOBALS['DISPLAY_COM'] ?? '1')
        && !sh_book_review_web_off(sh_book_review_web_config($db, 'comment_status', '1'));
}

function sh_book_review_web_needs_captcha($db): bool
{
    return !sh_book_review_web_off(sh_book_review_web_config($db, 'comment_check_code', '1'));
}

function sh_book_review_web_consume_captcha(array $member, mixed $answer, int $now): void
{
    $saved = session('book_review_web_captcha');
    unset($_SESSION['book_review_web_captcha']);
    if (!is_string($answer) || !preg_match('/\A[a-z0-9]{5}\z/iD', trim($answer))
        || !is_array($saved) || ($saved['proof'] ?? null) !== sh_book_review_web_session_proof($member)
        || ($saved['expires'] ?? 0) <= $now || !is_string($saved['answer'] ?? null)
        || !hash_equals($saved['answer'], strtolower(trim($answer)))) {
        throw new ShBookReviewWebException('验证码有误或已过期，请换一张后重试', 422);
    }
}

// The legacy WAP review board uses contentid=1 even if it has no content row.
// A real content row must still be published; no other orphan thread is visible.
const SH_BOOK_REVIEW_WEB_BOOK_JOIN = 'left join ay_content b on b.id=c.contentid';
const SH_BOOK_REVIEW_WEB_BOOK_VISIBLE = '(b.status=1 or (b.id is null and c.contentid=1))';

/** @return array{message:string,reload:bool} */
function sh_book_review_web_write($db, array $member, array $input): array
{
    $expected = sh_book_review_web_csrf($member);
    $received = $input['csrf'] ?? null;
    if (!is_string($received) || $expected === '' || !hash_equals($expected, $received)) {
        throw new ShBookReviewWebException('页面验证已过期，请刷新后重试', 403);
    }
    $review = sh_book_review_web_id($input['id'] ?? null);
    $action = $input['action'] ?? null;
    if (!$review || !in_array($action, ['reply', 'delete_review', 'delete_reply'], true)) {
        throw new ShBookReviewWebException('书评或回复参数有误', 400);
    }

    $memberScope = sh_book_review_web_member_scope($member);
    $viewer = $member['id'];
    $bookJoin = SH_BOOK_REVIEW_WEB_BOOK_JOIN;
    $bookVisible = SH_BOOK_REVIEW_WEB_BOOK_VISIBLE;
    $replyId = 0;
    if (array_key_exists('reply_id', $input)) {
        $max = $action === 'reply' ? 2147483647 : 4294967295;
        $replyId = sh_book_review_web_id($input['reply_id'], $max);
        if (!$replyId || $action === 'delete_review') {
            throw new ShBookReviewWebException('回复参数有误', 400);
        }
    }
    if ($action === 'delete_review') {
        // Removing the root hides the whole thread without deleting other members' replies.
        $sql = "delete c from ay_member_comment c $bookJoin inner join ay_member m on $memberScope
            where c.id=$review and c.uid=$viewer and c.status in (0,1) and $bookVisible";
    } elseif ($action === 'delete_reply') {
        if (!$replyId) {
            throw new ShBookReviewWebException('回复参数有误', 400);
        }
        $sql = "delete r from ay_member_comment_re r inner join ay_member_comment c on c.id=r.id and c.status=1
            $bookJoin inner join ay_member m on $memberScope
            where c.id=$review and r.reid=$replyId and r.uid=$viewer and r.status in (0,1) and $bookVisible";
    } else {
        if (!sh_book_review_web_reply_enabled($db)) {
            throw new ShBookReviewWebException('站点已关闭书评回复', 403);
        }
        $status = sh_book_review_web_off(sh_book_review_web_config($db, 'comment_verify', '1')) ? 1 : 0;
        try {
            $hex = bin2hex(sh_book_review_storage($input['text'] ?? null, 255));
        } catch (InvalidArgumentException $error) {
            throw new ShBookReviewWebException($error->getMessage(), 422);
        }
        $captcha = sh_book_review_web_needs_captcha($db);
        // Same lock, clocks and cooldown as the native App; include pending reviews and replies.
        $lock = "concat('sh-review:',md5(database()),':',$viewer)";
        if ((int) (sh_book_review_web_rows($db, "select get_lock($lock,2) as acquired")[0]['acquired'] ?? 0) !== 1) {
            throw new ShBookReviewWebException('提交过于频繁，请稍后再试', 429);
        }
        try {
            $now = time();
            $created = date('Y-m-d H:i:s', $now);
            $cutoff = date('Y-m-d H:i:s', $now - 10);
            $recent = sh_book_review_web_rows($db, "select (
                exists(select 1 from ay_member_comment where uid=$viewer and create_time>'$cutoff')
                or exists(select 1 from ay_member_comment_re where uid=$viewer and update_time>'$cutoff')
            ) as recent");
            if ((int) $recent[0]['recent'] === 1) {
                throw new ShBookReviewWebException('提交过于频繁，请稍后再试', 429);
            }
            if ($captcha) {
                sh_book_review_web_consume_captcha($member, $input['checkcode'] ?? null, $now);
            }
            $quote = $replyId ? "inner join ay_member_comment_re q on q.reid=$replyId and q.id=c.id and q.status=1" : '';
            if (!$db->amd("insert into ay_member_comment_re (id,re_id,comment,uid,likes,oppose,status,update_time)
                select c.id,$replyId,X'$hex',m.id,0,0,$status,'$created'
                from ay_member_comment c $bookJoin $quote inner join ay_member m on $memberScope
                where c.id=$review and c.status=1 and $bookVisible limit 1", null, true)) {
                throw new ShBookReviewWebException('书评或引用的回复不存在或未公开', 404);
            }
            sh_book_review_web_commit($db);
        } finally {
            try {
                sh_book_review_web_rows($db, "select release_lock($lock)");
            } catch (RuntimeException $error) {
                error_log('Web book review could not explicitly release its write lock');
            }
        }
        return ['message' => $status === 1 ? '回复已发表' : '已提交，审核通过后公开', 'reload' => false];
    }

    if (!$db->amd($sql, null, true)) {
        throw new ShBookReviewWebException('内容不存在或无权删除', 404);
    }
    sh_book_review_web_commit($db);
    return ['message' => '已删除', 'reload' => $action === 'delete_review'];
}

function sh_book_review_web_commit($db): void
{
    if (class_exists('\core\basic\Config') && \core\basic\Config::get('database.transaction')) {
        $db->commit();
    }
}

function sh_book_review_web_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sh_book_review_web_avatar(mixed $value): string
{
    $value = trim((string) $value);
    if ($value !== '' && !preg_match('~[\x00-\x20\x7f\\\\]~', $value)
        && (!preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $value) || preg_match('~^https?://~i', $value))) {
        $parts = parse_url($value);
        if (is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])) {
            return sh_book_review_web_escape(ico($value, 1));
        }
    }
    return sh_book_review_web_escape(ico('', 1));
}

function sh_book_review_web_thread($db, int $id, ?array $member): string
{
    $bookJoin = SH_BOOK_REVIEW_WEB_BOOK_JOIN;
    $bookVisible = SH_BOOK_REVIEW_WEB_BOOK_VISIBLE;
    $name = sh_public_nickname_sql('m');
    $root = sh_book_review_web_rows($db, "select c.uid,c.name,c.comment,c.create_time as stamp,$name as nickname,m.headpic
        from ay_member_comment c $bookJoin left join ay_member m on m.id=c.uid and m.status=1
        where c.id=$id and c.status=1 and $bookVisible limit 1")[0] ?? null;
    if (!$root) {
        throw new ShBookReviewWebException('书评不存在或未公开', 404);
    }
    $viewer = $member['id'] ?? 0;
    $visible = $viewer ? "(r.status=1 or (r.status=0 and r.uid=$viewer))" : 'r.status=1';
    $quoteName = sh_public_nickname_sql('qm');
    $replies = sh_book_review_web_rows($db, "select r.reid,r.uid,r.re_id,r.status,r.comment,r.update_time as stamp,
        $name as nickname,m.headpic,q.reid as quote_id,q.comment as quote_text,$quoteName as quote_name
        from ay_member_comment_re r inner join ay_member_comment c on c.id=r.id and c.status=1 $bookJoin
        left join ay_member m on m.id=r.uid and m.status=1
        left join ay_member_comment_re q on q.reid=r.re_id and q.id=r.id and q.status=1
        left join ay_member qm on qm.id=q.uid and qm.status=1 where r.id=$id and $visible and $bookVisible order by r.reid desc");

    $displayName = (int) $root['uid'] ? sh_public_nickname($root['nickname']) : sh_public_nickname($root['name'] ?: '游客');
    $name = sh_book_review_web_escape($displayName);
    $main = sh_book_review_web_item($root, $name, 'review_root_name', '', '');
    $publicCount = 0;
    $list = '';
    $canReply = $member !== null && sh_book_review_web_reply_enabled($db);
    foreach ($replies as $row) {
        $replyId = (int) $row['reid'];
        $public = (int) $row['status'] === 1;
        $publicCount += (int) $public;
        $nameForReply = sh_book_review_web_escape((int) $row['uid'] ? sh_public_nickname($row['nickname']) : '游客');
        $quote = (int) $row['re_id'] ? '<span>' . ($row['quote_id'] === null ? '原回复已不可用'
            : '@' . sh_book_review_web_escape(sh_public_nickname($row['quote_name'])) . '：'
                . sh_book_review_web_escape(sh_public_review_text($row['quote_text']))) . '</span>' : '';
        $controls = '';
        if ($public && $replyId <= 2147483647 && ($canReply || !$viewer)) {
            $controls .= '<div class="hf" onclick="hf(' . $id . ',' . $replyId . ',\'quote\')">回复 &gt;</div>';
        }
        if ($viewer && (int) $row['uid'] === $viewer) {
            $controls .= '<div class="redel" id="review_delete_' . $replyId . '" onclick="hf(' . $id . ',' . $replyId . ',\'delete_reply\')">x</div>';
        }
        $status = $public ? '' : '<span class="sh-review-unpublished">未公开 · 仅自己可见</span>';
        $list .= sh_book_review_web_item($row, $nameForReply, 'review_reply_name_' . $replyId, $quote, $controls, $status);
    }
    $label = $publicCount ? $publicCount . '条回复' : '暂无回复';
    $status = $list === '' ? '<li class="norec">暂无回复</li>' : '<li class="allrec">全部回复</li>';
    $form = '<div class="recbox" id="recbox">';
    if ($member !== null && !$canReply) {
        $form .= '<p>站点已关闭书评回复</p>';
    } else {
        $csrf = $canReply ? sh_book_review_web_csrf($member, true) : '';
        $form .= '<input type="hidden" id="re_id" value="0"><input type="hidden" id="review_csrf" value="' . $csrf . '">'
            . '<textarea class="recom" id="recom" placeholder="回复 ' . $name . '"></textarea>';
        if ($canReply && sh_book_review_web_needs_captcha($db)) {
            $form .= '<div><input type="text" id="review_checkcode" autocomplete="off" maxlength="5" placeholder="图片验证码" aria-label="图片验证码"> '
                . '<button type="button" id="review_captcha_button"><img id="review_captcha" width="150" height="45" alt="验证码，点击更换"></button></div>';
        }
        $form .= '<input type="button" class="recombtn" id="recombtn" value="' . ($canReply ? '提交回复' : '未登录')
            . '" onclick="hf(' . $id . ',0,\'go\')">';
    }

    return '<div class="reh"><div class="rex" onclick="hf()">x</div><div id="ret">' . $label . '</div></div>'
        . '<ul class="ulc" id="ulrec">' . $main . $status . $list . '</ul><div class="ulc_bg" id="ulc_bg" onclick="hf(' . $id
        . ',0,\'unquote\')"></div>' . $form . '</div>';
}

function sh_book_review_web_item(array $row, string $name, string $nameId, string $quote, string $controls, string $status = ''): string
{
    $avatar = sh_book_review_web_avatar($row['headpic']);
    $date = sh_book_review_web_escape(substr((string) $row['stamp'], 0, 10));
    $text = nl2br(sh_book_review_web_escape(sh_public_review_text($row['comment'])));
    return '<li><div class="pic"><img src="' . $avatar . '" alt=""></div><div class="info"><span id="' . $nameId . '">'
        . $name . '</span>&nbsp;&nbsp;' . $date . $status . '</div><div class="words"><p>' . $quote . $text . '</p></div>'
        . ($controls !== '' ? '<div class="cbtn">' . $controls . '</div>' : '') . '</li>';
}

function sh_book_review_web_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    exit(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function sh_book_review_web_dispatch($db): never
{
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET' && ($_GET['go'] ?? '') === '' && ($_GET['action'] ?? '') === '') {
            $member = sh_book_review_web_member($db);
            if (($_GET['book_review_token'] ?? '') === '1' || ($_GET['book_review_captcha'] ?? '') === '1') {
                if ($member === null) {
                    throw new ShBookReviewWebException('请先登录', 401);
                }
                if (($_GET['book_review_token'] ?? '') === '1') {
                    sh_book_review_web_json(['csrf' => sh_book_review_web_csrf($member, true)]);
                }
                if (!sh_book_review_web_reply_enabled($db) || !sh_book_review_web_needs_captcha($db)) {
                    throw new ShBookReviewWebException('当前无需书评验证码', 404);
                }
                $image = new \core\extend\code\Code();
                $image->codelen = 5;
                $image->width = 150;
                $image->height = 45;
                $png = $image->renderPng();
                session('book_review_web_captcha', ['proof' => sh_book_review_web_session_proof($member),
                    'expires' => time() + 300, 'answer' => $image->getCode()]);
                header('Content-Type: image/png');
                exit($png);
            }
            $id = sh_book_review_web_id($_GET['id'] ?? null);
            if (!$id) {
                throw new ShBookReviewWebException('书评参数有误', 400);
            }
            header('Content-Type: text/html; charset=UTF-8');
            exit(sh_book_review_web_thread($db, $id, $member));
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            throw new ShBookReviewWebException('请使用 POST 请求，并刷新页面后重试', 405);
        }
        $member = sh_book_review_web_member($db);
        if ($member === null) {
            throw new ShBookReviewWebException('请先登录', 401);
        }
        sh_book_review_web_json(sh_book_review_web_write($db, $member, $_POST));
    } catch (ShBookReviewWebException $error) {
        sh_book_review_web_json(['message' => $error->getMessage()], $error->getCode());
    } catch (Throwable $error) {
        error_log('Web book review unavailable (' . $error::class . ')');
        sh_book_review_web_json(['message' => '书评服务暂不可用，请稍后重试'], 503);
    }
}
