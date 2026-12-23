<?php
declare(strict_types=1);

defined('IS_INDEX') || exit('Forbidden');

const APP_BOOK_REVIEW_CAPTCHA_REQUIRED = 460;
const APP_BOOK_REVIEW_CAPTCHA_LENGTH = 5;
const APP_BOOK_REVIEW_CAPTCHA_LIFETIME = 300;
const APP_BOOK_REVIEW_CAPTCHA_COOLDOWN = 5;

function app_api_book_review_captcha_required(): bool
{
    // Missing configuration defaults to verification ON, just like web writes.
    return !app_api_book_review_config_off(app_api_site_config('comment_check_code', '1'));
}

function app_api_book_review_captcha_hash(string $id, string $answer, string $token): string
{
    return hash_hmac('sha256', $id . ':' . strtolower($answer), $token);
}

/** Issue a single active challenge for a real App account and one target. */
function app_api_book_review_issue_captcha(int $viewer, int $target, bool $reply, string $token): array
{
    global $dsql;
    return app_api_book_review_locked($viewer, static function () use ($dsql, $viewer, $target, $reply, $token): array {
        $now = time();
        $recent = app_api_book_review_rows("select issued_at from ay_app_book_review_captcha where uid=$viewer limit 1");
        if ($recent && $now - (int) $recent[0]['issued_at'] < APP_BOOK_REVIEW_CAPTCHA_COOLDOWN) {
            throw new AppBookReviewException('验证码获取过于频繁，请稍后重试', 429);
        }
        $book = APP_BOOK_REVIEW_BOOK;
        $exists = $reply
            ? "select c.id from ay_member_comment c inner join ay_content b on b.id=c.contentid
                where c.id=$target and c.status='1' and c.update_user='' and $book limit 1"
            : "select b.id from ay_content b where b.id=$target and $book limit 1";
        if (!app_api_book_review_rows($exists)) {
            throw new AppBookReviewException($reply ? '书评不存在或未公开' : '作品不存在或未公开', 404);
        }
        // Reuse the site's distorted image and noise, without its cookie/session plumbing.
        $image = new \core\extend\code\Code();
        $image->codelen = APP_BOOK_REVIEW_CAPTCHA_LENGTH;
        $image->width = 160;
        $image->height = 45;
        $png = $image->renderPng();
        $id = bin2hex(random_bytes(16));
        $tokenHash = app_api_token_hash($token);
        $hash = app_api_book_review_captcha_hash($id, $image->getCode(), $token);
        $expires = $now + APP_BOOK_REVIEW_CAPTCHA_LIFETIME;
        $isReply = (int) $reply;
        $dsql->amd("insert into ay_app_book_review_captcha (uid,captcha_id,code_hash,token_hash,target_id,is_reply,issued_at,expires_at)
            values ($viewer,X'$id',X'$hash',X'$tokenHash',$target,$isReply,$now,$expires)
            on duplicate key update captcha_id=X'$id',code_hash=X'$hash',token_hash=X'$tokenHash',
                target_id=$target,is_reply=$isReply,issued_at=$now,expires_at=$expires", null, true);
        app_api_book_review_commit();
        return [
            'id' => $id,
            'image_png' => base64_encode($png),
            'expires_in' => APP_BOOK_REVIEW_CAPTCHA_LIFETIME,
            'code_length' => APP_BOOK_REVIEW_CAPTCHA_LENGTH
        ];
    });
}

/** Must run under the same per-member lock as issuance; even a wrong attempt is single-use. */
function app_api_book_review_consume_captcha(int $viewer, int $target, bool $reply, string $token, array $input, int $now): void
{
    global $dsql;
    $id = $input['captcha_id'] ?? null;
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        throw new AppBookReviewException('请填写图片验证码', APP_BOOK_REVIEW_CAPTCHA_REQUIRED);
    }
    $tokenHash = app_api_token_hash($token);
    $isReply = (int) $reply;
    $scope = "uid=$viewer and captcha_id=X'$id' and token_hash=X'$tokenHash' and target_id=$target and is_reply=$isReply";
    $row = app_api_book_review_rows("select hex(code_hash) as code_hash,expires_at from ay_app_book_review_captcha where $scope limit 1")[0] ?? null;
    if (!$row || (int) $row['expires_at'] <= $now) {
        throw new AppBookReviewException('验证码已过期或失效，请更换图片', APP_BOOK_REVIEW_CAPTCHA_REQUIRED);
    }
    if (!$dsql->amd("update ay_app_book_review_captcha set captcha_id=null,code_hash=null where $scope", null, true)) {
        throw new AppBookReviewException('验证码已过期或失效，请更换图片', APP_BOOK_REVIEW_CAPTCHA_REQUIRED);
    }
    // Clear the challenge even if the answer or the subsequent legacy insert fails.
    app_api_book_review_commit();
    $answer = $input['captcha_code'] ?? null;
    if (!is_string($answer) || !preg_match('/\A[A-Za-z0-9]{' . APP_BOOK_REVIEW_CAPTCHA_LENGTH . '}\z/', trim($answer))
        || !hash_equals(strtolower((string) $row['code_hash']), app_api_book_review_captcha_hash($id, trim($answer), $token))) {
        throw new AppBookReviewException('验证码不正确，请更换图片', APP_BOOK_REVIEW_CAPTCHA_REQUIRED);
    }
}

function app_api_book_review_captcha(): void
{
    app_api_book_review_private_headers();
    app_api_require_post();
    try {
        $user = app_api_current_user(true, true);
        app_api_book_review_require_open();
        if (!app_api_book_review_captcha_required()) {
            throw new AppBookReviewException('当前不需要验证码', 409);
        }
        $input = app_api_book_review_json_body();
        $reply = array_key_exists('review_id', $input);
        if ($reply === array_key_exists('book_id', $input)) {
            throw new AppBookReviewException('请指定一部作品或一条书评', 400);
        }
        $target = app_api_book_review_id($input[$reply ? 'review_id' : 'book_id'], $reply ? '书评 ID 无效' : '作品 ID 无效');
        require_once dirname(__DIR__, 3) . '/core/extend/code/Code.php';
        $captcha = app_api_book_review_issue_captcha((int) $user['id'], $target, $reply, app_api_token(true));
    } catch (AppBookReviewException $error) {
        app_api_fail($error->getCode(), $error->getMessage());
        return;
    } catch (RuntimeException $error) {
        app_api_fail(503, '验证码暂不可用，请稍后再试');
        return;
    }
    app_api_ok($captcha);
}
