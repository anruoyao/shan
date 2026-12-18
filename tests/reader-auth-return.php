<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function pcbase($mode) { return 'https://reader.example.test/novels/'; }
function wapbase($mode) { return 'https://m.example.test:8443/wap/'; }
function get_http_url() { return 'https://reader.example.test'; }

require __DIR__ . '/../include/member/include/auth-dialog.fun.php';

$cases = array(
    '站内相对根路径' => array('/novels/?pbcode/article/123/', 'https://reader.example.test/novels/?pbcode/article/123/'),
    '浏览位置锚点' => array('https://reader.example.test/novels/story/123.html#top', 'https://reader.example.test/novels/story/123.html#top'),
    '旧路由' => array('https://reader.example.test/novels/index.php?p=/member/fav', 'https://reader.example.test/novels/index.php?p=/member/fav'),
    '移动站与端口' => array('https://m.example.test:8443/wap/?channel=girl', 'https://m.example.test:8443/wap/?channel=girl'),
    '不同站点拒绝' => array('https://outside.example.test/', ''),
    '协议相对地址拒绝' => array('//outside.example.test/', ''),
    '主机内的凭据拒绝' => array('https://name@reader.example.test/novels/', ''),
    '子目录边界' => array('https://reader.example.test/novels-other/', ''),
    '同域不同端口拒绝' => array('https://m.example.test/wap/', ''),
    '编码路径回退拒绝' => array('/novels/%2e%2e/private/', ''),
    '编码反斜杠拒绝' => array('/novels/%5cchapter/', ''),
    '未编码的引号拒绝' => array("/novels/story/?title='书名'", ''),
    '登录循环拒绝' => array('/novels/index.php?p=%2Fmember%2Flogin', ''),
    '弹窗锚点循环拒绝' => array('/novels/#sh-login:return=%2Fnovels%2F', ''),
    '退出作为回跳目标拒绝' => array('/novels/?member/logout/', ''),
    '会话同步作为回跳目标拒绝' => array('https://m.example.test:8443/wap/?login/', ''),
    '数组参数拒绝' => array(array('url' => '/novels/'), ''),
);
foreach ($cases as $label => $case) {
    if (sh_member_auth_return_url($case[0]) !== $case[1]) {
        throw new RuntimeException($label);
    }
}

$refs = array(array('1', '1'), array('7.123', '7.123'), array('7.0', ''), array('7/123', ''), array(array('7'), ''));
foreach ($refs as $case) {
    if (sh_member_auth_book_ref($case[0]) !== $case[1]) {
        throw new RuntimeException('作品与章节返回参数校验失败');
    }
}
echo 'PASS: ' . (count($cases) + count($refs)) . " reader login return assertions\n";
