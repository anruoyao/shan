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

    function legacy_comment_audit_check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    class LegacyCommentAuditFixtureResult
    {
        private $rows;

        public function __construct($rows)
        {
            $this->rows = array_values($rows);
        }

        public function fetch_assoc()
        {
            return array_shift($this->rows);
        }

        public function free()
        {
        }
    }

    class LegacyCommentAuditFixtureDb
    {
        public $calls = array();
        public $rows = array(
            42 => array('id' => 42, 'contentid' => 7001, 'status' => 0),
            43 => array('id' => 43, 'contentid' => 7002, 'status' => 1),
            44 => array('id' => 44, 'contentid' => 7003, 'status' => null)
        );
        public $replyRows = array(
            51 => array('reid' => 51, 'id' => 42, 're_id' => 9, 'status' => null)
        );
        public $raceNextStatus = null;

        public function query($sql, $connection, $database, $throwOnError)
        {
            $this->calls[] = array($sql, $connection, $database, $throwOnError);
            if (strpos($sql, 'from ay_member_comment_re') !== false) {
                if (!preg_match('/where reid=([0-9]+) limit 1/', $sql, $matches)) {
                    throw new RuntimeException('Unexpected fixture reply SELECT statement.');
                }
                $replyId = (int) $matches[1];
                return new LegacyCommentAuditFixtureResult(isset($this->replyRows[$replyId]) ? array($this->replyRows[$replyId]) : array());
            }
            if (!preg_match('/where id in \(([0-9,]+)\)/', $sql, $matches)) {
                throw new RuntimeException('Unexpected fixture SELECT statement.');
            }
            $rows = array();
            foreach (explode(',', $matches[1]) as $id) {
                if (isset($this->rows[(int) $id])) $rows[(int) $id] = $this->rows[(int) $id];
            }
            return new LegacyCommentAuditFixtureResult($rows);
        }

        public function amd($sql, $database = null, $throwOnError = false)
        {
            if (!preg_match("/update (ay_member_comment(?:_re)?) set status=([01]) where (id|reid)=([0-9]+) and (status='([^']*)'|status is null)/", $sql, $matches)) {
                throw new RuntimeException('Unexpected fixture UPDATE statement.');
            }
            $reply = $matches[1] === 'ay_member_comment_re';
            $target = $matches[2];
            $id = (int) $matches[4];
            $expected = strpos($matches[5], 'status is null') === 0 ? null : stripslashes($matches[6]);
            if ($reply) {
                $rows =& $this->replyRows;
            } else {
                $rows =& $this->rows;
            }
            if (!$reply && $this->raceNextStatus !== null) {
                $this->rows[$id]['status'] = $this->raceNextStatus;
                $this->raceNextStatus = null;
            }
            if (!isset($rows[$id])) return 0;
            $current = $rows[$id]['status'];
            $matchesExpected = $expected === null ? $current === null : (string) $current === $expected;
            if (!$matchesExpected || ($expected !== null && $expected === $target)) return 0;
            $rows[$id]['status'] = (int) $target;
            return 1;
        }
    }

    require_once ROOT_PATH . '/apps/admin/controller/member/MemberCommentController.php';
    $controller = (new ReflectionClass('app\\admin\\controller\\member\\MemberCommentController'))->newInstanceWithoutConstructor();
    $snapshotMethod = new ReflectionMethod($controller, 'commentAuditSnapshots');
    $snapshotMethod->setAccessible(true);
    $db = new LegacyCommentAuditFixtureDb();
    $GLOBALS['dsql'] = $db;

    $before = $snapshotMethod->invoke($controller, array('42', 43, 'bad', '0'));
    legacy_comment_audit_check(count($before) === 2 && $before[42]['status'] === '0', 'Comment snapshots must retain valid IDs and before status only.');
    legacy_comment_audit_check($db->calls[0][1] === 'master' && $db->calls[0][3] === true, 'Comment state snapshots must use a fail-closed master read.');
    legacy_comment_audit_check(
        strpos($db->calls[0][0], 'select id,contentid,status from ay_member_comment') === 0
            && strpos(strtolower($db->calls[0][0]), 'comment,') === false
            && strpos(strtolower($db->calls[0][0]), 'username') === false,
        'Comment audit snapshots must not query comment bodies or usernames.'
    );
    legacy_comment_audit_check($before[42]['content_id'] === '7001', 'Comment snapshots must retain only the content relation ID.');
    $moderateMethod = new ReflectionMethod($controller, 'moderateCommentStatuses');
    $moderateMethod->setAccessible(true);
    $moderated = $moderateMethod->invoke($controller, array(42, 43), 1, 'Fixture status change.');
    legacy_comment_audit_check(
        $moderated['ok'] && $moderated['updated'] === 1 && count($moderated['events']) === 1
            && $moderated['events'][0]['object_id'] === '42',
        'Only the actually updated comment should produce an audit event.'
    );
    $events = $moderated['events'];
    legacy_comment_audit_check(
        $events[0]['before'] === array('status' => '0')
            && $events[0]['after'] === array('status' => '1')
            && $events[0]['detail'] === array('content_id' => '7001'),
        'Comment audit events must carry only state and the related content ID.'
    );
    $noOp = $moderateMethod->invoke($controller, array(42, 43), 1, 'No-op.');
    legacy_comment_audit_check($noOp['updated'] === 0 && !$noOp['events'], 'No-op moderation must not produce an audit event.');

    $db->rows[42]['status'] = 0;
    $db->raceNextStatus = 1;
    $raced = $moderateMethod->invoke($controller, array(42), 1, 'Race fixture.');
    legacy_comment_audit_check(
        $raced['ok'] && $raced['updated'] === 0 && !$raced['events'],
        'A concurrent transition to the target state must not be falsely attributed to this request.'
    );

    $nullBefore = $snapshotMethod->invoke($controller, array(44));
    legacy_comment_audit_check($nullBefore[44]['status'] === null, 'Nullable comment status must stay distinct from an empty string.');
    $nullStatus = $moderateMethod->invoke($controller, array(44), 1, 'Null status fixture.');
    legacy_comment_audit_check(
        $nullStatus['ok'] && $nullStatus['updated'] === 1 && $nullStatus['events'][0]['before'] === array('status' => null),
        'A NULL-status comment must be conditionally updated and audit the NULL before value.'
    );

    $replySnapshotMethod = new ReflectionMethod($controller, 'replyAuditSnapshot');
    $replySnapshotMethod->setAccessible(true);
    $replyModerateMethod = new ReflectionMethod($controller, 'moderateReplyStatus');
    $replyModerateMethod->setAccessible(true);
    $replySnapshot = $replySnapshotMethod->invoke($controller, 51);
    legacy_comment_audit_check(
        $replySnapshot['reply_id'] === '51' && $replySnapshot['comment_id'] === '42'
            && $replySnapshot['reply_to_id'] === '9' && $replySnapshot['status'] === null,
        'Reply snapshots must retain only IDs and nullable moderation status.'
    );
    $replyStatus = $replyModerateMethod->invoke($controller, 51, 1);
    legacy_comment_audit_check(
        $replyStatus['ok'] && $replyStatus['updated'] === 1 && count($replyStatus['events']) === 1
            && $replyStatus['events'][0]['action'] === 'comment.reply_status_changed'
            && $replyStatus['events'][0]['object_id'] === '51'
            && $replyStatus['events'][0]['before'] === array('status' => null)
            && $replyStatus['events'][0]['detail'] === array('comment_id' => '42', 'reply_to_id' => '9'),
        'Reply status audit must record only the actual NULL-to-enabled transition and relation IDs.'
    );
    $replyNoOp = $replyModerateMethod->invoke($controller, 51, 1);
    legacy_comment_audit_check($replyNoOp['ok'] && !$replyNoOp['events'], 'Reply no-op moderation must not produce an audit event.');

    $source = file_get_contents(ROOT_PATH . '/apps/admin/controller/member/MemberCommentController.php');
    $modStart = strpos($source, 'public function mod()');
    $modEnd = strpos($source, 'function pagebox(', $modStart === false ? 0 : $modStart);
    $modBlock = $modStart !== false && $modEnd !== false ? substr($source, $modStart, $modEnd - $modStart) : '';
    foreach (array('verify1' => '1', 'verify0' => '0') as $action => $status) {
        $actionStart = strpos($modBlock, "case '$action':");
        $moderatePos = strpos($modBlock, '$this->moderateCommentStatuses($list, ' . $status . ',', $actionStart === false ? 0 : $actionStart);
        $appendPos = strpos($modBlock, '\\sh_admin_audit_append_batch($moderation[\'events\'])', $moderatePos === false ? 0 : $moderatePos);
        legacy_comment_audit_check(
            $moderatePos !== false && $appendPos !== false && $moderatePos < $appendPos,
            'Bulk comment ' . $action . ' audit must append only events returned by conditional updates.'
        );
    }

    $auditStart = strpos($source, 'private function commentStatusAuditEvents(');
    $auditEnd = strpos($source, 'public function index()', $auditStart === false ? 0 : $auditStart);
    $auditBlock = $auditStart !== false && $auditEnd !== false ? substr($source, $auditStart, $auditEnd - $auditStart) : '';
    foreach (array("'action' => 'comment.status_changed'", "'object_type' => 'comment'", "'before' => array('status'", "'after' => array('status'", "'content_id' =>") as $required) {
        legacy_comment_audit_check(strpos($auditBlock, $required) !== false, 'Safe comment status event is missing ' . $required . '.');
    }
    legacy_comment_audit_check(
        strpos($auditBlock, "'comment' =>") === false
            && strpos($auditBlock, "'username' =>") === false
            && strpos($auditBlock, "'email' =>") === false,
        'Comment body and member identity fields must not be copied into the audit event.'
    );
    legacy_comment_audit_check(
        strpos($auditBlock, "'status is null'") !== false
            && strpos($auditBlock, 'addslashes($before[\'status\'])') !== false,
        'Comment moderation must condition its atomic update on the observed previous status.'
    );

    $view = file_get_contents(ROOT_PATH . '/apps/admin/view/default/member/comment.html');
    $togglePos = strpos($view, 'name="comment_status[[value->id]]"');
    $toggleContext = $togglePos === false ? '' : substr($view, 0, $togglePos);
    $modPermissionPos = strrpos($toggleContext, "{if(check_level('mod'))}");
    $lastClosedBlockPos = strrpos($toggleContext, '{/if}');
    $statusConditionPos = strpos($view, '{if($value->status)}', $togglePos === false ? 0 : $togglePos - 300);
    $disableTogglePos = strpos($view, 'name="comment_status[[value->id]]" value="0"');
    $falseyElsePos = strpos($view, '{else}', $statusConditionPos === false ? 0 : $statusConditionPos);
    $enableTogglePos = strpos($view, 'name="comment_status[[value->id]]" value="1"');
    legacy_comment_audit_check(
        strpos($view, 'method="post"') !== false
            && strpos($view, 'name="formcheck"') !== false
            && $togglePos !== false
            && strpos($view, '/field/status/value/') === false
            && $modPermissionPos !== false
            && ($lastClosedBlockPos === false || $modPermissionPos > $lastClosedBlockPos)
            && $statusConditionPos !== false && $disableTogglePos !== false && $falseyElsePos !== false && $enableTogglePos !== false
            && $statusConditionPos < $disableTogglePos && $disableTogglePos < $falseyElsePos && $falseyElsePos < $enableTogglePos,
        'Single-comment status controls must use the existing formcheck POST and never a GET write link.'
    );
    $adminBase = file_get_contents(ROOT_PATH . '/apps/common/AdminController.php');
    legacy_comment_audit_check(
        strpos($adminBase, "session('formcheck') != post('formcheck')") !== false,
        'Single-comment POST status changes must be covered by the server-side admin formcheck.'
    );
    legacy_comment_audit_check(
        strpos($modBlock, 'isset($_POST[\'comment_status\'])') !== false
            && strpos($modBlock, '$this->moderateCommentStatuses(array((int) $commentId), $targetStatus,') !== false
            && strpos($modBlock, "isset(\$_GET['field'])") !== false,
        'Single-comment status writes must use the conditional audit path and reject legacy GET mutation parameters.'
    );
    $replyStart = strpos($source, 'public function re()');
    $replyEnd = strpos($source, 'public function del()', $replyStart === false ? 0 : $replyStart);
    $replyBlock = $replyStart !== false && $replyEnd !== false ? substr($source, $replyStart, $replyEnd - $replyStart) : '';
    $replyWritePermission = strpos($replyBlock, "if (!check_level('mod'))")
        ;
    $replyWriteHandler = strpos($replyBlock, '$this->moderateReplyStatus(');
    legacy_comment_audit_check(
        strpos($replyBlock, 'isset($_POST[\'reply_status\'])') !== false
            && $replyWritePermission !== false && $replyWriteHandler !== false && $replyWritePermission < $replyWriteHandler
            && strpos($replyBlock, 'isset($_GET[\'status\'])') !== false
            && strpos($replyBlock, "name=\"reply_status['") !== false
            && strpos($replyBlock, '?p=/MemberComment/re/status/') === false,
        'Reply status controls must use the conditional POST path and reject legacy GET writes.'
    );
    $replyView = file_get_contents(ROOT_PATH . '/apps/admin/view/default/member/comment_re.html');
    legacy_comment_audit_check(
        strpos($replyView, 'method="post"') !== false && strpos($replyView, 'name="formcheck"') !== false,
        'Reply status controls must reuse the existing form protected by the server-side formcheck.'
    );

    echo "PASS legacy comment moderation audit snapshots only IDs and state after successful conditional updates\n";
}
