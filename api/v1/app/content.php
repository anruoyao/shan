<?php
/**
 * App API：书城、分类、列表、排行、搜索、作品详情、目录、章节正文。
 * 分类与频道规则直接复用 WAP 现有函数，保持与站点展示一致。
 */
defined('IS_INDEX') || exit('Forbidden');
require_once ROOT_PATH . '/include/book-contract-state.fun.php';
require_once ROOT_PATH . '/include/app-channel.fun.php';
require_once ROOT_PATH . '/include/book-description.fun.php';

/**
 * Normalize the channel carried by App catalogue requests.
 *
 * The legacy client did not send a channel.  Keeping its deterministic male
 * default is safer than returning an unscoped mixed catalogue; the female
 * client must explicitly request `channel=girl`.
 */
function app_api_channel($default = 'boy')
{
    $default = in_array($default, array('boy', 'girl'), true) ? $default : 'boy';
    $channel = app_api_str('channel', $default);
    return in_array($channel, array('boy', 'girl'), true) ? $channel : $default;
}

function app_api_channel_select($alias = '')
{
    global $dsql;
    if (sh_app_channel_column_exists($dsql, 'slave') !== true) {
        return '';
    }
    $alias = (string) $alias;
    if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        $alias = '';
    }
    return ',' . ($alias === '' ? '' : $alias . '.') . 'app_channel';
}

/** Return App categories that actually contain works assigned to this channel. */
function app_api_channel_categories($channel)
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $rows = sh_wap_catalog_categories();
    $scope = sh_app_channel_scope_sql($channel);
    $items = array();
    foreach ($rows as $scode => $category) {
        $count = $dsql->one('select count(*) as total from ay_content where status=1 and mcode=18'
            . sh_wap_catalog_scope((int) $scode) . $scope, 1);
        if ((int) ($count['total'] ?? 0) > 0) $items[(int) $scode] = $category;
    }
    return $items;
}

