<?php
// Per-book contract state regression. This is a pure fixture and never opens a database connection.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/include/book-contract-state.fun.php';

function book_contract_state_check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class BookContractStateResult
{
    private $rows;
    private $index = 0;

    public function __construct($rows)
    {
        $this->rows = array_values($rows);
    }

    public function fetch_assoc()
    {
        return $this->index < count($this->rows) ? $this->rows[$this->index++] : null;
    }

    public function free()
    {
    }
}

class BookContractStateDb
{
    public $tableExists = true;
    public $tableProbeFails = false;
    public $contractQueryFails = false;
    public $members = array();
    public $contracts = array();

    public $queries = array();

    public function query($sql, $connection = 'master', $dbname = null, $throwOnError = false)
    {
        $this->queries[] = array('sql' => $sql, 'connection' => $connection, 'throw' => $throwOnError);
        if (stripos($sql, 'select 1 from information_schema.TABLES') === 0) {
            if ($this->tableProbeFails) {
                return false;
            }
            return new BookContractStateResult($this->tableExists ? array(array('ay_book_contract' => 'ay_book_contract')) : array());
        }
        if (preg_match('/select sign from ay_member/i', $sql)) {
            return new BookContractStateResult($this->members ? array(reset($this->members)) : array());
        }
        if (preg_match('/select status from ay_book_contract where book_id=(\d+)/i', $sql, $match)) {
            if ($this->contractQueryFails) {
                return false;
            }
            $bookId = (int) $match[1];
            $rows = array_filter($this->contracts, static function ($contract) use ($bookId) {
                return (int) ($contract['book_id'] ?? 0) === $bookId;
            });
            usort($rows, static function ($left, $right) {
                return (int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0);
            });
            return new BookContractStateResult($rows ? array(array('status' => $rows[0]['status'])) : array());
        }
        throw new RuntimeException('Unexpected fixture query: ' . $sql);
    }

    public function one($sql, $mode = 1)
    {
        if (preg_match('/select sign from ay_member/i', $sql)) {
            return $this->members ? reset($this->members) : array();
        }
        throw new RuntimeException('Unexpected fixture slave query: ' . $sql);
    }
}

function book_contract_state_db($contracts, $sign = 2)
{
    $db = new BookContractStateDb();
    $db->members = array(array('sign' => $sign));
    $db->contracts = $contracts;
    return $db;
}

$signed = book_contract_state_db(array(array('id' => 1, 'book_id' => 10, 'status' => 'signed')));
book_contract_state_check(sh_book_contract_is_signed($signed, 10, 2), '签约作品不应依赖作者 sign=3');

$cancelled = book_contract_state_db(array(
    array('id' => 1, 'book_id' => 10, 'status' => 'signed'),
    array('id' => 2, 'book_id' => 10, 'status' => 'cancelled')
));
book_contract_state_check(!sh_book_contract_is_signed($cancelled, 10, 2), '最新 cancelled 必须覆盖历史 signed');

$rejected = book_contract_state_db(array(
    array('id' => 1, 'book_id' => 10, 'status' => 'signed'),
    array('id' => 2, 'book_id' => 10, 'status' => 'rejected')
));
book_contract_state_check(!sh_book_contract_is_signed($rejected, 10, 2), '最新 rejected 必须覆盖历史 signed');

$legacy = book_contract_state_db(array(), 3);
book_contract_state_check(sh_book_contract_is_signed($legacy, 10, 3), '无单书合同的旧签约作者应保留兼容行为');
book_contract_state_check(!sh_book_contract_is_signed($legacy, 11, 2), '无合同普通作者不应免审');

$missingTable = book_contract_state_db(array(), 3);
$missingTable->tableExists = false;
book_contract_state_check(sh_book_contract_is_signed($missingTable, 10, 3), '未迁移合同表时应回退旧 sign=3');

