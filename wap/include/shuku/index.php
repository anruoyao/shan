<?php
require_once dirname(__FILE__) . '/../catalog.fun.php';
$scode = 0;
$page = isset($path[2]) ? intval($path[2]) : 1;
$sh_wap_catalog_options = sh_wap_catalog_options($page);
$template = 'shuku.html';
if ($sh_wap_catalog_options['view'] === 'all') {
    require dirname(__FILE__) . '/../../template/catalog-list.html';
    // 列表已经输出完整页面，不再由入口按原模板名追加分类目录。
    exit;
} else {
    require dirname(__FILE__) . '/../../template/shuku.html';
}
