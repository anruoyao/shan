<?php

// 分卷仅保存作者工作台元数据，不改写正文、发布状态或历史订阅。
function sh_author_volume_ready($dsql)
{
    $row = $dsql->query("select count(*) as total from information_schema.TABLES where TABLE_SCHEMA=database() and TABLE_NAME in ('ay_author_volume','ay_author_volume_chapter') and ENGINE='InnoDB'")->fetch_assoc();
    return (int) ($row['total'] ?? 0) === 2;
}

function sh_author_volume_title($value)
{
    if (!is_string($value) || !preg_match('//u', $value)) {
        throw new InvalidArgumentException('请输入有效卷名。');
    }
    $value = trim($value);
    if ($value === '' || mb_strlen($value, 'UTF-8') > 80) {
        throw new InvalidArgumentException('卷名须为 1 至 80 个字符。');
    }
    return $value;
}

function sh_author_volume_ids($value)
{
    if (!is_string($value) || !preg_match('/\A[0-9]+(?:,[0-9]+)*\z/D', $value)) {
        throw new InvalidArgumentException('请选择需要移动的章节。');
    }
    $ids = array_unique(array_map('author_object_id', explode(',', $value)));
    if (in_array(0, $ids, true) || count($ids) > 500) {
        throw new InvalidArgumentException('每次可移动 1 至 500 个有效章节。');
    }
    return $ids;
}

function sh_author_volume_post($dsql, $book)
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['volume_action'])) return;
    require_once __DIR__ . '/site-notice.fun.php';
    author_require_csrf();
    $uid = author_object_id(session('pboot_ucode'));
    $bookId = (int) $book['id'];
    $back = author_book_url('yc_chapter', $bookId);
    if (!sh_author_volume_ready($dsql)) {
        http_response_code(503);
        sh_site_notice_error('分卷功能尚未完成数据库升级。', $back, 3);
        return;
    }
    try {
        // 独立连接使分卷事务不受框架请求级事务影响。
        require_once ROOT_PATH . '/pay/epay/orders.php';
        $db = epay_db();
        epay_sql($db, 'START TRANSACTION');
        $owner = epay_sql($db, "select id from ay_content where id=$bookId and uid=$uid limit 1")->fetch_assoc();
        if (!$uid || !$owner) throw new InvalidArgumentException('作品不存在或无权访问。');
        // 同一本书的所有分卷操作串行执行。
        epay_sql($db, "insert ignore into ay_author_volume (book_id,volume_id,title,sort_order) values ($bookId,0,'',0)");
        epay_sql($db, "select volume_id from ay_author_volume where book_id=$bookId and volume_id=0 for update");
        $action = $_POST['volume_action'];
        $volumeId = author_object_id($_POST['volume_id'] ?? '');
        if ($action === 'create') {
            $title = author_sql_text(sh_author_volume_title($_POST['volume_title'] ?? null));
            $next = epay_sql($db, "select max(volume_id) as last_id from ay_author_volume where book_id=$bookId")->fetch_assoc();
            $volumeId = (int) $next['last_id'] + 1;
            epay_sql($db, "insert into ay_author_volume (book_id,volume_id,title,sort_order) values ($bookId,$volumeId,$title,$volumeId)");
        } elseif ($action === 'assign') {
            if ($volumeId && !epay_sql($db, "select volume_id from ay_author_volume where book_id=$bookId and volume_id=$volumeId")->fetch_assoc()) {
                throw new InvalidArgumentException('目标分卷不存在。');
            }
            $ids = sh_author_volume_ids($_POST['volume_chapters'] ?? null);
            $sqlIds = implode(',', $ids);
            $chapters = epay_sql($db, "select xid from ay_article where id=$bookId and xid in ($sqlIds)");
            if ($chapters->num_rows !== count($ids)) throw new InvalidArgumentException('章节不存在或不属于本书。');
            foreach ($ids as $xid) {
                epay_sql($db, "insert into ay_author_volume_chapter (book_id,xid,volume_id) values ($bookId,$xid,$volumeId) on duplicate key update volume_id=values(volume_id)");
            }
        } elseif ($action === 'save' || $action === 'delete') {
            if (!$volumeId || !epay_sql($db, "select volume_id from ay_author_volume where book_id=$bookId and volume_id=$volumeId")->fetch_assoc()) {
                throw new InvalidArgumentException('分卷不存在。');
            }
            if ($action === 'delete') {
                epay_sql($db, "update ay_author_volume_chapter set volume_id=0 where book_id=$bookId and volume_id=$volumeId");
                epay_sql($db, "delete from ay_author_volume where book_id=$bookId and volume_id=$volumeId");
            } else {
                $title = author_sql_text(sh_author_volume_title($_POST['volume_title'] ?? null));
                $order = $_POST['volume_order'] ?? '';
                if (!is_string($order) || !ctype_digit($order) || strlen($order) > 6) throw new InvalidArgumentException('排序须为 0 至 999999。');
                $order = (int) $order;
                epay_sql($db, "update ay_author_volume set title=$title,sort_order=$order where book_id=$bookId and volume_id=$volumeId");
            }
        } else {
            throw new InvalidArgumentException('不支持的分卷操作。');
        }
        epay_sql($db, 'COMMIT');
    } catch (Throwable $exception) {
        if (isset($db)) $db->rollback();
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : '分卷保存失败，请稍后重试。';
        sh_site_notice_error($message, $back, 3);
        return;
    }
    sh_site_notice_success('分卷已保存。', $back, 1);
}

function sh_author_volume_data($dsql, $book)
{
    $bookId = (int) $book['id'];
    $volumes = $dsql->all("select volume_id,title,sort_order from ay_author_volume where book_id=$bookId and volume_id>0 order by sort_order,volume_id", 1);
    $assignments = array();
    foreach ((array) $dsql->all("select m.xid,m.volume_id from ay_author_volume_chapter m inner join ay_article a on a.xid=m.xid and a.id=m.book_id where m.book_id=$bookId", 1) as $row) {
        $assignments[(int) $row['xid']] = (int) $row['volume_id'];
    }
    $labels = array(0 => '未分卷');
    foreach ((array) $volumes as $row) $labels[(int) $row['volume_id']] = $row['title'];
    $billing = array();
    $position = 0;
    $free = max(0, (int) ($GLOBALS['free_chapter'] ?? 0));
    $price = max(0, (int) ($GLOBALS['chapter_jb'] ?? 0));
    $gid = (int) ($book['gid'] ?? 0);
    $coins = (int) ($book['jinbi'] ?? 0);
    $points = (int) ($book['jifen'] ?? 0);
    $vip = explode('-', (string) ($GLOBALS['vip_all'] ?? ''));
    if (!empty($vip[0])) {
        $gid = (int) $vip[0];
        if (isset($vip[1]) && is_numeric($vip[1])) $coins = (int) $vip[1];
        if (isset($vip[2]) && is_numeric($vip[2])) $points = (int) $vip[2];
    }
    foreach ((array) $dsql->all("select xid,status from ay_article where id=$bookId order by xid", 1) as $row) {
        $xid = (int) $row['xid'];
        if ((int) $row['status'] !== 1) {
            $billing[$xid] = '未发布';
            continue;
        }
        $position++;
        if ($position <= $free || !$gid) {
            $billing[$xid] = '免费';
        } elseif ($points > 0 || !$price || !$coins) {
            $billing[$xid] = '沿用作品权限';
        } else {
            $billing[$xid] = '付费 · ' . $price . ' 金币';
        }
    }
    return array('volumes' => (array) $volumes, 'assignments' => $assignments, 'labels' => $labels, 'billing' => $billing);
}