$failedProbe = book_contract_state_db(array(), 3);
$failedProbe->tableProbeFails = true;
book_contract_state_check(!sh_book_contract_is_signed($failedProbe, 10, 3), '合同表探测失败时必须拒绝免审');

$failedContract = book_contract_state_db(array(), 3);
$failedContract->contractQueryFails = true;
book_contract_state_check(!sh_book_contract_is_signed($failedContract, 10, 3), '当前合同读取失败时必须拒绝免审');

$scopeDb = book_contract_state_db(array());
$dsql = $scopeDb;
$scope = sh_book_contract_signed_scope_sql('ay_content');
book_contract_state_check(strpos($scope, "bc.status='signed'") !== false && strpos($scope, 'max(current_bc.id)') !== false, '目录签约筛选必须使用最新合同状态');
book_contract_state_check($scopeDb->queries[0]['connection'] === 'slave', '目录合同表探测必须与目录查询使用同一 slave 连接');
book_contract_state_check(strpos(file_get_contents(dirname(__DIR__) . '/include/book-contract-state.fun.php'), 'information_schema.TABLES') !== false, '合同表探测必须使用精确元数据匹配');
$missingScopeDb = book_contract_state_db(array(), 3);
$missingScopeDb->tableExists = false;
$dsql = $missingScopeDb;
book_contract_state_check(strpos(sh_book_contract_signed_scope_sql('ay_content'), 'm.sign=3') !== false, '未迁移合同表时目录应保留 legacy 筛选');
$failedScopeDb = book_contract_state_db(array(), 3);
$failedScopeDb->tableProbeFails = true;
$dsql = $failedScopeDb;
book_contract_state_check(sh_book_contract_signed_scope_sql('ay_content') === ' and 1=0', '目录合同表探测失败时必须 fail closed');

$masterSign = book_contract_state_db(array(), 2);
book_contract_state_check(!sh_book_contract_is_signed($masterSign, 10, null, true), '未提供 sign 时必须从 master 读取并锁定会员状态');
$lockedMasterQuery = false;
foreach ($masterSign->queries as $query) {
    if ($query['connection'] === 'master' && strpos(strtolower($query['sql']), 'for update') !== false) {
        $lockedMasterQuery = true;
        break;
    }
}
book_contract_state_check($lockedMasterQuery, '发布路径必须锁定 master 上的会员或合同状态');

$root = dirname(__DIR__);
$member = file_get_contents($root . '/include/member/include/member.fun.php');
$pc = file_get_contents($root . '/include/contents_697code_com/index.php');
$wap = file_get_contents($root . '/wap/include/contents/index.php');
$catalog = file_get_contents($root . '/wap/include/catalog.fun.php');
$app = file_get_contents($root . '/api/v1/app/content.php');
book_contract_state_check(strpos($member, '$bookSigned=sh_book_contract_is_signed') !== false, '作者章节流程未接入单书签约状态');
book_contract_state_check(strpos($member, 'sh_book_contract_is_signed($dsql,$bookId,null,true)') !== false, '作者章节流程必须从 master 锁定当前合同');
book_contract_state_check(strpos($pc, 'sh_book_contract_is_signed($dsql,$id)') !== false, 'PC 详情未接入 master 单书签约状态');
book_contract_state_check(strpos($wap, 'sh_book_contract_is_signed($dsql,$id)') !== false, 'WAP 详情未接入 master 单书签约状态');
book_contract_state_check(strpos($wap, "require_once ROOT_PATH.'/include/book-contract-state.fun.php'") !== false, 'WAP 详情必须加载正确的共享 helper 路径');
book_contract_state_check(strpos($catalog, "sh_book_contract_signed_scope_sql('ay_content', 'slave')") !== false, 'WAP 目录必须在同一 slave 连接探测合同表');
book_contract_state_check(strpos($app, 'sh_book_contract_is_signed($dsql, $id)') !== false, 'App 详情未接入单书签约状态');

echo "PASS: per-book contract state, legacy fallback, latest cancellation, and publication/badge wiring\n";
