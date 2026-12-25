<?php
declare(strict_types=1);

// Static privacy and successful-write checks; intentionally does not connect to a database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/include/member/include/member-profile-audit.fun.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "ok - {$message}\n";
};

$privateValues = [
    'nickname' => '春山书友',
    'avatar_changed' => true,
    'useremail' => 'reader@example.test',
    'usermobile' => '13800138000',
    'password' => 'never-log-this-password',
    'token' => 'never-log-this-token',
    'captcha' => 'never-log-this-code',
];
$profileJson = sh_member_profile_audit_json($privateValues);
$check(str_contains($profileJson, '春山书友') && str_contains($profileJson, 'avatar_changed'),
    'profile audit keeps only safe public fields and avatar-change state');
$check(!str_contains($profileJson, 'reader@example.test') && !str_contains($profileJson, '13800138000')
    && !str_contains($profileJson, 'never-log-this'), 'email, mobile, password, token, and captcha values are omitted');

$legacyProfileJson = sh_member_profile_audit_json([
    'identity_card_configured' => true,
    'legal_name_configured' => true,
    'payout_card_configured' => true,
    'payout_name_configured' => true,
    'bank_configured' => true,
    'phone_configured' => true,
    'email_configured' => true,
    'wechat_code_configured' => true,
    'bio_configured' => true,
    'qq_configured' => true,
    'idcard' => 'ID-CARD-MUST-NOT-APPEAR',
    'xingming' => 'LEGAL-NAME-MUST-NOT-APPEAR',
    'yh_ka' => 'PAYOUT-CARD-MUST-NOT-APPEAR',
    'yh_ming' => 'PAYOUT-NAME-MUST-NOT-APPEAR',
    'yh_hang' => 'BANK-MUST-NOT-APPEAR',
    'usermobile' => 'PHONE-MUST-NOT-APPEAR',
    'email' => 'EMAIL-MUST-NOT-APPEAR',
    'wximg' => '/sensitive/image/path-must-not-appear.png',
    'author_bio' => 'BIO-MUST-NOT-APPEAR',
    'qq' => 'QQ-MUST-NOT-APPEAR',
]);
$check(str_contains($legacyProfileJson, 'identity_card_configured')
    && str_contains($legacyProfileJson, 'wechat_code_configured')
    && str_contains($legacyProfileJson, 'qq_configured'),
    'legacy author profile audit keeps configured-state booleans');
$check(!preg_match('/ID-CARD-MUST-NOT-APPEAR|LEGAL-NAME-MUST-NOT-APPEAR|PAYOUT-CARD-MUST-NOT-APPEAR'
    . '|PAYOUT-NAME-MUST-NOT-APPEAR|BANK-MUST-NOT-APPEAR|PHONE-MUST-NOT-APPEAR|EMAIL-MUST-NOT-APPEAR|image\/path-must-not-appear'
    . '|BIO-MUST-NOT-APPEAR|QQ-MUST-NOT-APPEAR/', $legacyProfileJson),
    'identity, payout, contact, image path, bio, and QQ values never enter profile snapshots');

$securityJson = sh_member_profile_audit_json([
    'useremail_configured' => true,
    'usermobile_configured' => false,
    'password_changed' => true,
    'useremail' => 'reader@example.test',
    'usermobile' => '13800138000',
]);
$check(str_contains($securityJson, 'useremail_configured') && str_contains($securityJson, 'password_changed')
    && !str_contains($securityJson, 'reader@example.test') && !str_contains($securityJson, '13800138000'),
    'security audit snapshots keep booleans but no email or mobile values');

$profileHelper = file_get_contents($root . '/include/member-profile.fun.php');
$controller = file_get_contents($root . '/apps/home/controller/MemberController.php');
$check(is_string($profileHelper) && is_string($controller), 'profile write sources are available');
$writeAt = strpos($profileHelper, '$this->writeProfile($id, $ucode, $member, $nickname, $headpic);');
$appendAt = strpos($profileHelper, "'member.profile.update'");
$check($writeAt !== false && $appendAt !== false && $appendAt > $writeAt,
    'shared profile audit follows the successful profile write');
$check(strpos($profileHelper, 'UPDATE ay_content') === false
    && strpos($profileHelper, 'byline_count') === false
    && strpos($profileHelper, 'byline_sync_failed') === false,
    'profile saves neither write book bylines nor report a byline synchronization');
$securityStart = strpos($controller, 'if ($intent === \'security\')');
$securityEnd = strpos($controller, "sh_site_notice_success('安全设置已保存！'", $securityStart === false ? 0 : $securityStart);
$securityBlock = $securityStart !== false && $securityEnd !== false
    ? substr($controller, $securityStart, $securityEnd - $securityStart)
    : '';
$writePosition = strpos($securityBlock, 'if (!$dsql->amd(\'update ay_member set \'');
$auditPosition = strpos($securityBlock, 'sh_member_profile_audit_append(');
$check($writePosition !== false && $auditPosition !== false && $auditPosition > $writePosition,
    'security audit follows the successful primary write');
$check(strpos($securityBlock, "'legacy_member_web'") !== false
    && strpos($securityBlock, "\$auditChangedFields[]='password';") !== false,
    'security audit is tied to server identity and changed fields only');

$infoStart = strpos($controller, 'public function info()');
$infoEnd = strpos($controller, 'public function tpl(', $infoStart === false ? 0 : $infoStart);
$infoBlock = $infoStart !== false && $infoEnd !== false
    ? substr($controller, $infoStart, $infoEnd - $infoStart)
    : '';
$legacyWritePosition = strpos($infoBlock, '$profileWriteResult=$dsql->amd(');
$legacyAuditPosition = strpos($infoBlock, 'sh_member_profile_audit_append(');
$check($legacyWritePosition !== false && $legacyAuditPosition !== false
    && $legacyAuditPosition > $legacyWritePosition,
    'legacy author identity/payout audit follows the successful profile write');
$legacyAuditCallEnd = $legacyAuditPosition === false ? false : strpos($infoBlock, ');', $legacyAuditPosition);
$legacyAuditCall = $legacyAuditPosition === false || $legacyAuditCallEnd === false
    ? ''
    : substr($infoBlock, $legacyAuditPosition, $legacyAuditCallEnd - $legacyAuditPosition + 2);
$check(strpos($legacyAuditCall, "'legacy_member_web'") !== false
    && strpos($legacyAuditCall, "'member.profile.update'") !== false
    && strpos($legacyAuditCall, '$memberId') !== false && strpos($legacyAuditCall, '$uid') !== false
    && !preg_match('/\$(?:data|idcard|xingming|yh_ka|yh_hang|usermobile|email|wximg|author_bio|qq)\b/', $legacyAuditCall),
    'legacy audit passes server-derived IDs and sanitized snapshots, never submitted profile values');
$check(strpos($infoBlock, "'idcard' => 'identity_card'") !== false
    && strpos($infoBlock, "'yh_ka' => 'payout_card'") !== false
    && strpos($infoBlock, "'yh_ming' => 'payout_name'") !== false
    && strpos($infoBlock, "\$auditChangedFields[] = 'wechat_code';") !== false,
    'legacy changed-field audit uses safe semantic field names');

fwrite(STDOUT, "PASS: member profile audit static checks\n");
