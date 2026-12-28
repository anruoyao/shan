<?php
declare(strict_types=1);

defined('IS_INDEX') || exit('Forbidden');

require_once dirname(__DIR__, 3) . '/wap/include/reader-ui.fun.php';
require_once dirname(__DIR__, 3) . '/include/book-description.fun.php';

/** Anonymous, read-only counterpart to the WAP public user profile. */
function sh_app_user_public_profile(): void
{
    // Do not retain activity that may be moderated or become non-public.
    header('Cache-Control: no-store');
    if (app_api_method() !== 'GET') {
        app_api_fail(405, '请使用 GET 请求');
    }

    $ucode = sh_app_public_profile_positive_int($_GET['ucode'] ?? null);
    if ($ucode === 0) {
        app_api_fail(400, '用户编号无效');
    }

    $pages = [];
    foreach (['works_page', 'posts_page', 'reviews_page', 'paragraphs_page'] as $key) {
        $pages[$key] = sh_app_public_profile_positive_int($_GET[$key] ?? 1);
        if ($pages[$key] === 0) {
            app_api_fail(400, '页码无效');
        }
    }

    // The legacy SQL wrapper consults session('dbname'); a public API request
    // should not start a PHP session just to read that optional setting.
    $_SESSION ??= [];
    try {
        $profile = sh_reader_profile_data('user', $ucode, '', $pages, 'sh_app_public_profile_read');
    } catch (Throwable $error) {
        error_log('app public profile unavailable (' . get_class($error) . ')');
        app_api_fail(503, '公开主页暂时不可用');
        return;
    }
    if (!$profile['found']) {
        app_api_fail(404, '没有找到该书友的公开主页');
    }
    app_api_ok(sh_app_public_profile_payload($profile));
}

/** Do not read stale account status or moderated activity from a replica. */
function sh_app_public_profile_read(string $sql): array
{
    global $dsql;
    $result = $dsql->query($sql, 'master', null, true);
    try {
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally {
        $result->free();
    }
}

/** Reject numeric coercion and integer overflow before the legacy SQL layer. */
function sh_app_public_profile_positive_int($value): int
{
    if (!is_int($value) && !is_string($value)) {
        return 0;
    }
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
}

/** Whitelist every public field, including nested lists; never serialize a database row. */
function sh_app_public_profile_payload(array $profile): array
{
    $badges = array_merge([$profile['group'] ?: '书友', $profile['title']], $profile['honors']);
    $author = ($profile['bio'] === '' && $profile['title'] === '') ? null : [
        'bio' => $profile['bio'],
        'title' => $profile['title'],
    ];

    return [
        'ucode' => (int) $profile['id'],
        'nickname' => $profile['name'],
        'avatar' => sh_app_public_profile_image($profile['avatar']),
        'badges' => array_values(array_unique(array_filter($badges, static fn (string $badge): bool => $badge !== ''))),
        'author' => $author,
        'works' => sh_app_public_profile_page($profile['books'], $profile['works_page'], 12, $profile['book_count'], static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'title' => sh_reader_text($row['title']),
                'cover' => sh_app_public_profile_image($row['ico']),
                'description' => sh_book_description_text($row['description']),
                'category' => sh_reader_text($row['category'] ?? ''),
                'words' => max(0, (int) $row['subscode']),
                'finished' => (int) $row['subtitle'] === 1,
            ];
        }),
        'posts' => sh_app_public_profile_page($profile['topics'], $profile['posts_page'], 10, $profile['topic_count'], static function (array $row): array {
            $images = [];
            foreach (array_slice($row['images'] ?? [], 0, 3) as $image) {
                $url = sh_club_image_url((string) ($image['path'] ?? ''));
                if ($url !== '') {
                    $images[] = $url;
                }
            }
            return [
                'id' => (int) $row['id'],
                // Club content is stored as literal text, not legacy HTML.
                'title' => (string) $row['title'],
                'text' => (string) $row['body'],
                'created_at' => (string) $row['created_at'],
                'is_pinned' => (int) ($row['is_pinned'] ?? 0) === 1,
                'is_featured' => (int) ($row['is_featured'] ?? 0) === 1,
                'images' => $images,
            ];
        }),
        'reviews' => sh_app_public_profile_page($profile['comments'], $profile['page'], 10, $profile['comment_count'], static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'book_id' => (int) $row['book_id'],
                'book_title' => sh_reader_text($row['title']),
                'text' => sh_public_review_text($row['comment']),
                'created_at' => (string) $row['create_time'],
            ];
        }),
        'paragraphs' => sh_app_public_profile_page($profile['paragraphs'], $profile['paragraph_page'], 10, $profile['paragraph_count'], static function (array $row): array {
            return [
                'chapter_id' => (int) $row['xid'],
                'paragraph' => (int) $row['idx'],
                'chapter_title' => sh_reader_text($row['xtitle']),
                'book_id' => (int) $row['book_id'],
                'book_title' => sh_reader_text($row['title']),
                'text' => sh_reader_text($row['comment']),
                'created_at' => (string) $row['update_time'],
            ];
        }),
    ];
}

function sh_app_public_profile_page(array $rows, int $page, int $size, int $total, callable $item): array
{
    return [
        'items' => array_map($item, array_values($rows)),
        'page' => $page,
        'pageSize' => $size,
        'total' => $total,
        'hasMore' => $total > $page * $size,
    ];
}

function sh_app_public_profile_image(?string $raw): string
{
    $url = trim((string) sh_reader_image($raw));
    if ($url === '' || preg_match('~[\x00-\x1f\x7f\\\\]~', $url)) {
        return '';
    }
    $parts = parse_url($url);
    if (!$parts || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    if (isset($parts['scheme'])) {
        return in_array(strtolower($parts['scheme']), ['https', 'http'], true) && !empty($parts['host']) ? $url : '';
    }
    return isset($parts['host']) ? '' : $url;
}
