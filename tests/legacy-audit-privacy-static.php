<?php
// Static privacy regression: run with `php tests/legacy-audit-privacy-static.php`.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$authorPath = dirname(__DIR__) . '/include/member/include/author-audit.fun.php';
$adminPath = dirname(__DIR__) . '/include/member/include/admin-audit.fun.php';
$memberControllerPath = dirname(__DIR__) . '/apps/admin/controller/member/MemberController.php';
$author = file_get_contents($authorPath);
$admin = file_get_contents($adminPath);
$controller = file_get_contents($memberControllerPath);
if (!is_string($author) || !is_string($admin) || !is_string($controller)) {
    throw new RuntimeException('Could not read legacy audit privacy targets.');
}

$fail = static function (string $message): void {
    throw new RuntimeException($message);
};

if (strpos($author, "\$actorLabel='作者#'.\$actorId;") === false) {
    $fail('Author audit actor label must be a stable ID label, not a username or nickname.');
}
if (strpos($admin, "\$actorLabel='管理员#'.\$actorId;") === false) {
    $fail('Admin audit actor label must be a stable ID label, not a username.');
}
if (preg_match('/\$fields=array\([^;]*\busername\b|\$fields=array\([^;]*useremail|\$fields=array\([^;]*usermobile/is', $admin)) {
    $fail('Admin audit account snapshot may not contain username/email/mobile.');
}
if (strpos($controller, "member.generated'") !== false) {
    if (strpos($controller, '$safeAuditData=$data;') === false
        || strpos($controller, '$insertedId=method_exists') === false
        || strpos($controller, 'sh_admin_audit_member_snapshot($safeAuditData)') === false) {
        $fail('Generated batch member event must replace credential-like labels with the inserted internal ID.');
    }
}

require_once $authorPath;
require_once $adminPath;
$summary = sh_author_audit_content_summary('敏感正文内容');
if (array_key_exists('preview', $summary) || ($summary['sha256'] ?? '') !== hash('sha256', '敏感正文内容')) {
    $fail('Author content digest summary must contain only byte count and hash, not a plaintext preview.');
}
$row = ['id' => 41, 'ucode' => 90001, 'username' => 'fixture-user', 'useremail' => 'fixture@example.invalid',
    'usermobile' => '13800000000', 'nickname' => 'fixture-user', 'password' => 'do-not-log', 'sign' => 1];
$snapshot = sh_admin_audit_member_snapshot($row);
foreach (['username', 'useremail', 'usermobile', 'nickname', 'password'] as $sensitive) {
    if (array_key_exists($sensitive, $snapshot)) {
        $fail('Admin member snapshot leaked a private field: ' . $sensitive);
    }
}
$event = sh_admin_audit_member_event('member.generated', $row, null, $snapshot, 'test');
if (($event['object_id'] ?? '') !== '41' || ($event['object_label'] ?? '') !== '会员#90001'
    || ($event['author_label'] ?? '') !== '作者#90001') {
    $fail('Member/author event labels must use stable internal ID labels.');
}

echo "PASS legacy audit privacy: stable actor labels, no member contact/credential fields or content preview\n";
