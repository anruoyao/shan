<?php
if (!function_exists('sh_author_is_private')) {
    function sh_author_is_private($author) { return false; }
}
if (!function_exists('sh_public_author_name')) {
    function sh_public_author_name($author) { return trim((string) $author); }
}
// WAP 读者页面的展示工具；仅读取已有数据，不处理资金、签到或权限变更。
function sh_reader_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function sh_reader_text($value)
{
    return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES, 'UTF-8'));
}

function sh_reader_num($value)
{
    $value = max(0, intval($value));
    return $value >= 10000 ? rtrim(rtrim(number_format($value / 10000, 1, '.', ''), '0'), '.') . '万' : (string) $value;
}

function sh_reader_url($type, $id = '')
{
    return rtrim(wapbase('all'), '/') . '/?pbcode/profile/' . $type . '/' . max(0, intval($id)) . '/';
}

function sh_reader_member_url($mode)
{
    return pbcode('member', $mode, '', 'all');
}

function sh_reader_image($value)
{
    $value = trim((string) $value);
    if ($value === '' || preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/\/)/i', $value) && !preg_match('/^https?:\/\//i', $value)) return '';
    return ico($value, 1);
}

function sh_reader_icon($name)
{
    $paths = array(
        'home' => '<path d="m3 11 9-8 9 8v10H3z"/><path d="M9 21v-7h6v7"/>',
        'shelf' => '<path d="m5 5 11-3v17L5 22z"/><path d="M8 3 3 5v17h16V6"/>',
        'discover' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2z"/>',
        'people' => '<circle cx="9" cy="7" r="4"/><path d="M2 21v-3a7 7 0 0 1 12-5M17 21l-5-5a3 3 0 0 1 5-3 3 3 0 0 1 5 3z"/>',
        'profile' => '<rect x="4" y="4" width="16" height="18" rx="2"/><path d="M9 2h6v5H9zM8 12h8M8 16h5"/>',
        'works' => '<rect x="3" y="7" width="18" height="6" rx="1"/><rect x="3" y="16" width="18" height="6" rx="1"/><path d="M6 4h12M10 10h4M10 19h4"/>',
        'column' => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M16 3v18M7 7h6M7 11h6M7 15h4"/>',
        'star' => '<path d="m12 2 3.1 6.3 7 .9-5 4.9 1.2 6.9-6.3-3.3L5.7 21l1.2-6.9-5-4.9 7-.9z"/>',
        'comment' => '<path d="M3 3h18v14H9l-6 5zM7 7h10M7 11h7"/>',
        'wallet' => '<path d="m4 7 12-5 2 5M3 7h18v14H3z"/><path d="M21 12h-6v5h6"/><circle cx="17" cy="14.5" r=".6"/>',
        'coin' => '<path d="M8 3h8l-2 4c5 3 7 7 6 11s-15 4-16 0 1-8 6-11zM8 7h8M9 12l3 3 3-3M9 15h6M12 15v4"/>',
        'crown' => '<path d="m2 7 6 5 4-9 4 9 6-5-3 14H5zM5 18h14"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M7 2v5M17 2v5M3 9h18m-14 6 3 3 6-6"/>',
        'bell' => '<path d="M19 17H5l2-4V9a5 5 0 0 1 10 0v4zM9 21h6M12 2v2"/>',
        'settings' => '<path d="m9 3-1 3-3 1-2 3 2 2-1 4 3 1 2 4h6l2-4 3-1-1-4 2-2-2-3-3-1-1-3z"/><circle cx="12" cy="12" r="3"/>',
        'history' => '<circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 3"/>',
        'ticket' => '<path d="M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4zM15 5v3m0 3v2m0 3v3M7 9h4M7 14h4"/>',
        'packet' => '<rect x="5" y="2" width="14" height="20" rx="2"/><path d="M5 7q7 9 14 0"/><circle cx="12" cy="13" r="2"/>',
        'more' => '<circle cx="4" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="20" cy="12" r="1"/>',
        'back' => '<path d="m15 4-8 8 8 8"/>',
        'arrow' => '<path d="m9 5 7 7-7 7"/>',
        'avatar' => '<circle cx="12" cy="12" r="12" fill="#eeedf6" stroke="none"/><path d="M2 22c1-7 6-7 10-7s9 0 10 7" fill="#9298b8" stroke="none"/><ellipse cx="12" cy="10" rx="4.5" ry="6" fill="#fff" stroke="none"/><path d="M7 10C4-1 22-1 17 11l-1-6c-4 3-7-2-8 1z" fill="#6e779e" stroke="none"/>'
    );
    return isset($paths[$name]) ? '<svg class="ru-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>' : '';
}