function app_api_book_card($row, $categories = null)
{
    if ($categories === null) {
        require_once ROOT_PATH . '/wap/include/catalog.fun.php';
        $categories = sh_wap_catalog_categories();
    }
    $scode = intval(isset($row['scode']) ? $row['scode'] : 0);
    $tags = preg_split('/[\s,，、|]+/u', app_api_book_metadata_text($row['tags'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    return array(
        'id' => intval($row['id']),
        'title' => app_api_book_metadata_text($row['title'] ?? ''),
        'author' => sh_public_author_name(app_api_text(isset($row['author']) ? $row['author'] : '')),
        'cover' => app_api_cover(isset($row['ico']) ? $row['ico'] : ''),
        'description' => mb_substr(sh_book_description_text($row['description'] ?? ''), 0, 120, 'UTF-8'),
        'category_id' => $scode,
        'category' => isset($categories[$scode]) ? $categories[$scode]['name'] : '',
        'state' => intval(isset($row['subtitle']) ? $row['subtitle'] : 0) === 1 ? '完结' : '连载',
        'words' => intval(isset($row['subscode']) ? $row['subscode'] : 0),
        'update_time' => isset($row['update_time']) ? $row['update_time'] : '',
        'tags' => array_slice($tags, 0, 4),
        'visits' => intval(isset($row['visits']) ? $row['visits'] : 0),
        'subscribe_count' => intval(isset($row['num_dy']) ? $row['num_dy'] : 0),
        'recommendation_count' => intval(isset($row['likes']) ? $row['likes'] : 0)
    );
}

function app_api_book_cards($rows, $categories = null)
{
    $list = array();
    foreach ((array) $rows as $row) {
        $list[] = app_api_book_card($row, $categories);
    }
    return $list;
}

function app_api_home()
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    require_once ROOT_PATH . '/wap/include/home.fun.php';

    $channel = app_api_channel();
    $categories = app_api_channel_categories($channel);
    $scope = ' and mcode=18' . sh_app_channel_scope_sql($channel);
    $fields = 'id,scode,title,author,ico,description,subscode,subtitle,tags,visits,num_dy,update_time' . app_api_channel_select();

    $banner = $dsql->all("select $fields from ay_content where status=1 $scope and isheadline=1 order by id desc limit 4", 1);
    if (!$banner) {
        $banner = $dsql->all("select $fields from ay_content where status=1 $scope order by visits desc,id desc limit 4", 1);
    }
    // Filter before LIMIT so global WAP placements cannot be filled by works
    // from the opposite App channel.
    $placements = array();
    foreach (array('isrecommend' => 8, 'isheadline' => 5, 'bjlj' => 100, 'rdjx' => 100, 'hrlz' => 100, 'qljz' => 100) as $flag => $limit) {
        $placements[$flag] = (array) $dsql->all(
            "select $fields from ay_content where status=1 $scope and $flag=1 order by id desc limit $limit",
            1
        );
    }
    $allCategories = sh_wap_catalog_categories();
    $recommendations = array();
    foreach (array('bjlj', 'rdjx', 'hrlz', 'qljz') as $flag) {
        $recommendations[$flag] = app_api_book_cards($placements[$flag], $allCategories);
    }
    $newBooks = $dsql->all("select $fields from ay_content where status=1 $scope" . sh_wap_catalog_signed_scope() . ' order by create_time desc,id desc limit 12', 1);
    $latest = $dsql->all("select $fields from ay_content where status=1 $scope order by update_time desc,id desc limit 12", 1);

    $categoryList = array();
    $categoryBooks = array();
    foreach ($categories as $scode => $category) {
        $categoryList[] = array(
            'id' => intval($scode),
            'name' => $category['name']
        );
        $rows = $dsql->all("select $fields from ay_content where status=1 $scope" . sh_wap_catalog_scope($scode) . " order by update_time desc,id desc limit 6", 1);
        $categoryBooks[] = array(
            'category_id' => intval($scode),
            'category' => $category['name'],
            'books' => app_api_book_cards($rows, $categories)
        );
    }

    app_api_ok(array(
        'channel' => $channel,
        'categories' => $categoryList,
        'banners' => app_api_book_cards($banner, $categories),
        'bestsellers' => app_api_book_cards($placements['isrecommend'], $allCategories),
        'trend' => app_api_book_cards($placements['isheadline'], $allCategories),
        'recommendations' => $recommendations,
        'new_books' => app_api_book_cards($newBooks, $allCategories),
        'latest' => app_api_book_cards($latest, $categories),
        'category_books' => $categoryBooks
    ));
}

function app_api_categories()
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $channel = app_api_channel();
    $categories = app_api_channel_categories($channel);
    $channelScope = ' and mcode=18' . sh_app_channel_scope_sql($channel);
    $items = array();
    foreach ($categories as $category) {
        $categoryScope = sh_wap_catalog_scope($category['scode']);
        $count = $dsql->one('select count(*) as total from ay_content where status=1' . $categoryScope . $channelScope, 1);
        $cover = $category['ico'] ?? '';
        if (!$cover) {
            $coverRow = $dsql->one('select ico from ay_content where status=1' . $categoryScope . $channelScope
                . " and ico<>'' order by isrecommend desc,visits desc,id desc limit 1", 1);
            $cover = $coverRow['ico'] ?? '';
        }
        $items[] = array(
            'id' => intval($category['scode']),
            'name' => $category['name'],
            'cover' => app_api_cover($cover),
            'book_count' => intval($count['total'] ?? 0),
            'channel' => $channel
        );
    }
    app_api_ok(array('channel' => $channel, 'list' => $items));
}

function app_api_category_store()
{
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $channel = app_api_channel();
    $categories = app_api_channel_categories($channel);
    $scode = app_api_int('category_id');
    if (!isset($categories[$scode])) {
        app_api_fail(404, '分类不存在');
    }
    $settings = sh_wap_catalog_settings($scode);
    $shelves = array();
    foreach (array_keys(sh_wap_catalog_sections()) as $section) {
        $rows = sh_wap_catalog_recommendations($scode, $section, 20, $settings, $channel);
        $shelves[$section] = app_api_book_cards($rows, $categories);
    }
    app_api_ok(array('channel' => $channel, 'shelves' => $shelves));
}

function app_api_books()
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $channel = app_api_channel();
    $channelCategories = app_api_channel_categories($channel);

    $categoryInput = app_api_input('category_id', null);
    if ($categoryInput === null || $categoryInput === '') $categoryInput = app_api_input('scode', null);
    if ($categoryInput === null || $categoryInput === '') {
        $scode = 0;
    } elseif (is_int($categoryInput) && $categoryInput >= 0) {
        $scode = $categoryInput;
    } elseif (is_string($categoryInput) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $categoryInput)) {
        $scode = (int) $categoryInput;
    } else {
        app_api_fail(400, '分类参数无效');
    }
    $sort = app_api_str('sort', 'update');
    $state = app_api_str('state', 'all');
    $page = max(1, app_api_int('page', 1));
    $perPage = 20;

    $orders = array(
        'update' => 'update_time desc,id desc',
        'hot' => 'visits desc,id desc',
        'new' => 'create_time desc,id desc',
        'words' => 'cast(subscode as signed) desc,id desc'
    );
    if (!isset($orders[$sort])) {
        $sort = 'update';
    }
    if ($scode && !isset($channelCategories[$scode])) {
        app_api_fail(404, '分类不存在');
    }
    $where = ' and mcode=18' . sh_wap_catalog_scope($scode) . sh_app_channel_scope_sql($channel);
    if ($state === 'serial') {
        $where .= " and subtitle<>'1'";
    } elseif ($state === 'finished') {
        $where .= " and subtitle='1'";
    }

    $count = $dsql->one("select count(*) as total from ay_content where status=1 $where", 1);
    $total = $count ? intval($count['total']) : 0;
    $pages = max(1, intval(ceil($total / $perPage)));
    $page = min($pages, $page);
    $offset = ($page - 1) * $perPage;
    $fields = 'id,scode,title,author,ico,description,subscode,subtitle,tags,visits,num_dy,update_time' . app_api_channel_select();
    $rows = $dsql->all("select $fields from ay_content where status=1 $where order by {$orders[$sort]} limit $offset,$perPage", 1);
    $categories = sh_wap_catalog_categories();

    app_api_ok(array(
        'channel' => $channel,
        'list' => app_api_book_cards($rows, $categories),
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'page_size' => $perPage
    ));
}

