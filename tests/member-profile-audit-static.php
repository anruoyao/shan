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

fwrite(STDOUT, "PASS: member profile audit static checks\n");