function sh_reader_avatar($image, $name, $class = '')
{
    $src = sh_reader_image($image);
    return '<span class="ru-avatar ' . sh_reader_e($class) . '">' . sh_reader_icon('avatar') . ($src ? '<img src="' . sh_reader_e($src) . '" alt="' . sh_reader_e($name) . '的头像" onerror="this.hidden=true">' : '') . '</span>';
}

function sh_reader_optional_fields(?callable $app_read = null): array
{
    global $dsql;
    static $fields = [];
    $source = $app_read === null ? 'wap' : 'app';
    if (!isset($fields[$source])) {
        $sql = "show columns from ay_member where Field in ('author_title','author_honor','author_bio')";
        $columns = $app_read === null ? (array) $dsql->all($sql, 1) : $app_read($sql);
        $fields[$source] = array_values(array_intersect(
            array_column($columns, 'Field'),
            ['author_title', 'author_honor', 'author_bio']
        ));
    }
    return $fields[$source];
}

function sh_reader_home()
{
    global $dsql;
    $uid = max(0, intval(session('pboot_ucode')));
    $data = array('ucode' => $uid, 'nickname' => '书友', 'headpic' => '', 'gname' => '普通用户', 'jinbi' => 0, 'score' => 0);
    if (!$uid) return $data;
    $row = $dsql->one("select nickname,headpic,gid,jinbi,score from ay_member where ucode=$uid limit 1", 1);
    if (!$row) return $data;
    $data['nickname'] = sh_reader_text($row['nickname'] ?? '') ?: '书友';
    $data['headpic'] = $row['headpic'] ?? '';
    $data['score'] = intval($row['score'] ?? 0);
    $data['jinbi'] = intval($row['jinbi'] ?? 0);
    $gid = max(0, intval($row['gid'] ?? 0));
    if ($gid) {
        $group = $dsql->one("select gname from ay_member_group where gcode=$gid limit 1", 1);
        $data['gname'] = sh_reader_text($group['gname'] ?? '') ?: '普通用户';
    }
    return $data;
}

function sh_reader_history()
{
    global $dsql;
    $uid = max(0, intval(session('pboot_ucode')));
    if ($uid) {
        require_once dirname(__DIR__, 2) . '/include/reading-progress.fun.php';
        return sh_reading_progress_history($dsql, $uid);
    }
    $raw = $_COOKIE['Readed'] ?? '';
    $history = array();
    foreach (explode(',', substr((string) $raw, 0, 100000)) as $entry) {
        if (!preg_match('/^([1-9][0-9]{0,9})(?:-([0-9]{1,10}))?$/D', trim($entry), $matches)) continue;
        $id = intval($matches[1]);
        if (!isset($history[$id])) $history[$id] = intval($matches[2] ?? 0);
    }
    return $history;
}

