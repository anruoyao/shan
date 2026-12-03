<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/include/reader.fun.php';

function check_home_slide($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$index = file_get_contents(ROOT_PATH . '/template/tpl/html/index.html');
check_home_slide(strpos($index, "id=104") !== false && strpos($index, "adstatus='1'") !== false, '首页必须读取启用的后台电脑版幻灯片');
check_home_slide(strpos($index, 'sh_home_slide_items(') !== false, '首页广告 HTML 必须通过安全解析器');
check_home_slide(strpos($index, 'foreach ($sh_banner_slides as $sh_banner_index') !== false, '首页轮播项必须按解析后顺序生成');
check_home_slide(strpos($index, 'if ($sh_banner_slides)') !== false, '空广告配置时应隐藏横幅');
check_home_slide(strpos($index, 'sh-home-spotlight') !== false, '接入后台横幅不得移除独立重磅推荐内容');
check_home_slide(strpos($index, '$sh_banner_books') === false, '横幅不应退化为自动推荐作品');

$ad = '<a href="http://reader.example.test/book/1/" target="_blank"><img src="http://reader.example.test/banner-one.jpg" alt="第一张"></a>'
    . '<a href="/book/2/"><img src="/uploads/banner-two.jpg" alt="第二张"></a>'
    . '<a href="javascript:alert(1)"><img src="https://cdn.example.test/banner-three.jpg"></a>'
    . '<a href="https://other.example.test/"><img src="data:image/png;base64,AAAA"></a>'
    . '<a href=""><img src="/uploads/banner-four.jpg"></a>'
    . '<img src="/uploads/orphan.jpg">';
$slides = sh_home_slide_items($ad, 'https://reader.example.test', '/library/');
check_home_slide(count($slides) === 4, '应保留有效图片并跳过无图片链接和危险图片协议');
check_home_slide($slides[0]['pic'] === 'https://reader.example.test/banner-one.jpg', '同站 HTTP 图片应升级到 HTTPS');
check_home_slide($slides[0]['link'] === 'https://reader.example.test/book/1/', '同站 HTTP 链接应升级到 HTTPS');
check_home_slide($slides[1]['pic'] === 'https://reader.example.test/uploads/banner-two.jpg', '相对图片地址应解析到本站');
check_home_slide($slides[2]['link'] === '/library/', '危险链接协议必须回退到书城');
check_home_slide($slides[3]['link'] === '/library/', '空链接必须回退到书城');
check_home_slide($slides[0]['title'] === '第一张' && $slides[1]['title'] === '第二张', '标题应保留图片替代文本');
check_home_slide(sh_home_slide_items('<script>alert(1)</script>', 'https://reader.example.test') === array(), '没有有效横幅时应返回空列表');
check_home_slide(sh_home_slide_items('', 'https://reader.example.test') === array(), '空广告配置应返回空列表');

fwrite(STDOUT, "PASS: 后台横幅顺序、安全 URL、HTTPS 混合内容、空态与独立推荐内容\n");
