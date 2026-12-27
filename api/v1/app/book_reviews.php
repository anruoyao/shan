<?php
declare(strict_types=1);

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/include/public-profile.fun.php';
require_once dirname(__DIR__, 3) . '/include/book-review-text.fun.php';
require_once __DIR__ . '/book_review_captcha.php';

const APP_BOOK_REVIEW_SIZE = 20;
const APP_BOOK_REVIEW_MAX_PAGE = 10000;
const APP_BOOK_REVIEW_BOOK = 'b.mcode=18 and b.status=1';

final class AppBookReviewException extends RuntimeException
{
}

function app_api_book_review_id(mixed $value, string $message, int $max = 4294967295): int
{
    if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $value)) {
        $value = (int) $value;
    }
    if (!is_int($value) || $value < 1 || $value > $max) {
        throw new AppBookReviewException($message, 400);
    }
    return $value;
}

function app_api_book_review_config_off(mixed $value): bool
{
    return in_array($value, ['0', 0, false], true);
}

function app_api_book_review_write_block(): string
{
    global $DISPLAY_COM;
    if (app_api_book_review_config_off($DISPLAY_COM ?? '1')
        || app_api_book_review_config_off(app_api_site_config('comment_status', '1'))) {
        return '站点已关闭书评发布';
    }
    return '';
}

function app_api_book_review_storage(mixed $value, int $limit): string
{
    try {
        return sh_book_review_storage($value, $limit);
    } catch (InvalidArgumentException $error) {
        throw new AppBookReviewException($error->getMessage(), 422, $error);
    }
}

function app_api_book_review_visible(string $alias, int $viewerId): string
{
    $published = "$alias.status='1'";
    return $viewerId > 0 ? "($published or ($alias.status='0' and $alias.uid=$viewerId))" : $published;
}

