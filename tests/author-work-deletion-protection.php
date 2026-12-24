<?php
// 隔离模拟作者删除与合同状态的 master/slave 边界，不向真实用户数据发起删除请求。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL);

$__authorWorkSession = array(
    'pboot_ucode' => 1,
    'author_csrf_token' => array('uid' => 1, 'token' => 'author-work-test-token')
);

function is_mobile()
{
    return false;
}

function session($key, $value = null)
{
    global $__authorWorkSession;
    if (func_num_args() > 1) {
        $__authorWorkSession[$key] = $value;
    }
    return $__authorWorkSession[$key] ?? null;
}

function author_work_test_check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class AuthorWorkProtectionFixtureResult
{
    public $num_rows;
    private $rows;
    private $index = 0;

    public function __construct($rows)
    {
        $this->rows = array_values($rows);
        $this->num_rows = count($this->rows);
    }

    public function fetch_assoc()
    {
        return $this->index < count($this->rows) ? $this->rows[$this->index++] : null;
    }

    public function free()
    {
    }
}

class AuthorWorkProtectionFixtureDb
{
    public $members = array();
    public $works = array();
    public $contracts = array();
    public $queryLog = array();
    public $deleteLog = array();
    public $injectWorkAfterContentSelect = null;
    public $failContractQuery = false;
    private $injected = false;

    public function query($sql)
    {
        $this->queryLog[] = $sql;
        if (preg_match('/^\s*select\s+ucode,sign\s+from\s+ay_member\s+where\s+ucode=(\d+)/i', $sql, $match)) {
            $row = $this->members[(int) $match[1]] ?? array();
            return new AuthorWorkProtectionFixtureResult($row ? array($row) : array());
        }
        if (preg_match('/^\s*select\s+id,title,mcode,scode,status,subtitle,tags,author,left\(content,200\) as content_preview,length\(content\) as content_bytes,sha2\(content,256\) as content_sha256,left\(description,200\) as description_preview,length\(description\) as description_bytes,sha2\(description,256\) as description_sha256\s+from\s+ay_content\s+where\s+(.+?)(?:\s+for\s+update)?\s*$/i', $sql, $match)) {
            $where = $match[1];
            $uid = 0;
            $id = null;
            if (preg_match('/uid=(\d+)/i', $where, $uidMatch)) {
                $uid = (int) $uidMatch[1];
            }
            if (preg_match('/\bid=(\d+)/i', $where, $idMatch)) {
                $id = (int) $idMatch[1];
            }
            $rows = array();
            foreach ($this->works as $workId => $work) {
                if ((int) ($work['uid'] ?? 0) !== $uid || ($id !== null && (int) $workId !== $id)) {
                    continue;
                }
                $rows[] = array(
                    'id' => (int) $workId,
                    'title' => (string) ($work['title'] ?? ('work-' . $workId)),
                    'mcode' => (int) ($work['mcode'] ?? 0),
                    'scode' => (int) ($work['scode'] ?? 1),
                    'status' => (int) ($work['status'] ?? 2),
                    'subtitle' => (string) ($work['subtitle'] ?? ''),
                    'tags' => (string) ($work['tags'] ?? ''),
                    'author' => (string) ($work['author'] ?? ''),
                    'content_preview' => substr((string) ($work['content'] ?? ''), 0, 200),
                    'content_bytes' => strlen((string) ($work['content'] ?? '')),
                    'content_sha256' => hash('sha256', (string) ($work['content'] ?? '')),
                    'description_preview' => substr((string) ($work['description'] ?? ''), 0, 200),
                    'description_bytes' => strlen((string) ($work['description'] ?? '')),
                    'description_sha256' => hash('sha256', (string) ($work['description'] ?? ''))
                );
            }
            if ($this->injectWorkAfterContentSelect !== null && !$this->injected) {
                $newId = (int) $this->injectWorkAfterContentSelect;
                $this->works[$newId] = array('uid' => $uid);
                $this->injected = true;
            }
            return new AuthorWorkProtectionFixtureResult($rows);
        }
        if (preg_match('/^\s*select\s+book_id,status\s+from\s+ay_book_contract\s+where\s+book_id\s+in\s*\(([^)]+)\)/i', $sql, $match)) {
            if ($this->failContractQuery) return false;
            $ids = array_map('intval', explode(',', $match[1]));
            $rows = array();
            foreach ($this->contracts as $contract) {
                if (in_array((int) $contract['book_id'], $ids, true)) {
                    $rows[] = array('id' => (int) $contract['id'], 'book_id' => (int) $contract['book_id'], 'status' => (string) $contract['status']);
                }
            }
            usort($rows, static function ($left, $right) {
                $bookCompare = $left['book_id'] <=> $right['book_id'];
                return $bookCompare !== 0 ? $bookCompare : $right['id'] <=> $left['id'];
            });
            return new AuthorWorkProtectionFixtureResult($rows);
        }
        if (preg_match('/^\s*select\s+a\.id,a\.xid,a\.xtitle(?:,.*?)?\s+from\s+ay_article\s+/i', $sql)) {
            return new AuthorWorkProtectionFixtureResult(array());
        }
        if (stripos($sql, 'select 1 from information_schema.TABLES') === 0) {
            return new AuthorWorkProtectionFixtureResult(array(array('1' => 1)));
        }
        if (preg_match('/^\s*show\s+tables\s+like\s+\'(ay_article)\'/i', $sql, $match)) {
            return new AuthorWorkProtectionFixtureResult(array(array($match[1] => $match[1])));
        }
        if (in_array($sql, array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), true)) return true;
        throw new RuntimeException('Unexpected fixture query: ' . $sql);
    }

    public function one($sql, $mode = 1)
    {
        // 让测试能发现生产关键路径误用 slave 读取：这些数据故意不提供。
        $this->queryLog[] = 'SLAVE:' . $sql;
        return array();
    }

    public function amd($sql)
    {
        $this->queryLog[] = 'WRITE:' . $sql;
        if (preg_match('/delete\s+from\s+ay_content\s+where\s+uid=(\d+)\s+and\s+id\s+in\s*\(([^)]+)\)/i', $sql, $match)) {
            $uid = (int) $match[1];
            $ids = array_map('intval', explode(',', $match[2]));
            $deleted = 0;
            foreach ($ids as $id) {
                if (isset($this->works[$id]) && (int) $this->works[$id]['uid'] === $uid) {
                    unset($this->works[$id]);
                    $deleted++;
                }
            }
            $this->deleteLog[] = $sql;
            return $deleted;
        }
        if (stripos($sql, 'delete a from ay_article') === 0) {
            $this->deleteLog[] = $sql;
        }
        return 1;
    }
}

