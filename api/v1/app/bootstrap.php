<?php
/**
 * App API 公共引导：请求解析、统一 JSON、Token 鉴权、会话桥接。
 * 只被 api/v1/index.php 引入，不参与现有渠道接口。
 */
defined('IS_INDEX') || exit('Forbidden');

require_once ROOT_PATH . '/include/member/include/member-auth-audit.fun.php';

// 允许 App / 调试工具跨域访问
function app_api_cors()
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Token');
    header('Access-Control-Max-Age: 86400');
    if (app_api_method() === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function app_api_json($code, $msg = '', $data = null)
{
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(array(
        'code' => intval($code),
        'msg' => (string) $msg,
        'data' => $data
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function app_api_ok($data = null, $msg = 'ok', $visibleChapter = null)
{
    if (is_array($data) && !headers_sent() && ($_SERVER['HTTP_X_SHAN_ACTIVITY'] ?? '') === '1'
        && getenv('SH_PULSE_APP_ENABLED') === '1') {
        try {
            require_once __DIR__ . '/activity.php';
            $route = app_api_route();
            // The native reader also loads the paragraph summary for an already cached
            // chapter. Use the same authorized server payload; never return its text here.
            $summary = $route === 'chapter/paragraph-comments' && is_array($visibleChapter);
            $headers = $summary ? ShanNativePulse::issue('chapter', $visibleChapter, time())
                : ShanNativePulse::issue($route, $data, time());
            if ($headers) header('Cache-Control: private, no-store');
            foreach ($headers as $key => $value) {
                header($key . ': ' . $value);
            }
        } catch (Throwable $ignored) {
            // Never let optional observability block the original App response.
        }
    }
    app_api_json(0, $msg, $data);
}

function app_api_fail($code, $msg, $data = null)
{
    app_api_json($code, $msg, $data);
}

function app_api_method()
{
    return isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
}

function app_api_require_post()
{
    if (app_api_method() !== 'POST') {
        app_api_fail(405, '请使用 POST 请求');
    }
}

function app_api_route()
{
    $route = isset($_GET['r']) ? trim((string) $_GET['r'], '/') : '';
    if ($route === '' && !empty($_SERVER['PATH_INFO'])) {
        $route = trim((string) $_SERVER['PATH_INFO'], '/');
    }
    return $route;
}

// 同时支持 JSON Body 与表单提交
function app_api_body()
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $body = array();
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $body = $json;
        }
    }
    if (!$body && !empty($_POST)) {
        $body = $_POST;
    }
    return $body;
}

function app_api_input($key, $default = '')
{
    $body = app_api_body();
    if (array_key_exists($key, $body)) {
        return $body[$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return $default;
}

function app_api_str($key, $default = '')
{
    $value = app_api_input($key, $default);
    if (!is_scalar($value)) {
        return $default;
    }
    return trim((string) $value);
}

function app_api_int($key, $default = 0)
{
    return intval(app_api_input($key, $default));
}

function app_api_text($value, $limit = 0)
{
    $value = trim(strip_tags(decode_string((string) $value)));
    $value = preg_replace('/\s+/u', ' ', $value);
    if ($limit > 0) {
        $value = mb_substr($value, 0, $limit, 'UTF-8');
    }
    return $value;
}

// These HTML5 entities stay escaped through legacy decode_string(), because
// some web templates still print that function's result directly into HTML.
const APP_API_LITERAL_METADATA_ENTITIES = array(
    '&' => '&AMP;', '<' => '&LT;', '>' => '&GT;', '"' => '&QUOT;', "'" => '&apos;', '\\' => '&bsol;'
);

function app_api_book_metadata_text($value, $limit = 0)
{
    // Decode one legacy storage layer and return plain text to JSON clients.
    // Do not reverse-escape here: `&amp;` may itself be literal user prose.
    $value = app_api_text(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $limit > 0 ? mb_substr($value, 0, $limit, 'UTF-8') : $value;
}

function app_api_cover($value)
{
    return ico((string) $value, 1);
}

// 读取 ay_config；站点运行期配置优先读 Config 缓存
function app_api_config($name, $default = null)
{
    global $dsql;
    static $cache = array();
    if (array_key_exists($name, $cache)) {
        return $cache[$name] === null ? $default : $cache[$name];
    }
    $row = $dsql->one("select value from ay_config where name='" . addslashes($name) . "' limit 1", 1);
    $cache[$name] = $row ? $row['value'] : null;
    return $cache[$name] === null ? $default : $cache[$name];
}

function app_api_site_config($name, $default = null)
{
    $value = null;
    if (class_exists('\\core\\basic\\Config')) {
        $value = \core\basic\Config::get($name);
    }
    if ($value === null) {
        $value = app_api_config($name, null);
    }
    return $value === null ? $default : $value;
}

function app_api_switch_on($value)
{
    return !($value === '0' || $value === 0 || $value === false || $value === '');
}

function app_api_login_open()
{
    return app_api_switch_on(app_api_site_config('login_status', '1'))
        && app_api_switch_on(app_api_site_config('login_statuss', '1'));
}

function app_api_register_open()
{
    return app_api_switch_on(app_api_site_config('register_status', '1'))
        && app_api_switch_on(app_api_site_config('register_statuss', '1'));
}

function app_api_token($headerOnly = false)
{
    $auth = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    $pattern = $headerOnly ? '/\ABearer[ \t]+(\S+)[ \t]*\z/iD' : '/Bearer\s+(.+)/i';
    if ($auth !== '' && preg_match($pattern, $auth, $matches)) {
        return trim($matches[1]);
    }
    if (!empty($_SERVER['HTTP_X_TOKEN'])) {
        return trim($_SERVER['HTTP_X_TOKEN']);
    }
    return $headerOnly ? '' : app_api_str('token');
}

function app_api_token_hash($token)
{
    return hash('sha256', (string) $token);
}

function app_api_token_create($user, $device = '')
{
    global $dsql;
    if (function_exists('random_bytes')) {
        $token = bin2hex(random_bytes(32));
    } else {
        $token = md5(uniqid((string) mt_rand(), true)) . md5(uniqid((string) mt_rand(), true));
    }
    $hash = app_api_token_hash($token);
    $uid = intval($user['id']);
    $ucode = intval($user['ucode']);
    $device = addslashes(mb_substr((string) $device, 0, 100, 'UTF-8'));
    $now = date('Y-m-d H:i:s');
    $expire = date('Y-m-d H:i:s', time() + 86400 * 30);
    $saved = $dsql->amd("insert into ay_app_token (uid,ucode,token_hash,device,create_time,expire_time,last_time)
        values ($uid,$ucode,'$hash','$device','$now','$expire','$now')");
    return $saved > 0 ? $token : false;
}

/**
 * 把 Token 用户写入当前请求的会话变量。
 * 现有 checkuid()/dycontent() 均从 Session 读取用户，
 * 此处仅在当前请求内存中桥接，不落 Session 文件。
 */
function app_api_bind_session($user)
{
    global $dsql;
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = array();
    }
    $gcode = intval($user['gid']);
    $gid = 0;
    if ($gcode) {
        $group = $dsql->one("select id from ay_member_group where gcode=$gcode limit 1", 1);
        $gid = $group ? intval($group['id']) : 0;
    }
    $_SESSION['pboot_uid'] = intval($user['id']);
    $_SESSION['pboot_ucode'] = intval($user['ucode']);
    $_SESSION['pboot_username'] = isset($user['username']) ? $user['username'] : '';
    $_SESSION['pboot_gcode'] = $gcode;
    $_SESSION['pboot_gid'] = $gid;
}

function app_api_current_user($required = true, $headerOnly = false)
{
    static $users = array();
    static $boundHash = null;
    // 初始化空会话数组，避免现有 session() 辅助函数为游客请求启动 PHP Session。
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = array();
    }
    $token = app_api_token($headerOnly);
    $user = null;
    if ($token !== '') {
        $hash = app_api_token_hash($token);
        $key = ($headerOnly ? 'master:' : 'legacy:') . $hash;
        if (!array_key_exists($key, $users)) {
            global $dsql;
            $sql = "select t.id as token_id,t.expire_time,t.last_time,t.device,
                    m.id,m.ucode,m.username,m.nickname,m.headpic,m.gid,m.status,m.jinbi,m.score,
                    m.sign,m.validdate,m.mka,m.mka_date
                from ay_app_token t inner join ay_member m on m.ucode=t.ucode and m.id=t.uid
                where t.token_hash='$hash' limit 1";
            if ($headerOnly) {
                // Native writes and private review reads use current token state,
                // including recent sign-in, revocation and account suspension.
                $result = $dsql->query($sql, 'master', null, true);
                try {
                    $row = $result->fetch_assoc();
                } finally {
                    $result->free();
                }
            } else {
                $row = $dsql->one($sql, 1);
            }
            $users[$key] = null;
            if ($row && intval($row['status']) === 1 && strtotime($row['expire_time']) >= time()) {
                $users[$key] = $row;
                // 滑动续期，最多每 5 分钟写一次
                if (strtotime($row['last_time']) < time() - 300) {
                    $now = date('Y-m-d H:i:s');
                    $expire = date('Y-m-d H:i:s', time() + 86400 * 30);
                    $dsql->amd("update ay_app_token set last_time='$now',expire_time='$expire' where id=" . intval($row['token_id']) . " limit 1");
                }
            }
        }
        $user = $users[$key];
        if (!$headerOnly && $user !== null && $boundHash !== $hash) {
            app_api_bind_session($user);
            $boundHash = $hash;
        }
    }
    if ($required && !$user) {
        app_api_fail(401, '请先登录');
    }
    return $user;
}

function app_api_user_payload($user)
{
    global $dsql;
    $group = '';
    $gcode = intval($user['gid']);
    if ($gcode) {
        $row = $dsql->one("select gname from ay_member_group where gcode=$gcode limit 1", 1);
        $group = $row ? $row['gname'] : '';
    }
    $dates = explode(',', (string) $user['mka_date']);
    $vipEnd = isset($dates[1]) ? intval($dates[1]) : 0;
    $buy = $dsql->one("select count(*) as c from ay_member_buy where uid=" . intval($user['ucode']), 1);
    return array(
        'id' => intval($user['id']),
        'ucode' => intval($user['ucode']),
        'username' => $user['username'],
        'nickname' => app_api_text($user['nickname'] ? $user['nickname'] : $user['username']),
        'avatar' => app_api_cover($user['headpic']),
        'group' => $group,
        'jinbi' => intval($user['jinbi']),
        'score' => intval($user['score']),
        'sign' => intval($user['sign']),
        'account_valid_until' => $user['validdate'],
        'vip_card' => intval($user['mka']),
        'vip_card_until' => $vipEnd ? date('Y-m-d H:i:s', $vipEnd) : '',
        'buy_count' => $buy ? intval($buy['c']) : 0,
        'created_at' => (string) ($user['register_time'] ?? '')
    );
}

function app_api_dispatch()
{
    $route = app_api_route();
    if ($route === 'activity' || ($_SERVER['HTTP_X_SHAN_ACTIVITY'] ?? '') === '1') {
        header('Cache-Control: private, no-store');
        header('Vary: Authorization, X-Token, X-Shan-Activity, X-Shan-Visitor', false);
    }
    if (strpos($route, 'author/') === 0 || $route === 'author' || strpos($route, 'messages/') === 0
        || strpos($route, 'club/') === 0 || strpos($route, 'redpacket/') === 0 || $route === 'user/profile'
        || $route === 'book/reviews' || strpos($route, 'book/reviews/') === 0) {
        // Includes unauthenticated, method-error and preflight responses.
        header('Cache-Control: private, no-store');
        header('Vary: Authorization, X-Token', false);
    }
    app_api_cors();
    if ($route === 'activity') {
        require_once __DIR__ . '/activity.php';
        app_api_activity();
    }
    $routes = array(
        'ping' => 'app_api_ping',
        'auth/register' => 'app_api_auth_register',
        'auth/login' => 'app_api_auth_login',
        'auth/logout' => 'app_api_auth_logout',
        'me' => 'app_api_me',
        'home' => 'app_api_home',
        'categories' => 'app_api_categories',
        'category/store' => 'app_api_category_store',
        'books' => 'app_api_books',
        'rank' => 'app_api_rank',
        'search' => 'app_api_search',
        'book' => 'app_api_book',
        'book/reviews' => 'app_api_book_reviews',
        'book/reviews/detail' => 'app_api_book_reviews_detail',
        'book/reviews/captcha' => 'app_api_book_review_captcha',
        'catalog' => 'app_api_catalog',
        'chapter' => 'app_api_chapter',
        'chapter/paragraph-comments' => 'app_api_paragraph_comments',
        'club/feed' => 'app_api_club_feed',
        'club/topic' => 'app_api_club_topic',
        'club/create' => 'app_api_club_create',
        'club/delete' => 'app_api_club_delete',
        'club/reply' => 'app_api_club_reply',
        'club/repost' => 'app_api_club_repost',
        'club/like' => 'app_api_club_like',
        'redpacket/feed' => 'app_api_redpacket',
        'redpacket/rank' => 'app_api_redpacket',
        'redpacket/send' => 'app_api_redpacket',
        'redpacket/claim' => 'app_api_redpacket',
        'user/profile' => 'app_api_member_profile',
        'user/public-profile' => 'sh_app_user_public_profile',
        'author/overview' => 'app_api_author_overview',
        'author/books' => 'app_api_author_overview',
        'author/book' => 'app_api_author_book',
        'author/book/delete' => 'app_api_author_book_delete',
        'author/chapter' => 'app_api_author_chapter',
        'author/chapter/delete' => 'app_api_author_chapter_delete',
        'author/drafts' => 'app_api_author_drafts',
        'author/calendar' => 'app_api_author_calendar',
        'author/metrics' => 'app_api_author_metrics',
        'author/earnings' => 'app_api_author_earnings',
        'messages/inbox' => 'app_api_messages_inbox',
        'messages/read' => 'app_api_messages_read',
        'shelf/list' => 'app_api_shelf_list',
        'shelf/toggle' => 'app_api_shelf_toggle',
        'shelf/sync' => 'app_api_shelf_sync',
        'progress' => 'app_api_progress_get',
        'progress/report' => 'app_api_progress_report',
        'reading-progress' => 'app_api_reading_progress',
        'wallet' => 'app_api_score_wallet',
        'wallet/checkin' => 'app_api_score_checkin',
        'wallet/exchange' => 'app_api_score_exchange',
        'wallet/inventory' => 'app_api_score_inventory',
        'book/ticket-redeem' => 'app_api_ticket_redeem',
        'book/tip' => 'app_api_book_tip',
        'pay/options' => 'app_api_pay_options',
        'pay/recharge' => 'app_api_pay_recharge',
        'pay/status' => 'app_api_pay_status',
        'pay/subscribe' => 'app_api_pay_subscribe',
        'pay/return' => 'app_api_pay_return',
        'app/version' => 'app_api_app_version'
    );
    if ($route === '') {
        $route = 'ping';
    }
    if (!isset($routes[$route])) {
        app_api_fail(404, '接口不存在');
    }
    call_user_func($routes[$route]);
}

function app_api_ping()
{
    app_api_ok(array(
        'name' => 'shbook-app-api',
        'version' => '1.0.0',
        'time' => date('Y-m-d H:i:s')
    ));
}
