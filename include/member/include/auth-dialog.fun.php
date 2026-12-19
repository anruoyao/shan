<?php

// 仅处理弹窗导航；认证仍由会员控制器负责。
function sh_member_auth_origin(array $parts): string
{
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = strtolower($parts['host'] ?? '');
    if (!in_array($scheme, array('http', 'https'), true)
        || !preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])\z/', $host)
        || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    $defaultPort = $scheme === 'https' ? 443 : 80;
    $port = $parts['port'] ?? $defaultPort;
    return $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
}

function sh_member_auth_return_url($value): string
{
    if (!is_string($value) || $value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\{}<>"\'`]/', $value)) {
        return '';
    }
    if ($value[0] === '/') {
        if (strncmp($value, '//', 2) === 0) {
            return '';
        }
        $value = get_http_url() . $value;
    }
    $parts = parse_url($value);
    if (!$parts || !($origin = sh_member_auth_origin($parts))) {
        return '';
    }
    $path = rawurldecode($parts['path'] ?? '/');
    $route = $path . '?' . rawurldecode($parts['query'] ?? '');
    // 拒绝有歧义的路径、登录循环和旧版会话同步入口。
    if (preg_match('~[\x00-\x20\x7f\\\\{}]|//|(?:^|/)\.{1,2}(?:/|$)~', $path)
        || preg_match('~(?:^|[/?=&])member/(?:login|register|logout)(?:[/.?&#]|$)|(?:/login/|\?login/)~i', $route)
        || preg_match('~^sh-login(?::|$)~', rawurldecode($parts['fragment'] ?? ''))) {
        return '';
    }
    foreach (array(pcbase('all'), wapbase('all')) as $base) {
        $site = parse_url($base);
        if (!$site || sh_member_auth_origin($site) !== $origin) {
            continue;
        }
        $root = rtrim(rawurldecode($site['path'] ?? '/'), '/') . '/';
        if ($path === rtrim($root, '/') || strpos($path, $root) === 0) {
            return $value;
        }
    }
    return '';
}

function sh_member_auth_book_ref($value): string
{
    return is_string($value) && preg_match('/\A[1-9][0-9]{0,9}(?:\.[1-9][0-9]{0,9})?\z/', $value) ? $value : '';
}

// 无 JavaScript 时使用同一会员控制器的可提交登录页，而不是依赖首页 hash 弹窗。
function sh_member_auth_login_url($returnUrl = '', $bookRef = '', $wap = ''): string
{
    // The old WAP member dispatcher has no member/index.php route; use the
    // responsive controller page and retain the WAP context in the query.
    $url = pbcode('member', 'login', '', 'all');
    $query = array();
    $returnUrl = sh_member_auth_return_url($returnUrl);
    $bookRef = sh_member_auth_book_ref($bookRef);
    if ($returnUrl !== '') {
        $query['auth_return'] = $returnUrl;
    }
    if ($bookRef !== '') {
        $query['bu'] = $bookRef;
    }
    if ($wap === 'wap') {
        $query['w'] = 'wap';
    }
    if ($query) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    return $url;
}

function sh_member_auth_register_url($returnUrl = '', $bookRef = '', $wap = ''): string
{
    $url = pbcode('member', 'register', '', 'all');
    $query = array();
    $returnUrl = sh_member_auth_return_url($returnUrl);
    $bookRef = sh_member_auth_book_ref($bookRef);
    if ($returnUrl !== '') {
        $query['auth_return'] = $returnUrl;
    }
    if ($bookRef !== '') {
        $query['bu'] = $bookRef;
    }
    if ($wap === 'wap') {
        $query['w'] = 'wap';
    }
    if ($query) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    return $url;
}

function sh_member_auth_login_redirect($returnUrl = '', $bookRef = '', $wap = ''): void
{
    header('Cache-Control: private, no-store');
    header('Location: ' . sh_member_auth_login_url($returnUrl, $bookRef, $wap), true, 302);
    exit;
}

function sh_member_auth_register_redirect($returnUrl = '', $bookRef = '', $wap = ''): void
{
    header('Cache-Control: private, no-store');
    header('Location: ' . sh_member_auth_register_url($returnUrl, $bookRef, $wap), true, 302);
    exit;
}

function sh_member_auth_launch(string $returnUrl = ''): void
{
    $referer = sh_member_auth_return_url($_SERVER['HTTP_REFERER'] ?? '');
    $wapHome = wapbase('all');
    $pcHome = pcbase('all');
    $current = get_http_url() . ($_SERVER['REQUEST_URI'] ?? '/');
    $fromWap = $wapHome !== $pcHome && (strpos($current, $wapHome) === 0 || strpos($referer, $wapHome) === 0);
    $home = is_mobile() || $fromWap ? $wapHome : $pcHome;
    $context = array_filter(array(
        'return' => $returnUrl ?: $referer,
        'bu' => sh_member_auth_book_ref($_GET['bu'] ?? ''),
        'w' => (($_GET['w'] ?? '') === 'wap' || ($_GET['wap'] ?? '') === 'wap') ? 'wap' : '',
    ));
    header('Cache-Control: private, no-store');
    header('Location: ' . $home . '#sh-login' . ($context ? ':' . http_build_query($context, '', '&', PHP_QUERY_RFC3986) : ''), true, 302);
    exit;
}
