<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 通过独立 PHP 请求执行真实 WAP 入口及模板，数据库与会话均使用只读样本。
function check_catalog_page($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--render') {
    define('ROOT_PATH', dirname(__DIR__));
    define('SITE_DIR', '');
    error_reporting(E_ALL);
    $_SERVER['QUERY_STRING'] = $argv[2];
    $_SERVER['REQUEST_URI'] = '/wap/?' . $argv[2];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_USER_AGENT'] = 'Mobile catalog page test';
    $_COOKIE = $_SESSION = array();
    parse_str($argv[2], $_GET);

    function decode_string($value) { return htmlspecialchars_decode(stripslashes($value), ENT_QUOTES); }
    function xxx_url($file) { return file_get_contents($file); }
    function session($key) { return ''; }
    function pcbase($mode = '') { return $mode === 'all' ? 'http://example.test/' : '/'; }
    function wapbase($mode = '') { return $mode === 'all' ? 'http://example.test/wap/' : '/wap/'; }
    function ico($value, $mode = 0) { return '/cover.jpg'; }
    function axd($id) { return ''; }
    function pbcode($type, $id = '', ...$unused)
    {
        if ($type === 'category') return '/wap/?' . $id . '/';
        return '/wap/?pbcode/' . $type . '/' . ($id === '' ? '' : $id . '/');
    }

    // 未知查询直接失败，不连接本机或线上数据库，也不模拟任何写操作。
    $dsql = new class {
        private function categories()
        {
            return array(
                array('scode' => 22, 'pcode' => 0, 'name' => '玄幻', 'ico' => 'cover.jpg', 'filename' => 'xuanhuan', 'title' => '', 'keywords' => '', 'description' => ''),
                array('scode' => 67, 'pcode' => 0, 'name' => '女频', 'ico' => 'cover.jpg', 'filename' => 'girl', 'title' => '', 'keywords' => '', 'description' => '')
            );
        }

        public function one($sql, $unused = null)
        {
            if (preg_match("/^select value from ay_config where name='(?:login_statuss|register_statuss)'/", $sql)) return array('value' => '1');
            if (preg_match("/^select scode from ay_content_sort where filename='([^']+)'/", $sql, $match)) {
                foreach ($this->categories() as $category) if ($category['filename'] === $match[1]) return $category;
                return array('scode' => 0);
            }
            if (preg_match('/^select scode,name,title,keywords,description,filename from ay_content_sort where status=1 and scode=(\d+)/', $sql, $match)) {
                foreach ($this->categories() as $category) if ($category['scode'] === intval($match[1])) return $category;
                return null;
            }
            if (strpos($sql, 'select count(*) as total from ay_content where status=1') === 0) {
                return array('total' => strpos($sql, "scode in (67) and subtitle='1'") !== false ? 0 : 41);
            }
            throw new RuntimeException('意外单行查询：' . $sql);
        }

        public function all($sql, $unused = null)
        {
            if (strpos($sql, 'select scode,pcode,name,ico from ay_content_sort') === 0) return $this->categories();
            if (strpos($sql, 'select name,value from ay_config') === 0) return array();
            if (strpos($sql, 'select scode,count(*) as total from ay_content') === 0) return array(array('scode' => 22, 'total' => 41), array('scode' => 67, 'total' => 1));
            if (strpos($sql, 'select id,scode,title,author,description,ico,subscode,subtitle,tags from ay_content where status=1') === 0) {
                if (strpos($sql, "scode in (67) and subtitle='1'") !== false) return array();
                $offset = preg_match('/ limit (\d+),20$/', $sql, $match) ? intval($match[1]) : 0;
                return array(array('id' => 101 + $offset, 'scode' => 22, 'title' => '测试作品' . (101 + $offset), 'author' => '测试作者', 'description' => '简介', 'ico' => 'cover.jpg', 'subscode' => 10000, 'subtitle' => strpos($sql, "subtitle='1'") === false ? '0' : '1', 'tags' => ''));
            }
            throw new RuntimeException('意外多行查询：' . $sql);
        }
    };

    $id = $xid = $lastid = $memberadd = $xxx_time = $xxx_jinbi = $siteicp = $sitestatistical = $appdown = '';
    $x2x = 0;
    $HTTP_HOST = 'example.test';
    $pcbaseall = pcbase('all');
    $sitetitle = '测试站点';
    $seoArr = array('栏目名' => 'name', '网站名' => 'sitetitle');

    // 旧版加密 WAP 帮助文件不参与分类页面，隔离它以便在 PHP CLI 下只测真实路由和模板。
    set_include_path($argv[3] . PATH_SEPARATOR . get_include_path());
    chdir(ROOT_PATH . '/wap');
    require ROOT_PATH . '/wap/index.php';
    exit;
}

