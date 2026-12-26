<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function decode_string(string $value): string
{
    return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
}

function pbcode(string $type, int $id): string
{
    return "/$type/$id/";
}

function ico(string $path, int $mode): string
{
    return $path;
}

$root = dirname(__DIR__);
require $root . '/wap/include/catalog.fun.php';
require $root . '/wap/include/home.fun.php';

$index = file_get_contents($root . '/wap/template/index.html');
if (strpos($index, 'data-wap-carousel') === false || strpos($index, 'id="gallery"') !== false || strpos($index, 'koala.min') !== false) {
    throw new RuntimeException('保留可见轮播，不应渲染已隐藏的旧图库。');
}
if (sh_wap_home_legacy_description('<p> 山 海　书盟 </p>') !== '山海书盟') {
    throw new RuntimeException('短简介应保持原格式。');
}
foreach (['山海📚', 'chapter ABC'] as $sample) {
    $summary = sh_wap_home_legacy_description(str_repeat($sample, 200));
    if (!mb_check_encoding($summary, 'UTF-8') || mb_strwidth($summary, 'UTF-8') > 144 || mb_substr($summary, -1, 1, 'UTF-8') !== '…') {
        throw new RuntimeException('推荐位长简介应截短并保持 UTF-8 完整。');
    }
}

// 渲染实际模板，确保横向推荐图不会提前下载，关闭脚本时仍有等价封面。
$sh_wap_home = ['recommendation_categories' => []];
$sh_wap_shelf = ['title' => '测试书架', 'rows' => [[
    'id' => 1, 'scode' => 22, 'title' => '书名', 'author' => '作者',
    'description' => '简介', 'ico' => '/cover.jpg?v=1&size=2', 'subtitle' => 0,
]]];
foreach (['bestsellers', 'bjlj', 'rdjx', 'hrlz', 'qljz'] as $sh_wap_placement) {
    ob_start();
    require $root . '/wap/template/home-recommendation.html';
    $card = ob_get_clean();
    $src = 'src="/cover.jpg?v=1&amp;size=2"';
    if ($sh_wap_placement === 'bestsellers') {
        if (strpos($card, '<img ' . $src) === false || strpos($card, 'data-home-cover') !== false) {
            throw new RuntimeException('首屏书架不得依赖脚本显示封面。');
        }
    } elseif (strpos($card, '<img data-home-cover="/cover.jpg?v=1&amp;size=2"') === false
        || strpos($card, '<noscript><img ' . $src) === false || substr_count($card, $src) !== 1) {
        throw new RuntimeException($sh_wap_placement . ' 应按需加载且仅在无脚本回退中输出 src。');
    }
}
echo "PASS: WAP 首页轮播、卡片摘要、按需加载及无脚本回退\n";
