<?php
declare(strict_types=1);

defined('IS_INDEX') || exit('Forbidden');

/** Read or edit the authenticated member's public display fields. */
function app_api_member_profile(): void
{
    $method = app_api_method();
    if ($method !== 'GET' && $method !== 'POST') {
        app_api_fail(405, '请使用 GET 或 POST 请求。');
    }
    // Only the header can identify a member. Never bridge the Web cookie session.
    if (isset($_GET['token']) || isset($_POST['token'])) {
        app_api_fail(401, '请通过请求头登录。');
    }

    try {
        $member = app_api_current_user(true, true);
        require_once dirname(__DIR__, 3) . '/include/member-profile.fun.php';
        $id = (int) $member['id'];
        $ucode = (int) $member['ucode'];

        if ($method === 'GET') {
            $profile = sh_member_profile_get($id, $ucode);
        } else {
            if (preg_match('/\Amultipart\/form-data(?:[ \t]*;|[ \t]*\z)/i', (string) ($_SERVER['CONTENT_TYPE'] ?? '')) !== 1) {
                app_api_fail(415, '请使用表单格式提交资料。');
            }
            // 5 MiB of image data plus generous space for the multipart envelope.
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 5 * 1024 * 1024 + 65536) {
                app_api_fail(413, '头像不能超过 5 MiB。');
            }
            if (array_diff(array_keys($_POST), ['nickname']) || array_diff(array_keys($_FILES), ['avatar'])) {
                app_api_fail(422, '只能提交昵称和头像。');
            }
            $nickname = $_POST['nickname'] ?? null;
            $avatar = $_FILES['avatar'] ?? null;
            if (($nickname !== null && !is_string($nickname)) || ($avatar !== null && !is_int($avatar['error'] ?? null))) {
                app_api_fail(422, '昵称或头像格式不正确。');
            }
            if (($avatar['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
                $avatar = null;
            }
            if ($nickname === null && $avatar === null) {
                app_api_fail(422, '请填写昵称或选择头像。');
            }
            $profile = sh_member_profile_update($id, $ucode, $nickname, $avatar, 'legacy_member_app');
        }
    } catch (ShMemberProfileException $error) {
        app_api_fail($error->getCode(), $error->getMessage());
    } catch (Throwable $error) {
        error_log('App member profile unavailable: ' . get_class($error) . ' (' . $error->getCode() . ')');
        app_api_fail(503, '个人资料暂不可用，请稍后重试。');
    }

    app_api_ok([
        'ucode' => $profile['ucode'],
        'nickname' => $profile['nickname'],
        'avatar' => $profile['headpic'] === '' ? '' : app_api_cover($profile['headpic']),
    ], $method === 'POST' ? '已保存资料' : 'ok');
}