function app_api_rank()
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    require_once ROOT_PATH . '/include/rank.fun.php';

    $type = app_api_str('type', 'sale');
    if (!in_array($type, array('sale', 'vote', 'month', 'urge', 'tip', 'fav', 'new', 'update'), true)) {
        $type = 'sale';
    }
    $period = app_api_str('period', 'week');
    $periods = array('day' => 1, 'week' => 7, 'month' => 30, 'all' => 0);
    if (!isset($periods[$period])) {
        $period = 'week';
    }
    $days = $periods[$period];

    $channel = app_api_channel();
    $categories = app_api_channel_categories($channel);
    $categoryInput = app_api_input('category_id', null);
    if ($categoryInput === null || $categoryInput === '') {
        $category = 0;
    } elseif (is_int($categoryInput) && $categoryInput >= 0) {
        $category = $categoryInput;
    } elseif (is_string($categoryInput) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $categoryInput)) {
        $category = (int) $categoryInput;
    } else {
        app_api_fail(400, '分类参数无效');
    }
    if ($category !== 0 && !isset($categories[$category])) {
        app_api_fail(404, '分类不存在');
    }
    $scope = sh_wap_catalog_scope($category);
    $bookScope = sh_wap_catalog_scope($category, 'b.');
    $scope = ' and mcode=18' . $scope . sh_app_channel_scope_sql($channel);
    $bookScope = ' and b.mcode=18' . $bookScope . sh_app_channel_scope_sql($channel, 'b');

    if ($type === 'new' && app_api_int('signed') === 1) {
        $scope .= sh_wap_catalog_signed_scope();
    }

    $rows = array();
    $note = '';
    if (in_array($type, array('month', 'vote', 'urge', 'tip'), true)) {
        require_once ROOT_PATH . '/include/score-ticket.fun.php';
        $rows = sh_score_ticket_rank_rows($dsql, $type, $period, 50, $bookScope);
        $note = $period === 'all' ? '按累计实际投出的票数排序' : '按所选自然周期内实际投出的票数排序';
    } else if ($type === 'fav') {
        $rows = sh_rank_favorite_rows($dsql, $period, $bookScope, 'b.id,b.scode,b.title,b.author,b.description,b.ico,b.subscode,b.subtitle,b.tags,b.visits,b.num_dy,b.likes,b.update_time', 50);
        $note = $period === 'all' ? '按累计收藏人数排序' : '按北京时间所选自然周期内新增收藏人数排序';
    } else if ($type === 'sale') {
        $rows = sh_rank_sale_rows($dsql, $period, $bookScope, 'b.id,b.scode,b.title,b.author,b.description,b.ico,b.subscode,b.subtitle,b.tags,b.visits,b.num_dy,b.likes,b.update_time', 50);
        $note = $period === 'all' ? '按累计订阅排序' : '按北京时间所选自然周期内订阅订单数排序';
    } else {
        $orders = array(
            'new' => 'create_time desc,id desc',
            'update' => 'update_time desc,id desc'
        );
        $field = $type === 'new' ? 'create_time' : 'update_time';
        $filter = $days > 0 ? " and $field >= date_sub(now(), interval $days day)" : '';
        if ($days > 0) {
            $count = $dsql->one("select count(*) as c from ay_content where status=1 $scope $filter", 1);
            if (intval($count['c']) < 10) {
                $fallback = array('day' => 7, 'week' => 30, 'month' => 90);
                $days = isset($fallback[$period]) ? $fallback[$period] : $days;
                $filter = " and $field >= date_sub(now(), interval $days day)";
                $note = '近期作品较少，已扩大时间范围';
            }
        }
        $fields = 'id,scode,title,author,ico,description,subscode,subtitle,tags,visits,num_dy,likes,update_time' . app_api_channel_select();
        $rows = $dsql->all("select $fields from ay_content where status=1 $scope $filter order by {$orders[$type]} limit 50", 1);
    }

    app_api_ok(array(
        'channel' => $channel,
        'type' => $type,
        'period' => $period,
        'note' => $note,
        'list' => array_map(function ($row) use ($categories, $type) {
            $card = app_api_book_card($row, $categories);
            if (in_array($type, array('sale', 'month', 'vote', 'urge', 'tip', 'fav'), true)) {
                $card['rank_metric'] = (int) $row['rank_metric'];
            }
            return $card;
        }, (array) $rows)
    ));
}

