<?php

// A notice may navigate only to a browsing screen at this admin entry point.
// Same-origin is not sufficient: legacy admin GET actions can modify data.
function sh_admin_site_notice_target(string $target): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (!is_string($script) || !preg_match('~\A/[^?#\x00-\x20\x7f]*\.php\z~i', $script)
        || strlen($target) > 4096 || preg_match('/[\x00-\x20\x7f]/', $target) || strpos($target, '\\') !== false) {
        return '';
    }
    $url = parse_url($target);
    if (!$url || isset($url['scheme']) || isset($url['host']) || !isset($url['path'])) {
        return '';
    }
    $path = $url['path'];
    $query = $url['query'] ?? '';
    if (($path !== $script && strpos($path, $script . '/') !== 0) || strpos($query, ';') !== false
        || (isset($url['fragment']) && !preg_match('/\A(?:tab=)?[A-Za-z0-9_-]*\z/', $url['fragment']))) {
        return '';
    }

    // Parse strict scalar keys instead of parse_str(), which silently folds
    // duplicate keys and turns bracket syntax into arrays.
    $params = array();
    foreach (explode('&', $query) as $segment) {
        if ($segment === '') {
            continue;
        }
        $pair = explode('=', $segment, 2);
        if (count($pair) !== 2 || !preg_match('/\A[a-z][a-z0-9_]*\z/', $pair[0])
            || array_key_exists($pair[0], $params) || preg_match('/%(?![0-9a-f]{2})/i', $pair[1])) {
            return '';
        }
        $params[$pair[0]] = urldecode($pair[1]);
    }

    // Support both the normal ?p=/Controller/index form and the framework's
    // PATH_INFO form; never accept both selectors in one URL.
    if (isset($params['p'])) {
        if ($path !== $script) {
            return '';
        }
        $route = $params['p'];
        unset($params['p']);
    } else {
        $route = substr($path, strlen($script));
    }
    if (!preg_match('~\A/[a-z][a-z0-9_]*/[a-z][a-z0-9_]*(?:/[a-z0-9_.-]+)*/?\z~i', $route)) {
        return '';
    }
    $parts = explode('/', trim($route, '/'));
    $screen = strtolower($parts[0] . '/' . $parts[1]);
    if (count($parts) % 2 !== 0) {
        return '';
    }
    for ($i = 2, $count = count($parts); $i < $count; $i += 2) {
        if (array_key_exists($parts[$i], $params)) {
            return '';
        }
        $params[$parts[$i]] = $parts[$i + 1];
    }

    $number = '[0-9]{1,12}';
    $code = '[a-zA-Z0-9_-]{1,32}';
    $text = '[^\x00-\x1f\x7f&;=#?%<>\\\\]{0,200}';
    $paging = array('page' => $number);
    $search = $paging + array('keyword' => $text);
    static $browse = null;
    $browse ??= array(
        'index/home' => array(),
        'sort/index' => $paging + array('scode' => $number, 'id' => $number, 'mode' => $number, 'ucode' => $number, 'uid' => $number, 'key' => $text),
        'zt/index' => $paging,
        'zt/list' => $paging + array('scode' => $number),
        'contentsort/index' => $paging,
        'content/index' => $search + array('mcode' => $code, 'scode' => $code . '|', 'id' => $number, 'attribute' => 'istop|isrecommend|isheadline|', 'status' => '[012]?', 'f' => 'inner|'),
        'single/index' => $search + array('mcode' => $code, 'id' => $number, 'scode' => $code, 'field' => 'b\.name|a\.title|a\.content', 'f' => 'inner|'),
        'company/index' => array(),
        'label/index' => $paging,
        'link/index' => $search + array('id' => $number, 'field' => 'name|link'),
        'slide/index' => $search + array('id' => $number, 'field' => 'title|subtitle|link'),
        'message/index' => $paging,
        'tags/index' => $paging + array('page2' => $number, 'page3' => $number),
        'type/index' => $search + array('field' => 'tcode|name|item'),
        'ad/index' => array('pw' => $number),
        'app/index' => $paging,
        'membercomment/index' => $search + array('id' => $number, 'field' => 'b\.title|a\.comment|c\.username|c\.nickname'),
        // re() also handles legacy GET deletion and status changes; those
        // parameters are not part of its list or detail URL grammar.
        'membercomment/re' => $paging + array('xq' => $number),
    );
    if (!isset($browse[$screen])) {
        return '';
    }
    foreach ($params as $name => $value) {
        if (!isset($browse[$screen][$name]) || !preg_match('~\A(?:' . $browse[$screen][$name] . ')\z~u', $value)) {
            return '';
        }
    }
    return $target;
}
