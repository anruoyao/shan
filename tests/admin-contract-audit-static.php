<?php
declare(strict_types=1);

// Admin contract audit hook contract; intentionally does not access databases.
$root = dirname(__DIR__);
$controller = file_get_contents($root . '/apps/admin/controller/system/BookContractController.php');
if (!is_string($controller)) {
    throw new RuntimeException('Admin contract controller source could not be read.');
}
if (strpos($controller, "require_once ROOT_PATH . '/include/member/include/admin-audit.fun.php';") === false) {
    throw new RuntimeException('Admin contract controller must load the audit bridge before writing audit events.');
}

$start = strpos($controller, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'\') === \'POST\')');
$end = strpos($controller, '$page = max(1', $start === false ? 0 : $start);
$block = $start !== false && $end !== false ? substr($controller, $start, $end - $start) : '';
$successCheck = strpos($block, 'if (empty($result[\'ok\']))');
$auditEventStart = strpos($block, '$auditEvent = array(');
$auditCall = strpos($block, '\\sh_admin_audit_append($auditEvent)');
if ($successCheck === false || $auditEventStart === false || $auditCall === false
    || $auditEventStart < $successCheck || $auditCall < $auditEventStart) {
    throw new RuntimeException('Admin contract audit must follow the successful transition result.');
}

foreach ([
    'contract.requested_by_editor',
    'contract.approved_by_editor',
    'contract.rejected_by_editor',
    'contract.cancelled_by_admin',
    'contract.legacy_profile_updated',
    "'start' => array('contract.requested_by_editor', '责编发起作品签约申请。', 'pending_author')",
    "contract.approved_by_editor', '责编确认作品签约申请。', !empty(\$result['signed']) ? 'signed' : 'pending_editor'",
    "'reject' => array('contract.rejected_by_editor', '责编拒绝作品签约申请。', (string) (\$result['status'] ?? ''))",
    "'cancel' => array('contract.cancelled_by_admin', '管理员取消作品签约状态。', (string) (\$result['status'] ?? ''))",
    "'manual' => array('contract.legacy_profile_updated', '管理员补充历史合同资料并重新生成合同。', null)",
    "'object_type' => 'book_contract'",
    "if (\$action !== 'manual')",
    '$auditEvent[\'after\'] = array(\'status\' => $auditStatus)',
] as $required) {
    if (strpos($block, $required) === false) {
        throw new RuntimeException('Admin contract audit is missing a safe transition marker: ' . $required);
    }
}

$auditEvent = $auditEventStart === false || $auditEventStart >= $auditCall
    ? ''
    : substr($block, $auditEventStart, $auditCall - $auditEventStart);
if (preg_match('/contract_data|contract_file|manual_author_name|manual_pen_name|manual_mobile|manual_qq|manual_username/i', $auditEvent)) {
    throw new RuntimeException('Admin contract audit must not include private profile values or contract contents.');
}

fwrite(STDOUT, "PASS: admin contract state audit stays post-success and privacy-safe\n");
