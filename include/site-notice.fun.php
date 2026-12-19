<?php

// 只用于明确接入的站内操作，不替代框架错误、认证或接口响应。
function sh_site_notice_origin(array $url): string
{
    $scheme = strtolower($url['scheme'] ?? '');
    $host = strtolower($url['host'] ?? '');
    if (!in_array($scheme, array('http', 'https'), true)
        || !preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])\z/', $host)
        || isset($url['user']) || isset($url['pass'])) {
        return '';
    }
    $port = $url['port'] ?? ($scheme === 'https' ? 443 : 80);
    return $scheme . '://' . $host . ':' . $port;
}

function sh_site_notice_target($value): string
{
    if (!is_string($value) || $value === '' || strlen($value) > 4096
        || preg_match('/[\x00-\x20\x7f\\\\<>"\']/', $value) || strpos($value, '//') === 0) {
        return '';
    }
    $url = parse_url($value);
    if (!$url || isset($url['user']) || isset($url['pass'])) {
        return '';
    }
    if (isset($url['scheme']) || isset($url['host'])) {
        $site = parse_url(get_http_url());
        if (!$site || !($origin = sh_site_notice_origin($site)) || $origin !== sh_site_notice_origin($url)) {
            return '';
        }
    }
    $path = $url['path'] ?? '';
    if ($path === '' || $path[0] !== '/') {
        $current = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        $base = substr($current, 0, strrpos($current, '/') + 1);
        $path = $path === '' ? (isset($url['host']) ? '/' : $current) : $base . $path;
    }
    $decoded = rawurldecode($path);
    if ($path[0] !== '/' || preg_match('~//|[\x00-\x20\x7f\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded)) {
        return '';
    }
    return $path . (isset($url['query']) && $url['query'] !== '' ? '?' . $url['query'] : '')
        . (isset($url['fragment']) ? '#' . $url['fragment'] : '');
}

function sh_site_notice_success($message, $jumpUrl = null, $time = 2, string $fallback = ''): void
{
    sh_site_notice_result(true, $message, $jumpUrl, $time, false, $fallback);
}

function sh_site_notice_error($message, $jumpUrl = null, $time = 2, string $fallback = ''): void
{
    sh_site_notice_result(false, $message, $jumpUrl, $time, false, $fallback);
}

function sh_site_notice_login_required($message, string $loginUrl, $time = 3): void
{
    if (sh_site_notice_requested()) {
        sh_site_notice_result(false, $message, $loginUrl, $time, true);
    }
    error($message, $loginUrl, $time);
}

function sh_site_notice_legacy_json(): bool
{
    return is_ajax() || \core\basic\Config::get('return_data_type') === 'json';
}

function sh_site_notice_requested(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && ($_SERVER['HTTP_X_SHBOOK_NOTICE'] ?? '') === '1' && !sh_site_notice_legacy_json();
}

function sh_site_notice_alert_back($message, $status = 0): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !sh_site_notice_legacy_json()) {
        $fallback = '';
        $requestRoute = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $isAuthPost = preg_match('~(?:^|[/?=&])member/(?:login|register)(?:[/?.&#]|$)~i', $requestRoute);
        if ($isAuthPost && function_exists('sh_member_auth_login_url')) {
            $returnUrl = sh_member_auth_return_url($_POST['auth_return'] ?? $_GET['auth_return'] ?? $_GET['backurl'] ?? '');
            $bookRef = sh_member_auth_book_ref($_POST['bu'] ?? $_GET['bu'] ?? '');
            $wap = (($_POST['wap'] ?? $_GET['w'] ?? $_GET['wap'] ?? '') === 'wap') ? 'wap' : '';
            $isRegisterPost = preg_match('~(?:^|[/?=&])member/register(?:[/?.&#]|$)~i', $requestRoute);
            $fallback = $isRegisterPost && function_exists('sh_member_auth_register_url')
                ? sh_member_auth_register_url($returnUrl, $bookRef, $wap)
                : sh_member_auth_login_url($returnUrl, $bookRef, $wap);
        }
        sh_site_notice_error($message, -1, 2, $fallback);
    }
    alert_back($message, $status);
}

