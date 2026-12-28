<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/author-notice.fun.php';

const SH_INBOX_CATEGORIES = [
    'all' => '全部', 'editor' => '编辑来信', 'royalty' => '稿费', 'reader' => '读者互动', 'news' => '公告',
];
// Category, label and workbench icon. The same allowlist drives both list and read scopes.
const SH_INBOX_KINDS = [
    'custom' => ['editor','编辑来信','edit'], 'contract_start' => ['editor','签约邀请','edit'],
    'contract_approve' => ['editor','签约通过','edit'], 'contract_reject' => ['editor','签约未通过','edit'],
    'contract_cancel' => ['editor','签约取消','edit'], 'placement' => ['editor','推荐位变更','star'],
    'royalty' => ['royalty','稿费结算单','wallet'],
    'monthly' => ['reader','月票','star'], 'recommend' => ['reader','推荐票','thumbup'],
    'urge' => ['reader','催更','clock'], 'tip' => ['reader','打赏','heart'],
    'review' => ['reader','书评','comment'], 'paragraph' => ['reader','段评','comment'],
];

function sh_inbox_escape(string $value): string
{
    // Member templates undergo a second CMS tag substitution after PHP rendering.
    return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
        '{'=>'&#123;', '}'=>'&#125;', '['=>'&#91;', ']'=>'&#93;',
    ]);
}

function sh_inbox_url(string $tab = 'all', bool $unread = false, int $before = 0, int $after = 0): string
{
    $url = pbcode('member','tg');
    $query = http_build_query(array_filter(['tab'=>$tab, 'unread'=>(int)$unread, 'before'=>$before, 'after'=>$after]));
    return $url . (str_contains($url, '?') ? '&' : '?') . $query;
}

/** Resolve the current unread count without exposing PHP array-index syntax to the template compiler. */
function sh_inbox_pending_count(array $counts, string $tab): int
{
    return (int) ($counts[$tab] ?? 0);
}

function sh_inbox_empty_description(string $tab): string
{
    return match ($tab) {
        'editor' => '签约回复、推荐位变更和编辑发来的站内信会出现在这里。',
        'reader' => '读者投票、打赏、催更或发表评论时，会在这里提醒你。',
        'royalty' => '收到正式稿费结算单后，会在这里提醒你。',
        default => '收到编辑来信、结算单或读者互动后，会在这里提醒你。',
    };
}