require dirname(__DIR__) . '/include/member/include/member.fun.php';

$db = new AuthorWorkProtectionFixtureDb();
$db->members = array(
    1 => array('ucode' => 1, 'sign' => '3'),
    2 => array('ucode' => 2, 'sign' => '1'),
    3 => array('ucode' => 3, 'sign' => '1')
);
$db->works = array(
    101 => array('uid' => 1),
    102 => array('uid' => 1),
    103 => array('uid' => 1),
    104 => array('uid' => 1),
    105 => array('uid' => 1),
    106 => array('uid' => 1),
    201 => array('uid' => 2),
    202 => array('uid' => 2),
    301 => array('uid' => 3)
);
$db->contracts = array(
    array('id' => 1, 'book_id' => 102, 'status' => 'rejected'),
    array('id' => 2, 'book_id' => 103, 'status' => 'pending_author'),
    array('id' => 3, 'book_id' => 104, 'status' => 'signed'),
    array('id' => 4, 'book_id' => 104, 'status' => 'rejected'),
    array('id' => 5, 'book_id' => 105, 'status' => 'cancelled'),
    array('id' => 6, 'book_id' => 106, 'status' => 'rejected'),
    array('id' => 7, 'book_id' => 301, 'status' => 'signed')
);
$dsql = $db;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['author_csrf_token'] = 'author-work-test-token';

