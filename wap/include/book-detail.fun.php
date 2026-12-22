<?php
// 小说详情页展示数据，仅查询现有作品及作者公开资料。
function sh_wap_book_detail_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function sh_wap_book_detail_text($value)
{
    $value = preg_replace('/<br\s*\/?\s*>|<\/(?:p|div)>/i', "\n", (string) $value);
    return trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8'));
}

function sh_wap_book_detail_defaults()
{
    return array('chapters' => 0, 'author_count' => 0, 'author_books' => array(), 'author_bio' => '', 'author_title' => '', 'editor' => null, 'team' => null, 'characters' => array(), 'discussions' => array(), 'discussion_count' => 0, 'discussion_url' => '');
}

function sh_wap_book_detail_data($book_id, $owner_id, $author)
{
    global $dsql;
    $data = sh_wap_book_detail_defaults();
    $book_id = max(0, intval($book_id));
    $owner_id = max(0, intval($owner_id));
    if (!$book_id) return $data;
    require_once dirname(__DIR__, 2) . '/include/book-characters.fun.php';
    $data['characters'] = sh_book_characters_public($dsql, $book_id);
    require_once __DIR__ . '/reader-ui.fun.php';
    $directory = sh_reader_directory();
    $row = $dsql->one("select ucode from ay_content where status=1 and id=$book_id limit 1", 1);
    if (!$row) return $data;
    $editor_id = max(0, intval($row['ucode'] ?? 0));
    $editor = $directory['editors'][$editor_id] ?? array();
    $public_name = sh_reader_text($editor['name'] ?? '');
    if ($public_name !== '') {
        $data['editor'] = array('id' => $editor_id, 'name' => $public_name, 'has_profile' => true);
    }
    $team_id = max(0, intval($editor['team'] ?? 0));
    $team = $directory['teams'][$team_id] ?? array();
    if (trim((string) ($team['name'] ?? '')) !== '') $data['team'] = array('id' => $team_id, 'name' => sh_reader_text($team['name']));

    $row = $dsql->one("select count(*) as total from ay_article where status=1 and id=$book_id", 1);
    $data['chapters'] = intval($row['total'] ?? 0);
    if (trim((string) $author) !== '') {
        $author_where = "status=1 and author=(select author from ay_content where id=$book_id limit 1)";
        $row = $dsql->one("select count(*) as total from ay_content where $author_where", 1);
        $data['author_count'] = intval($row['total'] ?? 0);
        $data['author_books'] = (array) $dsql->all("select id,title,ico from ay_content where $author_where order by update_time desc,id desc limit 2", 1);
    }
    if ($owner_id) {
        // 兼容尚未增加作者简介字段的旧库，不读取账号、证件等私有信息。
        $fields = array('nickname');
        $columns = $dsql->all("show columns from ay_member where Field in ('author_bio','author_title')", 1);
        foreach ((array) $columns as $column) {
            if (in_array($column['Field'], array('author_bio', 'author_title'), true)) $fields[] = $column['Field'];
        }
        $row = $dsql->one('select ' . implode(',', $fields) . " from ay_member where ucode=$owner_id limit 1", 1);
        if ($row && sh_wap_book_detail_text($row['nickname'] ?? '') === trim((string) $author)) {
            $data['author_bio'] = sh_wap_book_detail_text($row['author_bio'] ?? '');
            $data['author_title'] = sh_wap_book_detail_text($row['author_title'] ?? '');
        }
    }
    require_once dirname(__DIR__, 2) . '/include/club.fun.php';
    try {
        if (sh_club_mode() === 'public') {
            $club = sh_club_model();
            if ($club->ready()) {
                $discussion_page = $club->topics('discussion', null, $book_id);
                $data['discussions'] = array_slice($discussion_page['items'], 0, 5);
                $data['discussion_count'] = $club->publicBookTopicCount($book_id, 'discussion');
                $data['discussion_url'] = '/club/book/' . $book_id . '/?type=discussion';
            }
        }
    } catch (Throwable $error) {
        error_log('book detail community discussions unavailable (' . get_class($error) . ')');
    }
    return $data;
}

function sh_wap_book_detail_icon($name)
{
    $paths = array(
        'honor' => '<path fill="#f9d879" stroke="#bd913b" d="m16 2 11 5v13l-11 9L5 20V7z"/><path fill="#fff3c3" stroke="#bd913b" d="m16 6 7 3v9l-7 6-7-6V9z"/><path fill="#d6ac47" d="m16 10 1.6 3.2 3.5.5-2.6 2.5.6 3.5-3.1-1.6-3.1 1.6.6-3.5-2.6-2.5 3.5-.5z"/>',
        'ticket' => '<path fill="#fff0a8" d="M8 5h16v8a3 3 0 0 0 0 6v8H8v-8a3 3 0 0 0 0-6z"/><path d="M8 5h16v8a3 3 0 0 0 0 6v8H8v-8a3 3 0 0 0 0-6zM12 10h8M12 22h8M16 13v6"/>',
        'reward' => '<path fill="#ffe48b" d="m5 15 5 3 6-8 6 8 5-3-3 11H8z"/><path d="m5 15 5 3 6-8 6 8 5-3-3 11H8zM16 3v3M6 7l2 2M26 7l-2 2"/>',
        'recommend' => '<path fill="#fff0a8" d="m10 22-1 7 7-3 7 3-1-7"/><path d="m10 22-1 7 7-3 7 3-1-7"/><circle cx="16" cy="13" r="10" fill="#fff0a8"/><circle cx="16" cy="13" r="10"/><path fill="#eac24f" stroke="none" d="m16 6 2 4 4.5.6-3.3 3.2.8 4.5-4-2.1-4 2.1.8-4.5-3.3-3.2L14 10z"/>',
        'urge' => '<circle cx="16" cy="18" r="10" fill="#ffe48b"/><path d="M13 3h6M16 3v5M23 7l2 2"/><circle cx="16" cy="18" r="10"/><path d="M16 12v6h4"/>',
        'avatar' => '<circle cx="16" cy="16" r="16" fill="#eeeef7"/><path fill="#959dc3" d="M3 28c1-7 7-8 13-8s12 1 13 8a16 16 0 0 1-26 0"/><ellipse cx="16" cy="13" rx="6" ry="8" fill="#fff"/><path fill="#7e88b1" d="M10 13c-4-12 17-13 12 1l-2-6c-3 4-7-1-9 0z"/>',
        'crown' => '<path fill="currentColor" d="m3 8 7 4 6-8 6 8 7-4-5 18H8z"/><circle cx="3" cy="7" r="2" fill="currentColor"/><circle cx="16" cy="3" r="2" fill="currentColor"/><circle cx="29" cy="7" r="2" fill="currentColor"/>',
        'packet' => '<rect x="6" y="3" width="20" height="26" rx="4" fill="#ed746a"/><path d="M7 9q9 12 18 0" stroke="#ffe8b4"/><circle cx="16" cy="17" r="4" fill="#ffe8b4" stroke="none"/>'
    );
    if (!isset($paths[$name])) return '';
    return '<svg class="book-detail-icon book-detail-icon--' . $name . '" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}