function render_catalog_page($query, $shim)
{
    $process = proc_open(array(PHP_BINARY, __FILE__, '--render', $query, $shim), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    check_catalog_page(is_resource($process), '无法启动 PHP 渲染进程');
    fclose($pipes[0]);
    $html = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check_catalog_page(proc_close($process) === 0, $query . ' 渲染失败：' . $errors . $html);
    // 普通移动端 UA 下，旧 SEO 代码未初始化 appcss；除此以外不得产生 PHP 诊断。
    $unexpected = preg_replace('~^PHP (?:Warning|Notice):\s+Undefined variable(?:: appcss| \$appcss) in .*/wap/include/abc\.seo\.php on line \d+\s*$~m', '', $errors);
    check_catalog_page(trim($unexpected) === '', $query . ' 出现意外 PHP 诊断：' . $errors);
    check_catalog_page(substr_count($html, '<!DOCTYPE html>') === 1 && substr_count($html, '</html>') === 1, $query . ' 必须只输出一份完整 HTML 文档');
    check_catalog_page(substr_count($html, 'class="catalog-topbar"') === 1 && substr_count($html, 'class="ru-bottom-nav"') === 1, $query . ' 必须只输出一组页头和底部导航');
    return $html;
}

$shim = sys_get_temp_dir() . '/wap-catalog-page-' . bin2hex(random_bytes(8));
check_catalog_page(mkdir($shim . '/include', 0700, true), '无法创建隔离帮助文件目录');
try {
    check_catalog_page(file_put_contents($shim . '/include/wap.fun.php', '<?php // 分类页面不依赖旧版 WAP 帮助文件。') !== false, '无法创建隔离帮助文件');
    $directory = render_catalog_page('pbcode/shuku/', $shim);
    check_catalog_page(strpos($directory, '<main class="catalog-directory">') !== false && strpos($directory, '荣誉殿堂') !== false && strpos($directory, '?pbcode/shuku/&amp;view=all') !== false, '分类页应保留频道、排行和全部作品入口');
    preg_match('~<title>[^<]+</title>~', $directory, $directoryTitle);
    check_catalog_page(!empty($directoryTitle), '分类页应保留原 SEO 标题');
    $girl = render_catalog_page('pbcode/shuku/&channel=girl', $shim);
    check_catalog_page(strpos($girl, '女生分类') !== false && strpos($girl, 'class="catalog-tile__name">女频') !== false, '女生频道应继续展示对应分类');
    foreach (array('22/', 'xuanhuan/') as $query) {
        $store = render_catalog_page($query, $shim);
        check_catalog_page(strpos($store, '<main class="catalog-store">') !== false && strpos($store, '热门推荐') !== false && strpos($store, '?22/&amp;view=all') !== false, $query . ' 分类书城应保留推荐和进入全部作品入口');
    }
    preg_match('~<title>[^<]+</title>~', $store, $storeTitle);
    check_catalog_page(!empty($storeTitle), '分类书城应保留原 SEO 标题');

    foreach (array(
        'pbcode/shuku/&view=all', 'pbcode/shuku/&view=all&sort=words&state=finished&pg=2', 'pbcode/shuku/2/', 'pbcode/shuku/&pg=2',
        '22/&view=all', '22/&view=all&sort=words&state=finished&pg=2', '22_2/', '22/&pg=2',
        'xuanhuan/&view=all', 'xuanhuan_2/', '22/&shelf=hot'
    ) as $query) {
        $html = render_catalog_page($query, $shim);
        check_catalog_page(strpos($html, '<main class="catalog-library">') !== false && strpos($html, '<main class="catalog-directory">') === false && strpos($html, '<main class="catalog-store">') === false, $query . ' 只应渲染作品列表，不能追加分类目录或推荐书城');
        $base = strpos($query, 'pbcode/shuku/') === 0 ? '/wap/?pbcode/shuku/' : '/wap/?22/';
        check_catalog_page(strpos($html, $base === '/wap/?pbcode/shuku/' ? $directoryTitle[0] : $storeTitle[0]) !== false, $query . ' 应保留原 SEO 标题');
        check_catalog_page(strpos($html, 'class="catalog-topbar__back" href="' . $base . '"') !== false, $query . ' 应保留返回原目录/书城入口');
        check_catalog_page(strpos($html, 'href="http://example.test/wap/?pbcode/shuku/" aria-current="page"') !== false, $query . ' 应保留底栏发现入口');
        if (strpos($query, 'shelf=') !== false) {
            check_catalog_page(strpos($html, '<h2>热门推荐</h2>') !== false && strpos($html, 'class="catalog-filters"') === false, '推荐更多应保持原列表形式');
        } else {
            check_catalog_page(strpos($html, '<h2>全部作品</h2>') !== false && strpos($html, 'class="catalog-filters"') !== false && strpos($html, 'class="catalog-states"') !== false && strpos($html, 'class="catalog-pagination"') !== false, $query . ' 应保留全部作品标题、排序、状态和分页');
            if (strpos($query, 'pg=2') !== false || strpos($query, '_2/') !== false || strpos($query, 'shuku/2/') !== false) {
                check_catalog_page(strpos($html, '2 / 3') !== false && strpos($html, '测试作品121') !== false, $query . ' 应进入列表第二页');
            }
            if (strpos($query, 'state=finished') !== false) {
                check_catalog_page(strpos($html, '&amp;sort=words&amp;state=finished&amp;pg=3') !== false && strpos($html, '&amp;sort=words&amp;state=finished&amp;pg=1') !== false && strpos($html, 'aria-current="page">字数最多') !== false && strpos($html, 'aria-current="page">完本') !== false, $query . ' 筛选、排序和翻页应保持列表 URL 状态');
            }
        }
    }
    $empty = render_catalog_page('67/&view=all&state=finished', $shim);
    check_catalog_page(strpos($empty, '<main class="catalog-library">') !== false && strpos($empty, '暂无作品') !== false && strpos($empty, '<main class="catalog-store">') === false && strpos($empty, 'class="catalog-pagination"') === false, '无匹配作品时应只显示列表空状态');
} finally {
    unlink($shim . '/include/wap.fun.php');
    rmdir($shim . '/include');
    rmdir($shim);
}

echo "PASS: WAP 分类目录、数字/别名书城、全站/分类全部作品、历史分页、排序筛选、更多推荐及返回导航，仅输出一份完整页面\n";