function sh_reader_book($id, $xid = 0)
{
    global $dsql;
    $id = max(0, intval($id));
    $xid = max(0, intval($xid));
    if (!$id) return null;
    $row = $dsql->one("select id,uid,ucode,scode,title,ico,author,description,subtitle,subscode,update_time from ay_content where status=1 and id=$id limit 1", 1);
    if (!$row) return null;
    $latest = $dsql->one("select xid,xtitle from ay_article where status=1 and id=$id order by xid desc limit 1", 1);
    $progress = $xid ? $dsql->one("select xid,xtitle from ay_article where status=1 and id=$id and xid=$xid limit 1", 1) : array();
    $category = max(0, intval($row['scode'] ?? 0));
    $sort = $category ? $dsql->one("select name from ay_content_sort where scode=$category limit 1", 1) : array();
    $row['latest'] = sh_reader_text($latest['xtitle'] ?? '');
    $row['progress'] = sh_reader_text($progress['xtitle'] ?? '');
    $row['read_url'] = !empty($progress['xid']) ? pbcode('article', intval($progress['xid']), '', 'all') : pbcode('book', $id, '', 'all');
    $row['category'] = sh_reader_text($sort['name'] ?? '');
    return $row;
}

function sh_reader_shelf($mode, $page = 1, $all = false)
{
    global $dsql;
    $history = sh_reader_history();
    $items = $history;
    if ($mode === 'shelf') {
        $items = array();
        $uid = max(0, intval(session('pboot_ucode')));
        if ($uid) foreach ((array) $dsql->all("select id,xid from ay_member_stow where uid=$uid order by create_time desc", 1) as $row) {
            $id = max(0, intval($row['id'] ?? 0));
            if ($id) $items[$id] = $history[$id] ?? max(0, intval($row['xid'] ?? 0));
        }
    }
    // 过滤下架、删除的作品，使空状态与分页和公开书籍一致。
    if ($items) {
        $visible = array();
        foreach ((array) $dsql->all('select id from ay_content where status=1 and id in (' . implode(',', array_keys($items)) . ')', 1) as $row) $visible[intval($row['id'])] = true;
        $items = array_intersect_key($items, $visible);
    }
    $total = count($items);
    $page = $all ? 1 : min(max(1, intval($page)), max(1, intval(ceil($total / 10))));
    if (!$all) $items = array_slice($items, ($page - 1) * 10, 10, true);
    $books = array();
    foreach ($items as $id => $xid) {
        $book = sh_reader_book($id, $xid);
        if ($book) $books[] = $book;
    }
    return array('books' => $books, 'total' => $total, 'page' => $page);
}

function sh_reader_pager($total, $page, $size, $url, $parameter = 'page')
{
    $pages = max(1, intval(ceil($total / $size)));
    if ($pages <= 1) return '';
    $html = '<nav class="ru-pagination" aria-label="分页">';
    $separator = strpos($url, '?') === false ? '?' : '&';
    if ($page > 1) $html .= '<a href="' . sh_reader_e($url . $separator . $parameter . '=' . ($page - 1)) . '">上一页</a>';
    $html .= '<span>' . intval($page) . ' / ' . $pages . '</span>';
    if ($page < $pages) $html .= '<a href="' . sh_reader_e($url . $separator . $parameter . '=' . ($page + 1)) . '">下一页</a>';
    return $html . '</nav>';
}

function sh_reader_directory()
{
    $directory = require __DIR__ . '/profile-directory.php';
    return array('editors' => (array) ($directory['editors'] ?? array()), 'teams' => (array) ($directory['teams'] ?? array()));
}

require_once dirname(__DIR__, 2) . '/include/author-points.fun.php';
require_once dirname(__DIR__, 2) . '/include/public-profile.fun.php';

function sh_reader_profile($type, $id, $author_name = '', $legacy_page = 1)
{
    $data = sh_reader_profile_data($type, $id, $author_name, array(
        'reviews_page' => $_GET['page'] ?? 1,
        'posts_page' => $_GET['posts_page'] ?? 1,
        'paragraphs_page' => $_GET['paragraph_page'] ?? 1,
        'authors_page' => $_GET['authors_page'] ?? 1,
        'works_page' => $_GET['works_page'] ?? $legacy_page
    ));
    $author_name = trim((string) $author_name);
    $data['url'] = $data['type'] === 'author' && intval($id) <= 0 && $author_name !== ''
        ? rtrim(wapbase('all'), '/') . '/?pbcode/author/' . rawurlencode($author_name) . '/'
        : sh_reader_url($data['type'], $data['id']);
    return $data;
}