function app_api_search()
{
    global $dsql;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';
    $channel = app_api_channel();

    $query = app_api_str('q');
    if ($query === '') {
        $query = app_api_str('keyword');
    }
    $page = max(1, app_api_int('page', 1));
    $perPage = 20;
    if ($query === '') {
        app_api_ok(array('channel' => $channel, 'list' => array(), 'total' => 0, 'page' => 1, 'pages' => 1, 'page_size' => $perPage));
    }

    // 与 WAP 搜索保持相同的实体与通配符处理
    $term = htmlspecialchars($query, ENT_QUOTES, 'UTF-8');
    $exact = addslashes($term);
    $like = addslashes(str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $term));
    $where = "status=1 and mcode=18 and (title like '%$like%' escape '!' or author like '%$like%' escape '!')"
        . sh_app_channel_scope_sql($channel);

    $count = $dsql->one("select count(*) as total from ay_content where $where", 1);
    $total = $count ? intval($count['total']) : 0;
    $pages = max(1, intval(ceil($total / $perPage)));
    $page = min($pages, $page);
    $offset = ($page - 1) * $perPage;
    $fields = 'id,scode,title,author,ico,description,subscode,subtitle,tags,visits,num_dy,update_time' . app_api_channel_select();
    $rows = $dsql->all("select $fields from ay_content where $where
        order by (title='$exact') desc,(author='$exact') desc,visits desc,id desc limit $offset,$perPage", 1);
    $categories = sh_wap_catalog_categories();

    app_api_ok(array(
        'channel' => $channel,
        'keyword' => $query,
        'list' => app_api_book_cards($rows, $categories),
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'page_size' => $perPage
    ));
}

