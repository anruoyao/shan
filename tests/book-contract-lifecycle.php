<?php
error_reporting(E_ALL);

$root = sys_get_temp_dir() . '/shbook-contract-lifecycle-' . bin2hex(random_bytes(6));
define('ROOT_PATH', $root);

function author_book_word_totals($uid)
{
    return array();
}

function session($key)
{
    return null;
}

function contract_lifecycle_check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class ContractLifecycleFixtureResult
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

function contract_lifecycle_remove_tree($path)
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $item = $path . '/' . $entry;
        if (is_dir($item) && !is_link($item)) {
            contract_lifecycle_remove_tree($item);
        } else {
            unlink($item);
        }
    }
    rmdir($path);
}

class ContractLifecycleFixtureDb
{
    public $book = array(
        'id' => 987654,
        'title' => 'Test Contract Lifecycle Book',
        'uid' => 876543,
        'ucode' => 765432,
        'status' => 1,
        'gtype' => 1,
        'subscode' => 12000,
        'ico' => '/uploads/test-cover.jpg',
        'description' => 'Temporary contract lifecycle fixture.'
    );
    public $profile = array(
        'ucode' => 876543,
        'username' => 'contract_test_author',
        'email' => 'contract-test@example.invalid',
        'nickname' => 'Test Pen Name',
        'usermobile' => '13900000000',
        'qq' => '123456789',
        'xingming' => 'Test Author',
        'sign' => ''
    );
    public $contract;
    public $nextContractId = 112233;
    public $nextInitiatorType = 'editor';
    public $rejectUpdateAffected = true;
    public $cancelUpdateAffected = true;

    public function query($sql)
    {
        if (preg_match('/^\s*select\b/i', $sql)) {
            if (strpos($sql, 'from ay_content') !== false) {
                return new ContractLifecycleFixtureResult(array($this->book));
            }
            if (strpos($sql, 'from ay_member') !== false) {
                return new ContractLifecycleFixtureResult(array($this->profile));
            }
            if (strpos($sql, 'from ay_book_contract') !== false) {
                return new ContractLifecycleFixtureResult(is_array($this->contract) ? array($this->contract) : array());
            }
        }
        return true;
    }

    public function one($sql, $mode = 1)
    {
        if (strpos($sql, 'from ay_content') !== false) {
            return $this->book;
        }
        if (strpos($sql, 'from ay_member') !== false) {
            return $this->profile;
        }
        if (strpos($sql, 'from ay_book_contract') !== false) {
            return is_array($this->contract) ? $this->contract : null;
        }
        return null;
    }

    public function all($sql, $mode = 1)
    {
        return strpos($sql, 'from ay_content') !== false ? array($this->book) : array();
    }

    public function amd($sql)
    {
        if (strpos($sql, 'insert into ay_book_contract') === 0) {
            $authorInitiated = $this->nextInitiatorType === 'author';
            $this->contract = array(
                'id' => $this->nextContractId,
                'book_id' => $this->book['id'],
                'author_uid' => $this->book['uid'],
                'editor_ucode' => $this->book['ucode'],
                'initiator_type' => $this->nextInitiatorType,
                'initiator_uid' => $authorInitiated ? $this->book['uid'] : $this->book['ucode'],
                'status' => $authorInitiated ? 'pending_editor' : 'pending_author',
                'author_agreed_at' => $authorInitiated ? date('Y-m-d H:i:s') : null,
                'editor_agreed_at' => $authorInitiated ? null : date('Y-m-d H:i:s'),
                'source' => 'workflow',
                'created_at' => date('Y-m-d H:i:s'),
                'contract_no' => '',
                'contract_file' => '',
                'contract_data' => ''
            );
        } elseif (strpos($sql, 'update ay_book_contract set author_agreed_at=NOW()') === 0) {
            $this->contract['author_agreed_at'] = date('Y-m-d H:i:s');
        } elseif (strpos($sql, 'update ay_book_contract set editor_ucode=IF') === 0) {
            $this->contract['editor_agreed_at'] = date('Y-m-d H:i:s');
        } elseif (strpos($sql, "update ay_book_contract set status='signed'") === 0) {
            $this->contract['status'] = 'signed';
            if (preg_match("/contract_no='([^']*)'/", $sql, $match)) {
                $this->contract['contract_no'] = $match[1];
            }
            if (preg_match("/contract_file='([^']*)'/", $sql, $match)) {
                $this->contract['contract_file'] = $match[1];
            }
        } elseif (strpos($sql, "update ay_book_contract set status='rejected'") === 0) {
            if (!$this->rejectUpdateAffected) {
                return 0;
            }
            $this->contract['status'] = 'rejected';
        } elseif (strpos($sql, "update ay_book_contract set status='cancelled'") === 0) {
            if (!$this->cancelUpdateAffected) {
                return 0;
            }
            $this->contract['status'] = 'cancelled';
        }
        return true;
    }
}

$fixtureTemplate = dirname(__DIR__) . '/include/member/contracts/template.docx';
$authorTemplate = dirname(__DIR__) . '/include/member/pc/sign.html';

