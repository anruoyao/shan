<?php
function sh_wap_home_legacy_description($value)
{
    // 首页卡片最多展示两行；详情页和 App 仍使用完整的原始数据。
    $text = str_replace(array("\t", ' ', '　'), '', sh_book_description_text($value));
    return mb_strimwidth($text, 0, 144, '…', 'UTF-8');
}

// 首页推荐位在 WAP 与 App 共用，按全站人工标记选书。
function sh_wap_home_placements($fields)
{
    global $dsql;
    $query = "select $fields from ay_content where status=1";
    $placements = array();
    foreach (array('isrecommend' => 8, 'isheadline' => 5, 'bjlj' => 100, 'rdjx' => 100, 'hrlz' => 100, 'qljz' => 100) as $flag => $limit) {
        $placements[$flag] = (array) $dsql->all($query . " and $flag=1 order by id desc limit $limit", 1);
    }
    return $placements;
}

function sh_wap_home_data($channel)
{
    global $dsql;
    $channel = $channel === 'girl' ? 'girl' : 'boy';
    $categories = sh_wap_catalog_channel_categories($channel);
    $scope = sh_wap_catalog_code_scope(array_keys($categories));
    $books = 'select id,scode,title,author,ico,description,uid from ay_content where status=1' . $scope;
    $covers = 'select id,title,author,ico from ay_content where status=1' . $scope;

    $headlines = (array) $dsql->all($books . ' and isheadline=1 order by id desc limit 5', 1);
    $banner = $headlines ? array_slice($headlines, 0, 4) : (array) $dsql->all($books . ' order by visits desc,id desc limit 4', 1);

    $categoryBooks = array();
    foreach ($categories as $scode => $category) {
        $categoryBooks[$scode] = (array) $dsql->all($books . sh_wap_catalog_scope($scode) . ' order by update_time desc,id desc limit 6', 1);
    }

    $placements = sh_wap_home_placements('id,title,author,ico,description,scode,subtitle,uid');
    $recommendations = array();
    foreach (array('bjlj' => '编辑力荐', 'rdjx' => '热度精选', 'hrlz' => '火热连载', 'qljz' => '潜力佳作') as $flag => $title) {
        $recommendations[$flag] = array('title' => $title, 'rows' => $placements[$flag]);
    }

    return array(
        'channel' => $channel,
        'categories' => $categories,
        'category_books' => $categoryBooks,
        'banner' => $banner,
        'trend' => $placements['isheadline'],
        'recommendation_categories' => sh_wap_catalog_categories(),
        'bestsellers' => array(
            'title' => '畅销精品',
            'rows' => $placements['isrecommend'],
            'more' => pbcode('shuku'),
        ),
        'recommendations' => $recommendations,
        'latest' => array(
            array(
                'title' => '新书速递',
                'rows' => (array) $dsql->all($covers . sh_wap_catalog_signed_scope() . ' order by create_time desc,id desc limit 12', 1),
                'more' => sh_wap_catalog_query_url(rtrim(pbcode('paihang', 'new'), '/') . '/all/', array('channel' => $channel, 'signed' => 1)),
                'empty' => '暂无已签约新书',
            ),
            array(
                'title' => '最近更新',
                'rows' => (array) $dsql->all('select id,title,ico,update_time from ay_content where status=1' . $scope . ' order by update_time desc,id desc limit 12', 1),
                'more' => sh_wap_catalog_query_url(pbcode('paihang', 'update', '', 'week'), array('channel' => $channel)),
                'show_date' => true,
            ),
        ),
    );
}
