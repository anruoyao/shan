<?php
namespace core\basic {
    class Controller {}
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    define('ROOT_PATH', dirname(__DIR__));

    function session($key)
    {
        return $key === 'acode' ? 'test-site' : '';
    }

    function app_channel_audit_check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    class AppChannelAuditFixtureResult
    {
        private $row;

        public function __construct($row)
        {
            $this->row = $row;
        }

        public function fetch_assoc()
        {
            $row = $this->row;
            $this->row = null;
            return $row;
        }

        public function free()
        {
        }
    }

    class AppChannelAuditFixtureDb
    {
        public $calls = array();

        public function query($sql, $connection, $database, $throwOnError)
        {
            $this->calls[] = array($sql, $connection, $database, $throwOnError);
            $row = array(
                'id' => 42,
                'mcode' => 18,
                'uid' => 77,
                'title' => 'Fixture Book',
                'subtitle' => '',
                'author' => 'Fixture Author',
                'filename' => 'fixture-book',
                'ico' => '/uploads/fixture.jpg',
                'tags' => '',
                'scode' => '1',
                'subscode' => '0',
                'status' => '1',
                'istop' => '0',
                'isrecommend' => '0',
                'isheadline' => '0',
                'date' => '2026-12-24',
                'sorting' => '255',
                'app_channel' => '2',
                'content_sha256' => str_repeat('a', 64)
            );
            if (strpos($sql, ',app_channel,') === false) {
                unset($row['app_channel']);
            }
            return new AppChannelAuditFixtureResult($row);
        }
    }

    require_once ROOT_PATH . '/apps/admin/controller/content/ContentController.php';
    $controller = (new ReflectionClass('app\\admin\\controller\\content\\ContentController'))->newInstanceWithoutConstructor();
    $snapshotMethod = new ReflectionMethod($controller, 'auditContentSnapshot');
    $snapshotMethod->setAccessible(true);
    $db = new AppChannelAuditFixtureDb();
    $GLOBALS['dsql'] = $db;

    $withoutChannel = $snapshotMethod->invoke($controller, 42, false);
    app_channel_audit_check(!array_key_exists('app_channel', $withoutChannel), 'Generic content audit snapshots must not select the optional App channel column.');
    app_channel_audit_check(strpos($db->calls[0][0], ',app_channel,') === false, 'Generic content audit query unexpectedly requires the optional App channel column.');

    $withChannel = $snapshotMethod->invoke($controller, 42, true);
    app_channel_audit_check($withChannel['app_channel'] === '2', 'The opt-in snapshot must retain the validated App channel state.');
    app_channel_audit_check(strpos($db->calls[1][0], ',app_channel,') !== false, 'The opt-in App channel snapshot must select the field from the master.');
    app_channel_audit_check($db->calls[1][1] === 'master' && $db->calls[1][3] === true, 'App channel audit snapshot must use a fail-closed master read.');

    $source = file_get_contents(ROOT_PATH . '/apps/admin/controller/content/ContentController.php');
    $branchMarker = 'if ($field === \'app_channel\') {';
    $firstBranch = strpos($source, $branchMarker);
    $start = $firstBranch === false ? false : strpos($source, $branchMarker, $firstBranch + strlen($branchMarker));
    $end = strpos($source, '// 修改操作', $start === false ? 0 : $start);
    $block = $start !== false && $end !== false ? substr($source, $start, $end - $start) : '';
    $before = strpos($block, '$beforeAudit = $this->auditContentSnapshot($id, true)');
    $write = strpos($block, '$this->model->modContent($id, "app_channel=');
    $after = strpos($block, '$afterAudit = $this->auditContentSnapshot($id, true)');
    $append = strpos($block, '$this->appendContentAudit(');
    app_channel_audit_check($before !== false, 'App channel audit must snapshot state before the write.');
    app_channel_audit_check($write !== false, 'App channel audit test could not locate the update call.');
    app_channel_audit_check($after !== false, 'App channel audit must snapshot state after the write.');
    app_channel_audit_check($append !== false, 'App channel audit must append the changed state.');
    app_channel_audit_check($before < $write && $write < $after && $after < $append, 'App channel audit must append after its post-write snapshot.');
    app_channel_audit_check(strpos($block, "array('field' => 'app_channel')") !== false, 'App channel audit must label the changed field.');

    $modStart = strpos($source, 'public function mod()');
    $fullEditStart = $modStart === false
        ? false
        : strpos($source, '$appChannelReady = $this->appChannelReady() && array_key_exists(\'app_channel\', $_POST);', $modStart);
    $fullEditEnd = strpos($source, '$this->log(\'修改文章\'', $fullEditStart === false ? 0 : $fullEditStart);
    $fullEdit = $fullEditStart !== false && $fullEditEnd !== false
        ? substr($source, $fullEditStart, $fullEditEnd - $fullEditStart)
        : '';
    $fullEditBefore = strpos($fullEdit, '$beforeAudit = $this->auditContentSnapshot($id, $appChannelReady)');
    $fullEditWrite = strpos($fullEdit, '$this->model->modContent($id, $data)');
    $fullEditAfter = strpos($fullEdit, '$afterAudit = $this->auditContentSnapshot($id, $appChannelReady)');
    app_channel_audit_check(
        strpos($fullEdit, '$data[\'app_channel\'] = $appChannel;') !== false
            && $fullEditBefore !== false && $fullEditWrite !== false && $fullEditAfter !== false
            && $fullEditBefore < $fullEditWrite && $fullEditWrite < $fullEditAfter,
        'Full book edits must audit App channel before and after the successful write when posted.'
    );

    echo "PASS App channel audit uses optional master snapshots and appends only after successful change\n";
}