function app_api_book()
{
    global $dsql, $chapter_jb, $free_chapter, $vip_all;
    require_once ROOT_PATH . '/wap/include/catalog.fun.php';

    $id = app_api_int('id');
    if (!$id) {
        $id = app_api_int('book_id');
    }
    if (!$id) {
        app_api_fail(400, '缺少作品ID');
    }
    $book = $dsql->one("select * from ay_content where status=1 and mcode=18 and id=$id limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }

    $categories = sh_wap_catalog_categories();
    $card = app_api_book_card($book, $categories);
    $card['description'] = sh_book_description_text($book['description'] ?? '', true);
    $count = $dsql->one("select count(*) as c from ay_article where status=1 and id=$id", 1);
    $chapterCount = $count ? intval($count['c']) : 0;
    $first = $dsql->one("select xid,xtitle from ay_article where status=1 and id=$id order by xid asc limit 1", 1);
    $latest = $dsql->one("select xid,xtitle from ay_article where status=1 and id=$id order by xid desc limit 1", 1);

    $paidBook = intval($book['gid']) > 0 || $vip_all !== '';
    $freeChapters = intval($free_chapter);
    $chapterPrice = intval($chapter_jb);

    $user = app_api_current_user(false);
    $shelved = false;
    $boughtFull = false;
    $readXid = 0;
    $fullPrice = $paidBook ? max(0, $chapterCount - $freeChapters) * $chapterPrice : 0;
    if ($user) {
        $ucode = intval($user['ucode']);
        $row = $dsql->one("select id from ay_member_stow where uid=$ucode and id=$id limit 1", 1);
        $shelved = (bool) $row;
        if ($paidBook) {
            $last = $dsql->one(sh_purchase_full_coverage_sql($ucode, $id), 1);
            $hasFullPurchase = isset($last['max_xid']);
            $covered = (int) ($last['max_xid'] ?? 0);
            $quote = ($hasFullPurchase && !$covered) ? array('c' => 0)
                : $dsql->one(sh_purchase_full_quote_sql($ucode, $id, max(0, $freeChapters), $covered), 1);
            $remaining = (int) ($quote['c'] ?? 0);
            $fullPrice = $remaining * $chapterPrice;
            $boughtFull = $hasFullPurchase && !$remaining;
        }
        require_once ROOT_PATH . '/include/reading-progress.fun.php';
        if (sh_reading_progress_ready($dsql)) {
            $position = sh_reading_progress_get($dsql, $ucode, $id);
            $readXid = $position['progress']['chapter_id'] ?? 0;
        } else {
            $history = sh_reading_progress_legacy($dsql, $ucode);
            $readXid = $history[$id] ?? 0;
        }
    }

    $card['chapter_count'] = $chapterCount;
    $card['first_chapter'] = $first ? array('chapter_id' => intval($first['xid']), 'title' => app_api_book_metadata_text($first['xtitle'])) : null;
    $card['latest_chapter'] = $latest ? array(
        'chapter_id' => intval($latest['xid']),
        'title' => app_api_book_metadata_text($latest['xtitle']),
        'update_time' => $book['update_time']
    ) : null;
    $card['paid_book'] = $paidBook;
    $card['free_chapters'] = $freeChapters;
    $card['chapter_price'] = $chapterPrice;
    $card['full_price'] = $fullPrice;
    $card['shelved'] = $shelved;
    $card['bought_full'] = $boughtFull;
    $card['read_chapter_id'] = $readXid;
    $card['collection_count'] = intval($book['score'] ?? 0);
    require_once ROOT_PATH . '/include/reader-tip.fun.php';
    $card['support'] = sh_score_ticket_book_support($dsql, $id);

    $ownerId = intval($book['uid'] ?? 0);
    $card['signed'] = $ownerId && sh_book_contract_is_signed($dsql, $id);
    require_once ROOT_PATH . '/wap/include/book-detail.fun.php';
    $detail = sh_wap_book_detail_data($id, $ownerId, $card['author']);
    $card['characters'] = $detail['characters'];
    $card['author_title'] = $detail['author_title'];
    $card['author_bio'] = $detail['author_bio'];
    $channelCode = sh_app_channel_value($book['app_channel'] ?? 0);
    $channelName = $channelCode === 1 ? 'boy' : ($channelCode === 2 ? 'girl' : '');
    $authorBooks = array();
    $authorBookCount = 0;
    if ($channelName !== '' && sh_app_channel_column_exists($dsql, 'slave') === true) {
        $authorScope = "status=1 and mcode=18 and author=(select author from ay_content where id=$id limit 1)"
            . sh_app_channel_scope_sql($channelName);
        $count = $dsql->one("select count(*) as total from ay_content where $authorScope", 1);
        $authorBookCount = (int) ($count['total'] ?? 0);
        $authorBooks = (array) $dsql->all("select id,scode,title,author,ico,description,subscode,subtitle,tags,visits,num_dy,update_time"
            . app_api_channel_select() . " from ay_content where $authorScope order by update_time desc,id desc limit 2", 1);
    }
    $card['author_book_count'] = $authorBookCount;
    $card['author_books'] = app_api_book_cards($authorBooks, $categories);
    // 公开目录优先。App 按配置回退到作品绑定的后台姓名，但不读取登录名。
    // WAP 保持只使用公开目录；后台姓名不代表该责编已在公开目录启用展示。
    $editorName = trim((string) ($detail['editor']['name'] ?? ''));
    if ($editorName === '') {
        $editorCode = intval($book['ucode'] ?? 0);
        if ($editorCode > 0) {
            $editorRow = $dsql->one(
                "select realname from ay_user where ucode=$editorCode limit 1",
                1
            );
            $editorName = app_api_text($editorRow['realname'] ?? '');
        }
    }
    $card['editor_name'] = $editorName;
    $card['team_name'] = $detail['team']['name'] ?? '';

    app_api_ok($card);
}

function app_api_catalog()
{
    global $dsql, $chapter_jb, $free_chapter, $vip_all;

    $id = app_api_int('id');
    if (!$id) {
        $id = app_api_int('book_id');
    }
    if (!$id) {
        app_api_fail(400, '缺少作品ID');
    }
    $book = $dsql->one("select id,gid,title,update_time from ay_content where status=1 and mcode=18 and id=$id limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }

    $page = max(1, app_api_int('page', 1));
    $perPage = min(500, max(20, app_api_int('page_size', 200)));
    $count = $dsql->one("select count(*) as c from ay_article where status=1 and id=$id", 1);
    $total = $count ? intval($count['c']) : 0;
    $pages = max(1, intval(ceil($total / $perPage)));
    $page = min($pages, $page);
    $offset = ($page - 1) * $perPage;

    $rows = $dsql->all("select xid,xtitle from ay_article where status=1 and id=$id
        order by xid asc limit $offset,$perPage", 1);

    $paidBook = intval($book['gid']) > 0 || $vip_all !== '';
    $freeChapters = intval($free_chapter);
    $boughtXids = array();
    $boughtAll = false;
    $boughtThrough = 0;
    $user = app_api_current_user(false);
    if ($user) {
        $ucode = intval($user['ucode']);
        foreach ((array) $dsql->all("select xid,max_xid from ay_member_buy where uid=$ucode and id=$id", 1) as $buy) {
            $xid = intval($buy['xid']);
            if ($xid === 0) {
                $maxXid = (int) $buy['max_xid'];
                $boughtAll = $boughtAll || $maxXid === 0;
                $boughtThrough = max($boughtThrough, $maxXid);
            } else {
                $boughtXids[$xid] = true;
            }
        }
    }

    $chapters = array();
    $index = $offset;
    foreach ((array) $rows as $row) {
        $index++;
        $xid = intval($row['xid']);
        $chapters[] = array(
            'id' => $xid,
            'title' => app_api_book_metadata_text($row['xtitle']),
            'index' => $index,
            'is_free' => !$paidBook || $index <= $freeChapters,
            'bought' => $boughtAll || $xid <= $boughtThrough || isset($boughtXids[$xid]),
            'update_time' => $book['update_time']
        );
    }

    app_api_ok(array(
        'book_id' => $id,
        'title' => app_api_book_metadata_text($book['title']),
        'list' => $chapters,
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'page_size' => $perPage,
        'chapter_price' => intval($chapter_jb)
    ));
}

function app_api_chapter()
{
    $xid = app_api_int('id') ?: app_api_int('chapter_id');
    if (!$xid) {
        app_api_fail(400, '缺少章节ID');
    }
    app_api_ok(app_api_chapter_payload($xid));
}

function app_api_chapter_payload($xid, $includeNavigation = true)
{
    global $dsql, $jsonline, $chapter_jb, $free_chapter, $vip_all;

    $article = $dsql->one("select xid,id,xtitle,content,status from ay_article where xid=$xid limit 1", 1);
    if (!$article || intval($article['status']) !== 1) {
        app_api_fail(404, '章节不存在');
    }
    $bookId = intval($article['id']);
    $book = $dsql->one("select id,title,gid,mcode,author,update_time from ay_content where status=1 and mcode=18 and id=$bookId limit 1", 1);
    if (!$book) {
        app_api_fail(404, '作品不存在');
    }

    $content = (string) $article['content'];
    if (strstr($content, 'http')) {
        if (mb_substr($content, 0, 1, 'UTF-8') !== 'h') {
            $content = str_replace('http', 'htttp', $content);
            $content = sbyouNet_Body($xid, $content, $jsonline);
            $content = str_replace('htttp', 'http', $content);
        } else {
            $content = sbyouNet_Body($xid, $content, $jsonline);
        }
    } else {
        $content = sbyouNet_Body($xid, $content, $jsonline);
    }

    $user = app_api_current_user(false);
    $bought = false;
    if ($user) {
        $ucode = intval($user['ucode']);
        $row = $dsql->one('select idx from ay_member_buy where '.sh_purchase_chapter_where($ucode, $bookId, $xid).' limit 1', 1);
        $bought = (bool) $row;
    }

    $locked = false;
    $reason = '';
    $tip = '';
    $final = $content;
    $paidBook = intval($book['gid']) > 0 || $vip_all !== '';
    if ($paidBook) {
        // checklevel() 清理过期会员余额和订阅；API 读请求不得触发这类隐式写入。
        $expired = false;
        if ($user) {
            $member = $dsql->one("select validdate from ay_member where ucode=" . intval($user['ucode']) . " limit 1", 1);
            $expired = $member && strtotime((string) $member['validdate']) < time();
        }
        $checked = $expired
            ? "vali{697}<p>您的会员已到期，请重新订阅后查看本章。</p>"
            : checkuid($book['mcode'], $bookId, $xid, $content, 'wap');
        if ($checked !== false) {
            $parts = explode('{697}', $checked, 2);
            $final = $parts[0];
            $tipRaw = isset($parts[1]) ? $parts[1] : '';
            if ($tipRaw !== '') {
                $firstPaid = $dsql->one("select xid from ay_article where status=1 and id=$bookId order by xid asc limit " . intval($free_chapter) . ",1", 1);
                $firstPaidXid = $firstPaid ? intval($firstPaid['xid']) : 0;
                if ($firstPaidXid && $xid >= $firstPaidXid) {
                    $locked = true;
                    $tip = app_api_text($tipRaw, 200);
                    $reason = 'pay';
                    if (strpos($tipRaw, '登录') !== false) {
                        $reason = 'login';
                    } elseif (strpos($tipRaw, '到期') !== false) {
                        $reason = 'expired';
                    } elseif (strpos($tipRaw, '权限') !== false || strpos($tipRaw, '暂未开放') !== false) {
                        $reason = 'level';
                    }
                } else {
                    $final = $content;
                }
            }
        }
    }

    // 先做付费鉴权，再做轻量正文清理。
    // 不复用 reptags()，避免每次章节请求遍历全站标签并逐条查询数据库。
    $final = preg_replace('/\{\d{1,6}\}/', '', $final);

    if (!$includeNavigation) {
        return array('content' => $final, 'locked' => $locked, 'tip' => $tip,
            'book_id' => $bookId, 'chapter_id' => $xid);
    }

    $prev = $dsql->one("select xid from ay_article where status=1 and id=$bookId and xid<$xid order by xid desc limit 1", 1);
    $next = $dsql->one("select xid from ay_article where status=1 and id=$bookId and xid>$xid order by xid asc limit 1", 1);
    $balance = $user ? intval($user['jinbi']) : 0;

    return array(
        'book_id' => $bookId,
        'book_title' => app_api_book_metadata_text($book['title']),
        'chapter_id' => $xid,
        'chapter_title' => app_api_book_metadata_text($article['xtitle']),
        'content' => $final,
        'locked' => $locked,
        'reason' => $reason,
        'tip' => $tip,
        'bought' => $bought,
        'price' => intval($chapter_jb),
        'balance' => $balance,
        'prev_chapter_id' => $prev ? intval($prev['xid']) : 0,
        'next_chapter_id' => $next ? intval($next['xid']) : 0,
        'update_time' => $book['update_time']
    );
}