function app_api_book_review_rows(string $sql): array
{
    global $dsql;
    // Moderation and just-published rows must not be read from a stale replica.
    $result = $dsql->query($sql, 'master', null, true);
    try {
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally {
        $result->free();
    }
}

function app_api_book_review_avatar(mixed $value): string
{
    $path = trim((string) $value);
    if ($path === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $path)) {
        return '';
    }
    $parts = parse_url($path);
    if (!$parts || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    if (isset($parts['scheme'])) {
        return in_array(strtolower($parts['scheme']), ['http', 'https'], true) && !empty($parts['host']) ? $path : '';
    }
    return isset($parts['host']) || empty($parts['path']) ? '' : app_api_cover($path);
}

function app_api_book_review_payload(array $row): array
{
    $code = (int) ($row['author_code'] ?? 0);
    $name = (int) $row['uid'] === 0
        ? sh_public_nickname(($row['name'] ?? '') ?: '游客') : sh_public_nickname($row['nickname']);
    return [
        'id' => (int) $row['id'],
        'author' => $name,
        'author_code' => $code,
        'avatar' => app_api_book_review_avatar($row['headpic'] ?? ''),
        'text' => sh_public_review_text($row['comment']),
        'created_at' => (string) $row['created_at'],
        'is_public' => (string) $row['status'] === '1'
    ];
}

function app_api_book_review_page(int $page, int $total, int $publicCount): array
{
    return [
        'page' => $page,
        'next_page' => $page < APP_BOOK_REVIEW_MAX_PAGE && $page * APP_BOOK_REVIEW_SIZE < $total ? $page + 1 : null,
        'total' => $total,
        'public_count' => $publicCount
    ];
}

function app_api_book_review_list_data(int $bookId, int $page, int $viewerId, string $writeBlock): array
{
    $bookScope = APP_BOOK_REVIEW_BOOK . " and b.id=$bookId";
    $book = app_api_book_review_rows("select b.id from ay_content b where $bookScope limit 1");
    if (!$book) {
        throw new AppBookReviewException('作品不存在或未公开', 404);
    }
    $visible = app_api_book_review_visible('c', $viewerId);
    $scope = "$bookScope and c.update_user='' and $visible";
    $from = 'from ay_member_comment c inner join ay_content b on b.id=c.contentid';
    $count = app_api_book_review_rows("select count(*) as total,count(case when c.status='1' then 1 end) as public_count
        $from where $scope")[0];
    $offset = ($page - 1) * APP_BOOK_REVIEW_SIZE;
    $size = APP_BOOK_REVIEW_SIZE;
    $rows = [];
    if ($offset < (int) $count['total']) {
        $nickname = sh_public_nickname_sql('m');
        $rows = app_api_book_review_rows("select c.id,c.name,c.comment,c.uid,c.status,c.create_time as created_at,
            m.ucode as author_code,$nickname as nickname,m.headpic,
            case when c.status='1' then (select count(*) from ay_member_comment_re r where r.id=c.id and r.status='1') else 0 end as reply_count,
            case when c.status='1' then (select r.comment from ay_member_comment_re r where r.id=c.id and r.status='1' order by r.reid desc limit 1) end as latest_reply
            $from left join ay_member m on m.id=c.uid and m.status=1
            where $scope order by c.id desc limit $offset,$size");
    }
    return app_api_book_review_page($page, (int) $count['total'], (int) $count['public_count']) + [
        'book_id' => $bookId,
        'list' => array_map(static function (array $row): array {
            return app_api_book_review_payload($row) + [
                'reply_count' => (int) $row['reply_count'],
                'latest_reply' => mb_substr(sh_public_review_text($row['latest_reply']), 0, 120, 'UTF-8')
            ];
        }, $rows),
        'write_block_reason' => $writeBlock
    ];
}

function app_api_book_review_detail_data(int $reviewId, int $page, int $viewerId, string $writeBlock): array
{
    $visible = app_api_book_review_visible('c', $viewerId);
    $bookScope = APP_BOOK_REVIEW_BOOK;
    $scope = "c.id=$reviewId and c.update_user='' and $bookScope";
    $from = 'from ay_member_comment c inner join ay_content b on b.id=c.contentid';
    $nickname = sh_public_nickname_sql('m');
    $rows = app_api_book_review_rows("select c.id,c.contentid,c.name,c.comment,c.uid,c.status,c.create_time as created_at,
        m.ucode as author_code,$nickname as nickname,m.headpic $from
        left join ay_member m on m.id=c.uid and m.status=1 where $scope and $visible limit 1");
    if (!$rows) {
        throw new AppBookReviewException('书评不存在或未公开', 404);
    }
    $original = $rows[0];
    $review = app_api_book_review_payload($original);
    $replies = [];
    $total = 0;
    $publicCount = 0;
    if ($review['is_public']) {
        $replyVisibility = app_api_book_review_visible('r', $viewerId);
        $thread = "$from inner join ay_member_comment_re r on r.id=c.id";
        $where = "$scope and c.status='1' and $replyVisibility";
        $counts = app_api_book_review_rows("select count(*) as total,count(case when r.status='1' then 1 end) as public_count
            $thread where $where")[0];
        $total = (int) $counts['total'];
        $publicCount = (int) $counts['public_count'];
        $offset = ($page - 1) * APP_BOOK_REVIEW_SIZE;
        $size = APP_BOOK_REVIEW_SIZE;
        if ($offset < $total) {
            $quoteName = sh_public_nickname_sql('qm');
            $replies = app_api_book_review_rows("select r.reid as id,r.comment,r.uid,r.status,r.update_time as created_at,
                m.ucode as author_code,$nickname as nickname,m.headpic,q.reid as quote_id,q.comment as quote_text,$quoteName as quote_author
                $thread left join ay_member m on m.id=r.uid and m.status=1
                left join ay_member_comment_re q on q.reid=r.re_id and q.id=r.id and q.status='1'
                left join ay_member qm on qm.id=q.uid and qm.status=1
                where $where order by r.reid desc limit $offset,$size");
        }
    } else {
        $writeBlock = '未公开的书评不能回复';
    }
    $review['reply_count'] = $publicCount;
    return app_api_book_review_page($page, $total, $publicCount) + [
        'book_id' => (int) $original['contentid'],
        'review' => $review,
        'list' => array_map(static function (array $row): array {
            return app_api_book_review_payload($row) + [
                'quote' => $row['quote_id'] === null ? null : [
                    'author' => sh_public_nickname($row['quote_author']),
                    'text' => sh_public_review_text($row['quote_text'])
                ]
            ];
        }, $replies),
        'write_block_reason' => $writeBlock
    ];
}

function app_api_book_review_require_open(): void
{
    if (($block = app_api_book_review_write_block()) !== '') {
        throw new AppBookReviewException($block, 403);
    }
}

function app_api_book_review_commit(): void
{
    global $dsql;
    if (class_exists('\core\basic\Config') && \core\basic\Config::get('database.transaction')) {
        $dsql->commit();
    }
}

function app_api_book_review_locked(int $viewer, callable $action): array
{
    // Shared by issue and write. MySQL 5.5 allows only one advisory lock per
    // connection, so never acquire another named lock inside this callback.
    $lock = "concat('sh-review:',md5(database()),':',$viewer)";
    if ((int) (app_api_book_review_rows("select get_lock($lock,2) as acquired")[0]['acquired'] ?? 0) !== 1) {
        throw new AppBookReviewException('操作过于频繁，请稍后再试', 429);
    }
    try {
        return $action();
    } finally {
        try {
            app_api_book_review_rows("select release_lock($lock)");
        } catch (RuntimeException $error) {
            // A disconnected DB releases locks automatically. Do not replace
            // the underlying outcome (in particular, a successful receipt).
            error_log('App book review could not explicitly release its write lock');
        }
    }
}

function app_api_book_review_save(array $user, array $input, bool $reply, string $token): array
{
    global $dsql;
    $viewer = (int) $user['id'];
    $code = (int) $user['ucode'];
    if ($viewer < 1 || $code < 1) {
        throw new AppBookReviewException('请先登录', 401);
    }
    app_api_book_review_require_open();
    $key = $reply ? 'review_id' : 'book_id';
    $target = app_api_book_review_id($input[$key] ?? null, $reply ? '书评 ID 无效' : '作品 ID 无效');
    $quote = $reply && isset($input['reply_id'])
        ? app_api_book_review_id($input['reply_id'], '回复 ID 无效', 2147483647) : 0;
    $status = app_api_book_review_config_off(app_api_site_config('comment_verify', '1')) ? 1 : 0;
    $hex = bin2hex(app_api_book_review_storage($input['text'] ?? null, $reply ? 255 : 360));
    $saved = app_api_book_review_locked($viewer, static function () use ($dsql, $viewer, $code, $status, $token, $reply, $quote, $target, $input, $hex, $key): array {
        // The cooldown also sees recent web rows for this account, including pending ones.
        $bookScope = APP_BOOK_REVIEW_BOOK;
        $member = "inner join ay_member m on m.id=$viewer and m.ucode=$code and m.status=1";
        // Website rows use PHP's site time zone, which may differ from MySQL's.
        $timestamp = time();
        $now = date('Y-m-d H:i:s', $timestamp);
        $cutoff = date('Y-m-d H:i:s', $timestamp - 10);
        $recent = app_api_book_review_rows("select (
            exists(select 1 from ay_member_comment where uid=$viewer and create_time>'$cutoff')
            or exists(select 1 from ay_member_comment_re where uid=$viewer and update_time>'$cutoff')
        ) as recent");
        if ((int) $recent[0]['recent'] === 1) {
            throw new AppBookReviewException('提交过于频繁，请稍后再试', 429);
        }
        if (app_api_book_review_captcha_required()) {
            app_api_book_review_consume_captcha($viewer, $target, $reply, $token, $input, $timestamp);
        }
        if ($reply) {
            $quoteJoin = $quote === 0 ? '' : "inner join ay_member_comment_re q on q.reid=$quote and q.id=c.id and q.status='1'";
            $sql = "insert into ay_member_comment_re (id,re_id,comment,uid,likes,oppose,status,update_time)
                select c.id,$quote,X'$hex',m.id,0,0,'$status','$now'
                from ay_member_comment c inner join ay_content b on b.id=c.contentid
                $quoteJoin $member where c.id=$target and c.status='1' and c.update_user='' and $bookScope limit 1";
        } else {
            $sql = "insert into ay_member_comment
                (pid,contentid,name,comment,uid,puid,likes,oppose,status,user_ip,user_os,user_bs,create_time,update_user,update_time)
                select 0,b.id,'',X'$hex',m.id,0,0,0,'$status','','App','App','$now','','$now'
                from ay_content b $member where b.id=$target and $bookScope limit 1";
        }
        if (!$dsql->amd($sql, null, true)) {
            throw new AppBookReviewException($reply ? '书评或所回复的内容不存在或未公开' : '作品不存在或未公开', 404);
        }
        $id = (int) $dsql->insertId();
        // Legacy MyISAM commits immediately; also commit before releasing the
        // lock on installations opting into transactions on converted tables.
        app_api_book_review_commit();
        if ($id < 1) {
            throw new RuntimeException('Book review insert did not return an ID');
        }
        return ['id' => $id, $key => $target, 'is_public' => $status === 1];
    });
    if (!$reply && $saved['is_public']) {
        require_once dirname(__DIR__, 3) . '/include/author-comment-notice.fun.php';
        sh_author_notice_review($dsql, $saved['id'], $target, $viewer, $code)?->auditReader($dsql, false);
    }
    return $saved;
}

function app_api_book_review_private_headers(): void
{
    header('Cache-Control: private, no-store, max-age=0');
    header('Vary: Authorization, X-Token', false);
}

function app_api_book_review_json_body(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json') {
        throw new AppBookReviewException('请使用 JSON 请求', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        throw new AppBookReviewException('JSON 请求过大', 413);
    }
    $body = json_decode($raw, false, 16);
    if (!($body instanceof stdClass)) {
        throw new AppBookReviewException('JSON 请求格式无效', 400);
    }
    return get_object_vars($body);
}

function app_api_book_review_handle(bool $detail): void
{
    app_api_book_review_private_headers();
    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求');
    }
    try {
        $user = app_api_current_user($method === 'POST', true);
        if ($method === 'POST') {
            $data = app_api_book_review_save($user, app_api_book_review_json_body(), $detail, app_api_token(true));
            $message = $data['is_public'] ? ($detail ? '回复已发布' : '书评已发布') : '已提交，审核通过后公开';
        } else {
            $page = app_api_book_review_id($_GET['page'] ?? 1, '书评页码无效', APP_BOOK_REVIEW_MAX_PAGE);
            $viewer = (int) ($user['id'] ?? 0);
            $writeBlock = app_api_book_review_write_block();
            $data = $detail
                ? app_api_book_review_detail_data(app_api_book_review_id($_GET['review_id'] ?? null, '书评 ID 无效'), $page, $viewer, $writeBlock)
                : app_api_book_review_list_data(app_api_book_review_id($_GET['book_id'] ?? null, '作品 ID 无效'), $page, $viewer, $writeBlock);
            $data['captcha_required'] = $data['write_block_reason'] === '' && app_api_book_review_captcha_required();
            $message = 'ok';
        }
    } catch (AppBookReviewException $error) {
        app_api_fail($error->getCode(), $error->getMessage());
        return;
    } catch (RuntimeException $error) {
        app_api_fail(503, '书评服务暂不可用，请稍后再试');
        return;
    }
    app_api_ok($data, $message);
}

function app_api_book_reviews(): void
{
    app_api_book_review_handle(false);
}

function app_api_book_reviews_detail(): void
{
    app_api_book_review_handle(true);
}
