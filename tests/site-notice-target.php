<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/include/site-notice.fun.php';
require_once dirname(__DIR__) . '/apps/admin/site-notice-target.php';

function get_http_url(): string
{
    return 'http://127.0.0.1:8085';
}

$_SERVER['REQUEST_URI'] = '/novels/admin.php?p=/Sort/edit/book/10';
$cases = array(
    array('/novels/?member/yc/', '/novels/?member/yc/'),
    array('/novels/wap/?pbcode/article/12/#xidcmt_12_3', '/novels/wap/?pbcode/article/12/#xidcmt_12_3'),
    array('http://127.0.0.1:8085/novels/admin.php?p=/Sort/index/1#tab=t2', '/novels/admin.php?p=/Sort/index/1#tab=t2'),
    array('?p=/Sort/index/1', '/novels/admin.php?p=/Sort/index/1'),
    array('ajax.php?my=hf&id=12', '/novels/ajax.php?my=hf&id=12'),
    array('', ''),
    array(null, ''),
    array(array('path' => '/'), ''),
    array('https://127.0.0.1:8085/', ''),
    array('http://127.0.0.1:8084/', ''),
    array('//example.invalid/', ''),
    array('/novels/../', ''),
    array('/novels/%2e%2e/index.php', ''),
    array('/novels/a%5cb', ''),
    array('/novels/with space', ''),
    array("/novels/\nnext", ''),
);
foreach ($cases as $index => $case) {
    if (sh_site_notice_target($case[0]) !== $case[1]) {
        fwrite(STDERR, 'FAIL: site notice navigation target #' . ($index + 1) . PHP_EOL);
        exit(1);
    }
}
echo 'PASS: ' . count($cases) . ' site notice targets' . PHP_EOL;

$adminCases = array(
    array('/admin.php', '/admin.php?p=/Sort/index', '/admin.php?p=/Sort/index'),
    array('/novels/staff.php', '?p=/Sort/index/scode/18&page=2', '/novels/staff.php?p=/Sort/index/scode/18&page=2'),
    array('/novels/staff.php', '/novels/staff.php/Tags/index?page2=2#tab=t2', '/novels/staff.php/Tags/index?page2=2#tab=t2'),
    array('/novels/staff.php', '/novels/staff.php?p=/MemberComment/re/xq/9', '/novels/staff.php?p=/MemberComment/re/xq/9'),
    array('/novels/staff.php', '/novels/staff.php?p=/Content/index&keyword=%E6%98%9F%E6%B8%AF', '/novels/staff.php?p=/Content/index&keyword=%E6%98%9F%E6%B8%AF'),
    array('/admin.php', '/admin.php?p=/MemberComment/re/del/9', ''),
    array('/admin.php', '/admin.php?p=/Message/index&export=1', ''),
    array('/admin.php', '/admin.php?p=/Sort/index&p=/Index/home', ''),
    array('/admin.php', '/admin.php/Sort/index?p=/Index/home', ''),
    array('/admin.php', '/another/admin.php?p=/Sort/index', ''),
    array('/admin.php', '/admin.php?p=/Sort/gf', ''),
);
foreach ($adminCases as $index => $case) {
    $_SERVER['SCRIPT_NAME'] = $case[0];
    $_SERVER['REQUEST_URI'] = $case[0] . '?p=/Sort/edit/book/10';
    if (sh_admin_site_notice_target(sh_site_notice_target($case[1])) !== $case[2]) {
        fwrite(STDERR, 'FAIL: admin notice navigation target #' . ($index + 1) . PHP_EOL);
        exit(1);
    }
}
echo 'PASS: ' . count($adminCases) . ' admin notice targets' . PHP_EOL;
