<?php
declare(strict_types=1);

// Contract audit hook contract; intentionally does not connect to any database.
$root = dirname(__DIR__);
$controller = file_get_contents($root . '/apps/home/controller/MemberController.php');
$memberFunctions = file_get_contents($root . '/include/member/include/member.fun.php');
if (!is_string($controller) || !is_string($memberFunctions)) {
    throw new RuntimeException('Author contract audit sources could not be read.');
}

$start = strpos($controller, 'public function sign()');
$end = strpos($controller, 'public function contracts()', $start === false ? 0 : $start);
$block = $start !== false && $end !== false ? substr($controller, $start, $end - $start) : '';
$successCheck = strpos($block, 'if (empty($result[\'ok\']))');
$auditCall = strpos($block, 'sh_author_audit_append(');
if ($successCheck === false || $auditCall === false || $auditCall < $successCheck) {
    throw new RuntimeException('Author contract audit must follow the successful transition result.');
}

foreach ([
    'author.contract.requested',
    'author.contract.agreed',
    'author.contract.rejected',
    '$action === \'request\'',
    "? 'pending_editor'",
    '$action === \'reject\' ? (string) ($result[\'status\'] ?? \'\')',
    '$signed ? \'signed\' : \'pending_author\'',
    "'object_type' => 'book_contract'",
    '\'after\' => array(\'status\' => $status)',
    '\'detail\' => array(\'signed\' => $signed)',
] as $required) {
    if (strpos($block, $required) === false) {
        throw new RuntimeException('Author contract audit is missing a safe transition marker: ' . $required);
    }
}

$auditCallEnd = strpos($block, '));', $auditCall);
$auditEvent = $auditCallEnd === false ? '' : substr($block, $auditCall, $auditCallEnd - $auditCall + 3);
if (preg_match('/contract_data|contract_file|idcard|xingming|yh_ka|author_name|email|mobile|phone/i', $auditEvent)) {
    throw new RuntimeException('Author contract audit must not include contract contents or private profile fields.');
}
if (strpos($memberFunctions, "require_once __DIR__.'/author-audit.fun.php';") === false) {
    throw new RuntimeException('The author audit bridge must be loaded before contract actions.');
}

fwrite(STDOUT, "PASS: author contract state audit stays post-success and privacy-safe\n");