try {
    $states = author_work_contract_states(1, array(101, 102, 103, 104, 105), '3');
    author_work_test_check($states[101] === 'legacy_signed', '字符串 sign=3 应保护无合同旧作品');
    author_work_test_check($states[102] === 'rejected', '明确 rejected 作品应保持可删除');
    author_work_test_check($states[103] === 'pending_author', 'pending_author 作品应保护');
    author_work_test_check($states[104] === 'rejected_historical', '历史 signed 不能被后续 rejected 解锁');
    author_work_test_check($states[105] === 'cancelled', 'cancelled 作品应保护');
    author_work_test_check(author_work_contract_protected($states[104]), '历史签约状态应进入保护判断');

    $db->queryLog = array();
    $db->deleteLog = array();
    $deletedRejected = memberdel('DEL_yc', 102);
    author_work_test_check($deletedRejected === 1 && !isset($db->works[102]), 'rejected 单本应保留原有删除行为');
    author_work_test_check(count($db->deleteLog) === 2, 'rejected 单本应先删文章再删作品');
    author_work_test_check(count(array_filter($db->queryLog, static function ($sql) {
        return strpos($sql, 'SLAVE:') === 0;
    })) === 0, '删除保护关键读取不得走 slave');

    $db->deleteLog = array();
    $pendingDelete = memberdel('DEL_yc', 103);
    author_work_test_check($pendingDelete === false && isset($db->works[103]), 'pending_author 单本必须拒绝删除');
    author_work_test_check(count($db->deleteLog) === 0, '拒绝 pending 删除前不得产生任何删除副作用');
    author_work_test_check(memberdel('DEL_yc', 104) === false && http_response_code() === 409, '已有历史签约的作品也必须拒绝直接删除');
    author_work_test_check(memberdel('DEL_yc', 201) === false && isset($db->works[201]), '不能删除其他作者的作品');

    $db->deleteLog = array();
    $bulkDelete = memberdel('DEL_all_yc');
    author_work_test_check($bulkDelete === false, '混合账户清空必须原子拒绝');
    author_work_test_check(count($db->deleteLog) === 0, '混合账户清空拒绝时不得静默删除未签约作品');
    author_work_test_check(isset($db->works[101]) && isset($db->works[104]) && isset($db->works[105]) && isset($db->works[106]), '受保护与未签约作品都必须保留');

    session('pboot_ucode', 3);
    session('author_csrf_token', array('uid' => 3, 'token' => 'author-work-test-token'));
    author_work_test_check(memberdel('DEL_yc', 301) === false && isset($db->works[301]), '普通作者账号中的已签约作品也必须保护');

    session('pboot_ucode', 2);
    session('author_csrf_token', array('uid' => 2, 'token' => 'author-work-test-token'));
    $db->failContractQuery = true;
    author_work_test_check(memberdel('DEL_yc', 201) === false && isset($db->works[201]), '合同读取异常不得当作未签约放行');
    $db->failContractQuery = false;
    $_POST['author_csrf_token'] = 'bad-token';
    author_work_test_check(memberdel('DEL_yc', 201) === false && http_response_code() === 403, '仍需 CSRF 校验');
    $_POST['author_csrf_token'] = 'author-work-test-token';

    $db->injectWorkAfterContentSelect = 203;
    $deletedUnsigned = memberdel('DEL_all_yc');
    author_work_test_check($deletedUnsigned === 2, '全未签约账户应保留原清空行为');
    author_work_test_check(!isset($db->works[201]) && !isset($db->works[202]), '全未签约账户的已选作品应删除');
    author_work_test_check(isset($db->works[203]), '并发新增作品不得进入已核验 ID 的删除范围');
    $contentDelete = end($db->deleteLog);
    author_work_test_check(strpos($contentDelete, 'id in (201,202)') !== false, '最终 DELETE 必须冻结为已核验 ID 集合');

    echo "PASS author contract state matrix, historical protection, atomic bulk guard, master reads, and frozen delete IDs\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL ' . $exception->getMessage() . "\n");
    exit(1);
}