function sh_site_notice_result(bool $ok, $message, $jumpUrl, $time, bool $login = false, string $fallback = ''): void
{
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if (headers_sent() || PHP_SAPI === 'cli' || sh_site_notice_legacy_json() || (!$post && !$ok)) {
        if ($ok) {
            success($message, $jumpUrl, $time);
        } else {
            error($message, $jumpUrl, $time);
        }
        return;
    }

    $referer = sh_site_notice_target($_SERVER['HTTP_REFERER'] ?? '');
    $next = $jumpUrl === -1 || $jumpUrl === '-1' ? ($post ? $referer : '') : sh_site_notice_target($jumpUrl);
    if (defined('URL_BIND') && URL_BIND === 'admin') {
        require_once dirname(__DIR__) . '/apps/admin/site-notice-target.php';
        $referer = sh_admin_site_notice_target($referer);
        $next = sh_admin_site_notice_target($next);
        $fallback = sh_admin_site_notice_target(sh_site_notice_target($fallback))
            ?: sh_admin_site_notice_target(sh_site_notice_target(url('/admin/Index/home')));
    }
    $fallback = sh_site_notice_target($fallback);
    if ($post && $ok && $next === '') {
        $next = ($jumpUrl === null ? $referer : '') ?: sh_site_notice_target($fallback) ?: SITE_DIR . '/';
    }
    $text = trim(strip_tags(preg_replace('~<br\s*/?>~i', ' ', (string) $message)));
    $notice = array('shbookNotice' => 1, 'kind' => $ok ? 'success' : 'error', 'message' => $text, 'next' => $ok ? $next : '');
    if ($login && $next !== '') {
        $notice['login'] = $next;
    }
    if (ob_get_length()) {
        ob_clean();
    }
    header('Cache-Control: private, no-store');

    if (sh_site_notice_requested()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($notice, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    // 普通浏览器 POST 也不保留可重发的成功页面；旧 GET 只允许明确的不同目标。
    if ($ok && $next !== '') {
        $key = explode('#', $next, 2)[0];
        if ($post || $key !== ($_SERVER['REQUEST_URI'] ?? '/')) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $notice['expires'] = time() + 30;
                $notices = $_SESSION['sh_site_notices'] ?? array();
                $notices[$key] = $notice;
                $_SESSION['sh_site_notices'] = array_slice($notices, -4, null, true);
            }
            header('Location: ' . $next, true, 303);
            exit;
        }
    }

    // 无脚本、无可用站内目标或未协商的错误时，仍有可读反馈，但不自动重试。
    $back = (!$ok && $referer !== '') ? $referer : ($next !== '' ? $next : $fallback);
    $e = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>操作提示</title>'
        . '<link rel="stylesheet" href="' . $e(SITE_DIR . '/static/site-notice.css?v=20261218') . '">'
        . '<body class="sh-notice-fallback"><main class="sh-site-notice" role="status" data-kind="' . $notice['kind'] . '">'
        . '<p class="sh-site-notice__message">' . $e($text) . '</p>'
        . ($back !== '' ? '<a class="sh-site-notice__back" href="' . $e($back) . '"'
            . (!$ok ? ' onclick="if (history.length > 1) { history.back(); return false; }"' : '')
            . '>返回</a>' : '')
        . '</main></body></html>';
    exit;
}

function sh_site_notice_flash(): ?array
{
    static $read = false;
    static $flash = null;
    if ($read) {
        return $flash;
    }
    $read = true;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        // 原生 WAP 在开始输出前读取提示，可能尚未开启已有会话。
        if (!isset($_SESSION) && isset($_COOKIE[session_name()]) && !headers_sent()
            && !\core\basic\Config::get('tpl_html_cache')) {
            session('sh_site_notices');
        }
        $key = $_SERVER['REQUEST_URI'] ?? '/';
        $notice = $_SESSION['sh_site_notices'][$key] ?? null;
        unset($_SESSION['sh_site_notices'][$key]);
        // 页面 HTML 缓存开启时，不把任何会话通知写进共享缓存。
        if ($notice && $notice['expires'] >= time() && !\core\basic\Config::get('tpl_html_cache') && !headers_sent()) {
            header('Cache-Control: private, no-store');
            $flash = $notice;
        }
    }
    return $flash;
}

function sh_site_notice_assets(): void
{
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;
    $base = htmlspecialchars(SITE_DIR . '/static/site-notice', ENT_QUOTES, 'UTF-8');
    if ($notice = sh_site_notice_flash()) {
        $json = json_encode($notice, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        echo '<meta name="sh-site-notice" content="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '">';
    }
    echo '<link rel="stylesheet" href="' . $base . '.css?v=20261218"><script src="' . $base . '.js?v=20261218" defer></script>';
}

function sh_site_notice_noscript(): void
{
    if ($notice = sh_site_notice_flash()) {
        echo '<noscript><p class="sh-site-notice sh-site-notice__message" role="status">'
            . htmlspecialchars($notice['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></noscript>';
    }
}