function sh_inbox_badge(object $db, int $uid): string
{
    global $authorInbox;
    if ($uid <= 4) return '';
    static $counts = [];
    try {
        // The navigation never needs to count beyond 99+.
        $count = $authorInbox['counts']['all'] ?? ($counts[$uid] ??= (int)sh_author_notice_rows($db,
            "SELECT COUNT(*) AS total FROM (SELECT 1 FROM ay_author_notice
             WHERE author_uid=$uid AND read_at IS NULL LIMIT 100) n")[0]['total']);
    } catch (Throwable) {
        return ''; // Don't disrupt other workbench pages during a rolling migration.
    }
    return $count ? '<span class="aw-inbox-count" aria-label="'.$count.' 条未读">'.($count > 99 ? '99+' : $count).'</span>' : '';
}

function sh_inbox_scope(int $uid, string $tab): string
{
    $scope = "n.author_uid=$uid";
    if ($tab === 'all') return $scope;
    $kinds = array_keys(array_filter(SH_INBOX_KINDS, static fn($entry) => $entry[0] === $tab));
    if (!$kinds) throw new InvalidArgumentException('无效的消息分类。');
    return $scope . " AND n.kind IN ('" . implode("','", $kinds) . "')";
}

/** Only link to an owned work. A transfer cannot redirect the original recipient into a new owner's data. */
function sh_inbox_target(array $row): ?array
{
    $id = (int)$row['owned'];
    if (!$id) return null;
    return match ($row['kind']) {
        'custom' => ['打开作品管理', author_book_url('yc_chapter', $id)],
        'contract_start' => ['查看邀请', '?p=/member/sign&book_id='.$id.'#contract-preview'],
        'contract_approve','contract_reject','contract_cancel' => ['我的合同', pbcode('member','contracts')],
        'royalty' => ['查看结算单', author_book_url('yc_gf', $id)],
        'review','paragraph' => ['查看评论', author_book_url('yc_comments', $id).'&type='.($row['kind']==='review' ? 'book' : 'paragraph')],
        'placement','monthly','recommend','urge','tip' => ['作品数据', author_book_url('yc_info', $id)],
        default => null,
    };
}

function sh_inbox_data(object $db, int $uid, string $tab, bool $unread, int $before = 0, int $after = 0): array
{
    $counts = array_fill_keys(array_keys(SH_INBOX_CATEGORIES), 0);
    $through = 0;
    foreach (sh_author_notice_rows($db, "SELECT kind,COUNT(*) AS total,MAX(id) AS latest FROM ay_author_notice
        WHERE author_uid=$uid AND read_at IS NULL GROUP BY kind") as $summary) {
        $group = SH_INBOX_KINDS[$summary['kind']][0] ?? 'editor';
        $counts['all'] += (int)$summary['total'];
        $counts[$group] += (int)$summary['total'];
        if ($tab === 'all' || $tab === $group) $through = max($through, (int)$summary['latest']);
    }
    $items = [];
    $older = $newer = 0;
    if ($tab !== 'news') {
        $where = sh_inbox_scope($uid, $tab) . ($unread ? ' AND n.read_at IS NULL' : '');
        if ($before) $where .= " AND n.id<$before";
        if ($after) $where .= " AND n.id>$after";
        $order = $after ? 'ASC' : 'DESC';
        $items = sh_author_notice_rows($db, "SELECT n.id,n.kind,n.created_at,n.read_at,b.id AS owned,
            BINARY n.book_title AS book_title,BINARY n.sender_name AS sender_name,BINARY n.body AS body
            FROM ay_author_notice n LEFT JOIN ay_content b ON b.id=n.book_id AND b.uid=n.author_uid AND b.mcode=18
            WHERE $where ORDER BY n.id $order LIMIT 16");
        $more = count($items) > 15;
        if ($more) array_pop($items);
        if ($after) $items = array_reverse($items);
        if ($items) {
            if ($after || $more) $older = (int)end($items)['id'];
            if ($before || ($after && $more)) $newer = (int)$items[0]['id'];
        }
    }
    return compact('counts','through','items','older','newer');
}

/** All read-state changes are POST-only and restricted by both current user and current category. */
function sh_inbox_mark(object $db, int $uid, string $tab, array $input): ?string
{
    author_require_csrf();
    $action = $input['notice_action'] ?? '';
    $id = author_object_id($input['notice_id'] ?? null);
    if (!$id || !in_array($action, ['read','read_all','open'], true)) throw new InvalidArgumentException('无效的已读请求。');
    $scope = sh_inbox_scope($uid, $tab);
    // Never consume a notification that arrived after the author opened this page.
    $scope .= $action === 'read_all' ? " AND n.id<=$id" : " AND n.id=$id";
    $target = null;
    if ($action === 'open') {
        $row = sh_author_notice_rows($db, "SELECT n.kind, n.event_key, b.id AS owned FROM ay_author_notice n
            JOIN ay_content b ON b.id=n.book_id AND b.uid=n.author_uid AND b.mcode=18 WHERE $scope LIMIT 1")[0] ?? null;
        if ($row) {
            $target = sh_inbox_target($row)[1] ?? null;
            if ($target && preg_match('/^(review|paragraph):([1-9][0-9]*)$/D', $row['event_key'], $source)
                && $row['kind'] === $source[1]) {
                $target .= '&focus='.$source[2].'#comment-'.$source[2];
            }
        }
    }
    $sql = "UPDATE ay_author_notice n SET read_at=UTC_TIMESTAMP()+INTERVAL 8 HOUR WHERE $scope AND n.read_at IS NULL";
    if ($db instanceof PDO) $db->exec($sql);
    else $db->amd($sql, null, true);
    return $target;
}

function sh_inbox_page(object $db, int $uid): array
{
    $tab = $_GET['tab'] ?? 'all';
    if (!is_string($tab) || !isset(SH_INBOX_CATEGORIES[$tab])) $tab = 'all';
    $unread = $tab !== 'news' && ($_GET['unread'] ?? '') === '1';
    $before = author_object_id($_GET['before'] ?? null);
    $after = $before ? 0 : author_object_id($_GET['after'] ?? null);
    $options = compact('tab','unread','before','after');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $target = sh_inbox_mark($db, $uid, $tab, $_POST);
            $all = $_POST['notice_action'] === 'read_all';
            $url = sh_inbox_url($tab, $unread && !$all, $all ? 0 : $before, $all ? 0 : $after);
            if (!$all && !$unread) $url .= '#notice-'.(int)$_POST['notice_id'];
            header('Location: '.($target ?? $url), true, 303);
            exit;
        }
        return $options + sh_inbox_data($db, $uid, $tab, $unread, $before, $after);
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        exit($e->getMessage());
    } catch (Throwable $e) {
        error_log('Inbox unavailable: '.get_class($e));
        return $options + ['unavailable'=>true, 'counts'=>[], 'items'=>[], 'through'=>0, 'older'=>0, 'newer'=>0];
    }
}
