<?php
// PHP 8.3 风险静态回归：渠道契约入口、SortController 和无脚本认证回退。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$channelFiles = array(
    'api/list.php', 'api/book.php', 'api/chapter.php', 'api/article.php',
    'api/hy/getBookList.php', 'api/hy/getBookInfo.php',
    'api/hy/getChapterList.php', 'api/hy/getChapterInfo.php'
);
$channelBody = '';
$channelParams = array(
    'api/list.php' => array('sign', 'page'),
    'api/book.php' => array('sign', 'bookId'),
    'api/chapter.php' => array('sign', 'bookId'),
    'api/article.php' => array('sign', 'bookId', 'chapterId'),
    'api/hy/getBookList.php' => array('sign'),
    'api/hy/getBookInfo.php' => array('sign', 'bookid'),
    'api/hy/getChapterList.php' => array('sign', 'bookid'),
    'api/hy/getChapterInfo.php' => array('sign', 'bookid', 'chapterid'),
);
foreach ($channelFiles as $file) {
    $body = file_get_contents($root . '/' . $file);
    if ($body === false) {
        throw new RuntimeException('无法读取 ' . $file);
    }
    $channelBody .= $body;
    if (preg_match('/\$[A-Za-z_]\w*\[[A-Za-z_]\w*\]/', $body)) {
        throw new RuntimeException('渠道仍有 PHP8 裸数组键: ' . $file);
    }
    foreach ($channelParams[$file] as $param) {
        if (strpos($body, "is_scalar(\$_POST['$param'])") === false) {
            throw new RuntimeException('渠道参数缺少标量防护: ' . $file . '::$' . $param);
        }
    }
}
if (substr_count($channelBody, "is_scalar(\$_POST['sign'])") !== count($channelFiles)) {
    throw new RuntimeException('渠道 sign 未保持 POST 优先与 GET 兼容');
}

$sort = file_get_contents($root . '/apps/admin/controller/system/SortController.php');
if (preg_match('/\$[A-Za-z_]\w*\[[A-Za-z_]\w*\]/', $sort)) {
    throw new RuntimeException('SortController 仍有 PHP8 裸数组键');
}
foreach (array('$pan=0;', '$sq__=\'\';', '$sql=\'\';', '$numnav=\'\';', 'if(!$pan){', 'function sort_safe_gpvar(', 'function sort_safe_post(', "sort_safe_post('go2url')", "sort_safe_post('id_')", 'is_array($_POST[\'list\'])', 'is_array($_POST[\'sorting\'])', 'base64_decode($go2url,true)', 'ctype_digit((string)$xx)', 'ctype_digit((string)$k)', '$picstitleSql=', '(int)sort_safe_gpvar(\'idx\')', 'escape_string(strip_tags((string)$v))', 'author_fee_monthly_tables_available()', 'where id=$contentId limit 1', 'if(!is_array($dbarr) || empty($dbarr))', '$dbarr[$sq_] ?? 0') as $needle) {
    if (strpos($sort, $needle) === false) {
        throw new RuntimeException('SortController 缺少风险保护: ' . $needle);
    }
}

$login = file_get_contents($root . '/include/member/pc/login-dialog.html');
$register = file_get_contents($root . '/include/member/pc/register.html');
$wapRegister = file_get_contents($root . '/include/member/wap/register.html');
$controller = file_get_contents($root . '/apps/home/controller/MemberController.php');
$auth = file_get_contents($root . '/include/member/include/auth-dialog.fun.php');
$notice = file_get_contents($root . '/include/site-notice.fun.php');
$handle = file_get_contents($root . '/core/function/handle.php');
$success = file_get_contents($root . '/core/template/success.html');
$wapIndex = file_get_contents($root . '/wap/index.php');
$loginJs = file_get_contents($root . '/include/member/js/login-dialog.js');
foreach (array(
    '<form class="logform" method="post"',
    '$authFrame ? \' hidden\' : \'\'',
    '$wap = (strpos($requestUri, \'/wap/\') === 0',
    '$memberReturn=$_GET[\'auth_return\'] ?? $_GET[\'backurl\'] ?? \'\';',
    '<form class="logform" method="post" action="{pboot:register}"',
    '<input type="hidden" name="bu"',
    'name="terms_accepted" value="1" id="deal" required',
    '$_POST[\'terms_accepted\'] ?? \'\'' ,
    "terms_accepted: \$id('deal').checked ? '1' : ''",
    "auth_return: \$(obj).find('input[name=\"auth_return\"]').val() || ''",
    'sh_member_auth_register_url($authReturn, $authBook, $authWap)',
    'sh_member_auth_register_redirect(',
    "\$_GET['bu'] ?? ''",
    '([^/&]+)',
    'explode(\'{697}\'',
    '$displayUrl = is_string($jump_url) ? explode(\'{697}\', $jump_url, 2)[0] : $jump_url;',
    'function sh_site_notice_error($message, $jumpUrl = null, $time = 2, string $fallback = \'\')',
    '$isAuthPost = preg_match',
    '$isRegisterPost = preg_match',
    "\$_GET['auth_return'] ?? \$_GET['backurl'] ?? ''",
    '{noscript}'
) as $needle) {
    if (strpos($login . $register . $wapRegister . $controller . $auth . $notice . $handle . $success . $sort . $wapIndex . $loginJs, $needle) === false) {
        throw new RuntimeException('认证无脚本回退缺少: ' . $needle);
    }
}
foreach (array('$go2url=post(\'go2url\')', '$id_=post(\'id_\')', '$list=post(\'list\')', '$sorting=post(\'sorting\')') as $unsafeNeedle) {
    if (strpos($sort, $unsafeNeedle) !== false) {
        throw new RuntimeException('SortController 仍直接使用未防护的 POST 参数: ' . $unsafeNeedle);
    }
}
echo "PASS: PHP8.3 channel, SortController and no-JS fallback static checks\n";