/** Shared WAP/App read model. The App caller supplies a primary-only reader. */
function sh_reader_profile_data($type, $id, $author_name = '', array $pages = [], ?callable $app_read = null): array
{
    global $dsql;
    $one = $app_read === null
        ? static fn (string $sql): array => (array) $dsql->one($sql, 1)
        : static fn (string $sql): array => $app_read($sql)[0] ?? [];
    $all = $app_read ?? static fn (string $sql): array => (array) $dsql->all($sql, 1);
    $id = max(0, intval($id));
    $type = in_array($type, array('user', 'author', 'editor', 'team'), true) ? $type : 'user';
    if ($type === 'author' && sh_author_is_private($author_name)) {
        $type = 'user';
        $id = 0;
        $author_name = '';
    }
    $data = array('type' => $type, 'id' => $id, 'found' => false, 'name' => array('user' => '用户主页', 'author' => '作者主页', 'editor' => '编辑主页', 'team' => '编辑组主页')[$type], 'avatar' => '', 'bio' => '', 'title' => '', 'honors' => array(), 'level' => null, 'group' => '', 'days' => 0, 'words' => 0, 'fans' => 0, 'books' => array(), 'book_count' => 0, 'authors' => array(), 'author_count' => 0, 'editors' => array(), 'team' => null, 'comments' => array(), 'comment_count' => 0, 'page' => 1, 'author_page' => 1, 'topics' => array(), 'topic_count' => 0, 'posts_page' => 1, 'paragraphs' => array(), 'paragraph_count' => 0, 'paragraph_page' => 1);
    $data['teams'] = array();
    $data['works_page'] = 1;
    $where = '';
    if ($type === 'user' || $type === 'author') {
        $fields = $type === 'user'
            ? 'id,ucode,' . sh_public_nickname_sql() . ' as nickname,headpic,gid'
            : 'id,ucode,nickname,headpic,gid,sign,register_time';
        foreach (sh_reader_optional_fields($app_read) as $field) $fields .= ',' . $field;
        $member = $id ? $one("select $fields from ay_member where status=1 and ucode=$id limit 1") : array();
        $author_name = trim((string) $author_name);
        if (!$id && $type === 'author' && $author_name !== '') {
            // 旧作者 URL 继续按作品署名访问；十六进制字面量避免把姓名拼入 SQL。
            $hex = '0x' . bin2hex($author_name);
            $owners = (array) $dsql->all("select distinct uid from ay_content where status=1 and author=$hex", 1);
            if (count($owners) === 1 && intval($owners[0]['uid'] ?? 0) > 0) {
                $owner = intval($owners[0]['uid']);
                $candidate = $dsql->one("select $fields from ay_member where status=1 and ucode=$owner limit 1", 1);
                if (sh_reader_text($candidate['nickname'] ?? '') === $author_name) $member = $candidate;
            }
            $where = "c.status=1 and c.author=$hex";
            $data['name'] = $author_name;
            $data['found'] = count($owners) > 0;
        }
        if ($member) {
            $data['found'] = true;
            $data['id'] = intval($member['ucode']);
            $data['name'] = $type === 'user'
                ? sh_public_nickname($member['nickname'] ?? '')
                : (sh_reader_text($member['nickname'] ?? '') ?: '书友');
            $data['avatar'] = $member['headpic'] ?? '';
            $data['bio'] = sh_reader_text($member['author_bio'] ?? '');
            $data['title'] = sh_reader_text($member['author_title'] ?? '');
            $data['honors'] = array_values(array_filter(array_map('sh_reader_text', explode(',', (string) ($member['author_honor'] ?? '')))));
            if ($type === 'author') {
                $data['level'] = 0;
                if (intval($member['sign'] ?? 0) === 3 && author_fee_points_schema_available()) {
                    $points = author_fee_points_data($data['id']);
                    $data['level'] = author_fee_level($points['total'], $member['sign']);
                }
                $stamp = strtotime($member['register_time'] ?? '');
                $data['days'] = $stamp ? max(1, intval(floor((time() - $stamp) / 86400)) + 1) : 0;
            }
            $gid = max(0, intval($member['gid'] ?? 0));
            $group = $gid ? $one("select gname from ay_member_group where gcode=$gid limit 1") : array();
            $data['group'] = sh_reader_text($group['gname'] ?? '');
            if ($where === '') $where = 'c.status=1 and c.uid=' . $data['id'];
            if ($type === 'user') {
                $member_id = intval($member['id']);
                $comment_where = "a.status=1 and a.uid=$member_id and c.status=1";
                if ($app_read !== null) {
                    // The native book-review detail only serves original reviews on novels.
                    $comment_where .= " and c.mcode=18 and a.update_user=''";
                }
                $row = $one("select count(*) as total from ay_member_comment a inner join ay_content c on a.contentid=c.id where $comment_where");
                $data['comment_count'] = intval($row['total'] ?? 0);
                $data['page'] = min(max(1, intval($pages['reviews_page'] ?? 1)), max(1, intval(ceil($data['comment_count'] / 10))));
                $offset = ($data['page'] - 1) * 10;
                $data['comments'] = $all("select a.id,a.comment,a.create_time,c.id as book_id,c.title from ay_member_comment a inner join ay_content c on a.contentid=c.id where $comment_where order by a.id desc limit $offset,10");

                // Public community topics use member.id; the profile route itself continues to use ucode.
                require_once dirname(__DIR__, 2) . '/include/club.fun.php';
                $feed = sh_reader_profile_topics($member_id, max(1, intval($pages['posts_page'] ?? 1)), sh_club_mode(), 'sh_club_model');
                $data['topics'] = $feed['items'];
                $data['topic_count'] = $feed['total'];
                $data['posts_page'] = $feed['page'];

                require_once dirname(__DIR__, 2) . '/include/paragraph-comment.fun.php';
                $paragraph_visible = sh_paragraph_comment_visible_sql('p');
                $paragraph_where = "p.uid=" . intval($member['ucode']) . " and p.idx>0 and $paragraph_visible and a.status=1 and b.status=1";
                $row = $one("select count(*) as total from ay_member_xidcmt p join ay_article a on a.xid=p.xid join ay_content b on b.id=a.id where $paragraph_where");
                $data['paragraph_count'] = intval($row['total'] ?? 0);
                $data['paragraph_page'] = min(max(1, intval($pages['paragraphs_page'] ?? 1)), max(1, intval(ceil($data['paragraph_count'] / 10))));
                $paragraph_offset = ($data['paragraph_page'] - 1) * 10;
                $data['paragraphs'] = $all("select p.xid,p.idx,p.comment,p.update_time,a.xtitle,b.id as book_id,b.title from ay_member_xidcmt p join ay_article a on a.xid=p.xid join ay_content b on b.id=a.id where $paragraph_where order by p.id desc limit $paragraph_offset,10");
            }
        }
    } else {
        $directory = sh_reader_directory();
        if ($type === 'team' && !$id) foreach ($directory['teams'] as $team_id => $team) {
            if (intval($team_id) > 0 && trim((string) ($team['name'] ?? '')) !== '') $data['teams'][] = array('id' => intval($team_id), 'name' => sh_reader_text($team['name']), 'avatar' => $team['avatar'] ?? '', 'bio' => sh_reader_text($team['bio'] ?? ''));
        }
        $entry = $directory[$type === 'editor' ? 'editors' : 'teams'][$id] ?? array();
        $editor_ids = array();
        if ($entry && trim((string) ($entry['name'] ?? '')) !== '') {
            $data['found'] = true;
            $data['name'] = sh_reader_text($entry['name']);
            $data['avatar'] = $entry['avatar'] ?? '';
            $data['bio'] = sh_reader_text($entry['bio'] ?? '');
            if ($type === 'editor') {
                $editor_ids[] = $id;
                $team_id = max(0, intval($entry['team'] ?? 0));
                if (isset($directory['teams'][$team_id])) $data['team'] = array('id' => $team_id, 'name' => sh_reader_text($directory['teams'][$team_id]['name'] ?? '编辑组'));
            }
        }
        if ($type === 'team') foreach ($directory['editors'] as $editor_id => $editor) {
            if (intval($editor_id) < 1 || trim((string) ($editor['name'] ?? '')) === '') continue;
            if ($id && (!$data['found'] || intval($editor['team'] ?? 0) !== $id)) continue;
            $data['editors'][] = array('id' => intval($editor_id), 'name' => sh_reader_text($editor['name']), 'avatar' => $editor['avatar'] ?? '', 'bio' => sh_reader_text($editor['bio'] ?? ''));
            if ($id && $data['found']) $editor_ids[] = intval($editor_id);
        }
        // 后台账号名、真实姓名及角色表不作为公开资料，仅展示主动发布的编辑资料。
        if ($editor_ids) {
            $where = 'c.status=1 and c.ucode in (' . implode(',', $editor_ids) . ') and exists (select 1 from ay_member m where m.status=1 and m.sign=3 and m.ucode=c.uid)';
            $row = $dsql->one("select count(distinct m.ucode) as total from ay_member m inner join ay_content c on c.uid=m.ucode where $where", 1);
            $data['author_count'] = intval($row['total'] ?? 0);
            $data['author_page'] = min(max(1, intval($pages['authors_page'] ?? 1)), max(1, intval(ceil($data['author_count'] / 12))));
            $offset = ($data['author_page'] - 1) * 12;
            $data['authors'] = (array) $dsql->all("select distinct m.ucode,m.nickname,m.headpic from ay_member m inner join ay_content c on c.uid=m.ucode where $where order by m.ucode desc limit $offset,12", 1);
        }
    }
    if ($where !== '' && ($type !== 'user' || $data['found'])) {
        $fields = $type === 'author' ? 'count(*) as total,sum(cast(c.subscode as unsigned)) as words,sum(c.score) as fans' : 'count(*) as total';
        $row = $one("select $fields from ay_content c where $where");
        $data['book_count'] = intval($row['total'] ?? 0);
        $data['words'] = max(0, intval($row['words'] ?? 0));
        $data['fans'] = max(0, intval($row['fans'] ?? 0));
        $book_page = min(max(1, intval($pages['works_page'] ?? 1)), max(1, intval(ceil($data['book_count'] / 12))));
        $data['works_page'] = $book_page;
        if ($type !== 'user') $data['page'] = $book_page;
        $offset = ($book_page - 1) * 12;
        $data['books'] = $all("select c.id,c.title,c.author,c.ico,c.description,c.subtitle,c.subscode,s.name as category from ay_content c left join ay_content_sort s on c.scode=s.scode where $where order by c.update_time desc,c.id desc limit $offset,12");
    }
    return $data;
}

/** The public profile is never a way to view pilot/off community activity. */
function sh_reader_profile_topics(int $member_id, int $page, string $mode, callable $model): array
{
    if ($mode === 'public') {
        try {
            $club = $model();
            if ($club->ready()) {
                return $club->memberTopics($member_id, $page);
            }
        } catch (Throwable $error) {
            error_log('reader profile community topics unavailable (' . get_class($error) . ')');
        }
    }
    return ['items' => [], 'total' => 0, 'page' => 1];
}