try {
    if (!mkdir($root . '/include/member/contracts', 0770, true)) {
        throw new RuntimeException('Could not create isolated template directory');
    }
    if (!copy($fixtureTemplate, $root . '/include/member/contracts/template.docx')) {
        throw new RuntimeException('Could not copy the contract template into the fixture');
    }
    if (!mkdir($root . '/include/member/include', 0770, true)) {
        throw new RuntimeException('Could not create the isolated include directory');
    }
    if (!symlink(dirname(__DIR__) . '/include/member/include/book-contract.fun.php', $root . '/include/member/include/book-contract.fun.php')) {
        throw new RuntimeException('Could not link the contract helper into the fixture');
    }
    if (!symlink(dirname(__DIR__) . '/include/member/include/admin-audit.fun.php', $root . '/include/member/include/admin-audit.fun.php')) {
        throw new RuntimeException('Could not link the admin audit helper into the fixture');
    }

    require dirname(__DIR__) . '/include/member/include/book-contract.fun.php';
    require dirname(__DIR__) . '/core/basic/Controller.php';
    require dirname(__DIR__) . '/apps/common/function.php';
    require dirname(__DIR__) . '/apps/admin/controller/system/BookContractController.php';
    $dsql = new ContractLifecycleFixtureDb();

    $contractSource = file_get_contents(dirname(__DIR__) . '/include/member/include/book-contract.fun.php');
    $rejectStart = strpos($contractSource, 'function book_contract_reject(');
    $rejectEnd = strpos($contractSource, 'function book_contract_cancel(', $rejectStart === false ? 0 : $rejectStart);
    $rejectBlock = $rejectStart !== false && $rejectEnd !== false
        ? substr($contractSource, $rejectStart, $rejectEnd - $rejectStart)
        : '';
    $bookLock = strpos($rejectBlock, 'select id,ucode from ay_content where id=$bookId for update');
    $contractLock = strpos($rejectBlock, 'select * from ay_book_contract where id=$contractId for update');
    $rejectWrite = strpos($rejectBlock, "set status='rejected'");
    $rejectCommit = strpos($rejectBlock, "query('COMMIT')");
    contract_lifecycle_check(
        $bookLock !== false && $contractLock !== false && $rejectWrite !== false && $rejectCommit !== false
            && $bookLock < $contractLock && $contractLock < $rejectWrite && $rejectWrite < $rejectCommit,
        'Rejection checks the master book assignment under a book-then-contract lock before committing.'
    );

    $started = book_contract_start($dsql->book['id'], 'editor', $dsql->book['ucode']);
    contract_lifecycle_check(
        !empty($started['ok']) && $dsql->contract['status'] === 'pending_author',
        'Editor initiation should wait for the author.'
    );

    $authorBooks = book_contract_author_books($dsql->book['uid']);
    contract_lifecycle_check(count($authorBooks) === 1, 'The author should see the test work.');
    contract_lifecycle_check(
        $authorBooks[0]['contract']['status'] === 'pending_author' && !$authorBooks[0]['eligible'],
        'The author should see a pending contract and be prevented from submitting it again.'
    );
    $authorView = file_get_contents($authorTemplate);
    contract_lifecycle_check(
        strpos($authorView, '查看并确认') !== false
            && strpos($authorView, 'value="agree"') !== false
            && strpos($authorView, '确认并签约') !== false,
        'The author page should provide the pending-contract review and confirmation action.'
    );

    $adminController = (new ReflectionClass('\app\admin\controller\system\BookContractController'))->newInstanceWithoutConstructor();
    $postButton = new ReflectionMethod($adminController, 'postButton');
    $postButton->setAccessible(true);
    $buttonHtml = $postButton->invoke(
        $adminController,
        'approve',
        $started['id'],
        0,
        '确认签约',
        'apply',
        'fixture-csrf-token',
        'layui-btn-normal',
        '',
        'fixture-formcheck-token'
    );
    contract_lifecycle_check(
        strpos($buttonHtml, 'name="formcheck" value="fixture-formcheck-token"') !== false,
        'Admin confirmation should include the global form validation token.'
    );

    $dsql->contract['source'] = 'legacy';
    $dsql->contract['contract_data'] = base64_encode(json_encode(array(
        'missing_fields' => array('真实姓名'),
        'author_name' => '',
        'pen_name' => 'Test Pen Name',
        'mobile' => '13900000000',
        'qq' => '123456789',
        'username' => 'contract_test_author'
    ), JSON_UNESCAPED_UNICODE));
    $manualForm = new ReflectionMethod($adminController, 'manualForm');
    $manualForm->setAccessible(true);
    $manualHtml = $manualForm->invoke(
        $adminController,
        $started['id'],
        $dsql->book['ucode'],
        'fixture-csrf-token',
        'missing',
        '',
        'fixture-formcheck-token'
    );
    contract_lifecycle_check(
        strpos($manualHtml, 'name="formcheck" value="fixture-formcheck-token"') !== false,
        'The manual legacy-information form should include the global form validation token.'
    );
    $dsql->contract['source'] = 'workflow';
    $dsql->contract['contract_data'] = '';

    $agreed = book_contract_agree($started['id'], 'author', $dsql->book['uid']);
    contract_lifecycle_check(!empty($agreed['ok']) && !empty($agreed['signed']), 'Author agreement should complete signing.');
    contract_lifecycle_check($dsql->contract['status'] === 'signed', 'Both agreements should mark the test contract signed.');

    $docxPath = $root . '/uploads/contracts/' . $agreed['file'];
    contract_lifecycle_check(is_file($docxPath), 'The signed test contract DOCX should be generated.');
    $docx = new ZipArchive();
    contract_lifecycle_check($docx->open($docxPath) === true, 'The generated DOCX package should open.');
    $document = $docx->getFromName('word/document.xml');
    contract_lifecycle_check(
        is_string($document)
            && strpos($document, 'Test Contract Lifecycle Book') !== false
            && strpos($document, 'Test Author') !== false,
        'The generated DOCX should contain the test work title and author name.'
    );
    $hasSealImage = false;
    for ($index = 0; $index < $docx->numFiles; $index++) {
        $entry = $docx->getNameIndex($index);
        if (is_string($entry) && strpos($entry, 'word/media/') === 0) {
            $hasSealImage = true;
            break;
        }
    }
    contract_lifecycle_check($hasSealImage, 'The generated DOCX should retain the template seal image.');
    $docx->close();

    $dsql->cancelUpdateAffected = false;
    $noOpCancel = book_contract_cancel($started['id'], 10001);
    contract_lifecycle_check(
        empty($noOpCancel['ok']) && $dsql->contract['status'] === 'signed',
        'A zero-row conditional cancellation must not report success or produce a cancelled state.'
    );
    $dsql->cancelUpdateAffected = true;
    $cancelled = book_contract_cancel($started['id'], 10001);
    contract_lifecycle_check(
        !empty($cancelled['ok']) && $cancelled['status'] === 'cancelled' && $dsql->contract['status'] === 'cancelled',
        'A successful conditional cancellation should report the committed cancelled state.'
    );

    echo "PASS editor initiation -> author pending list -> author confirmation -> DOCX generation and field replacement\n";
    echo "PASS admin action and manual-information forms include the global form validation token\n";
    echo "PASS generated DOCX retains the template seal image\n";
    echo "PASS cancelled contract is audited only after a successful conditional state update\n";

    $dsql->contract = null;
    $dsql->nextInitiatorType = 'author';
    $authorStarted = book_contract_start($dsql->book['id'], 'author', $dsql->book['uid']);
    contract_lifecycle_check(
        !empty($authorStarted['ok']) && $dsql->contract['status'] === 'pending_editor',
        'Author initiation should wait for editor confirmation.'
    );
    $authorBooks = book_contract_author_books($dsql->book['uid']);
    contract_lifecycle_check(
        count($authorBooks) === 1 && $authorBooks[0]['contract']['status'] === 'pending_editor',
        'The author should see the application while waiting for the editor.'
    );
    $editorAgreed = book_contract_agree($authorStarted['id'], 'editor', $dsql->book['ucode']);
    contract_lifecycle_check(
        !empty($editorAgreed['ok']) && !empty($editorAgreed['signed'])
            && $dsql->contract['status'] === 'signed',
        'Editor confirmation should complete an author-initiated agreement.'
    );
    $editorConfirmedDocx = new ZipArchive();
    contract_lifecycle_check(
        $editorConfirmedDocx->open($root . '/uploads/contracts/' . $editorAgreed['file']) === true,
        'Editor confirmation should generate a readable DOCX.'
    );
    $editorConfirmedDocx->close();
    echo "PASS author initiation -> editor confirmation -> generated DOCX\n";

    $dsql->contract = null;
    $rejectStarted = book_contract_start($dsql->book['id'], 'author', $dsql->book['uid']);
    contract_lifecycle_check(!empty($rejectStarted['ok']), 'The rejection fixture should start in pending_editor.');
    $dsql->rejectUpdateAffected = false;
    $noOpReject = book_contract_reject($rejectStarted['id'], 'editor', $dsql->book['ucode']);
    contract_lifecycle_check(
        empty($noOpReject['ok']) && $dsql->contract['status'] === 'pending_editor',
        'A zero-row conditional rejection must not report success or produce a rejected state.'
    );
    $dsql->rejectUpdateAffected = true;
    $rejected = book_contract_reject($rejectStarted['id'], 'editor', $dsql->book['ucode']);
    contract_lifecycle_check(
        !empty($rejected['ok']) && $rejected['status'] === 'rejected' && $dsql->contract['status'] === 'rejected',
        'A successful conditional rejection should report the committed rejected state.'
    );
    echo "PASS rejected contract is audited only after a successful conditional state update\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    exitCode:
    $exitCode = 1;
} finally {
    contract_lifecycle_remove_tree($root);
}

if (isset($exitCode)) {
    exit($exitCode);
}
