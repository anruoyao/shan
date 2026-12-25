<?php
declare(strict_types=1);

// DB-free authentication audit contract checks.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/include/member/include/member-auth-audit.fun.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "ok - {$message}\n";
};

$safe = sh_member_auth_audit_detail([
    'approval_pending' => true,
    'reason' => 'bad_password',
    'username' => 'do-not-log',
    'email' => 'reader@example.test',
    'password' => 'never-log-this-password',
    'token' => 'never-log-this-token',
]);
$check(
    $safe === ['approval_pending' => true, 'reason' => 'bad_password'],
    'Authentication audit detail keeps only approval state and fixed reason categories.'
);
$check(
    sh_member_auth_audit_detail(['approval_pending' => 'yes', 'reason' => 'reader@example.test']) === [],
    'Authentication audit detail rejects user-controlled values and wrong types.'
);
$check(
    sh_member_auth_audit_detail(['reason' => 'login_disabled']) === ['reason' => 'login_disabled']
        && sh_member_auth_audit_detail(['reason' => 'captcha_missing']) === ['reason' => 'captcha_missing']
        && sh_member_auth_audit_detail(['reason' => 'captcha_invalid']) === ['reason' => 'captcha_invalid']
        && sh_member_auth_audit_detail(['reason' => 'username_missing']) === ['reason' => 'username_missing']
        && sh_member_auth_audit_detail(['reason' => 'password_missing']) === ['reason' => 'password_missing'],
    'Authentication audit detail accepts only the fixed pre-query denial categories.'
);

$helperSource = file_get_contents($root . '/include/member/include/member-auth-audit.fun.php');
$actionAllowlistStart = strpos($helperSource, '|| !in_array($action, [');
$actionAllowlistEnd = strpos($helperSource, '], true)', $actionAllowlistStart === false ? 0 : $actionAllowlistStart);
$actionAllowlist = $actionAllowlistStart !== false && $actionAllowlistEnd !== false
    ? substr($helperSource, $actionAllowlistStart, $actionAllowlistEnd - $actionAllowlistStart)
    : '';
$check(
    $actionAllowlist !== ''
        && strpos($actionAllowlist, "'auth.login.succeeded'") !== false
        && strpos($actionAllowlist, "'auth.logout.succeeded'") !== false
        && strpos($actionAllowlist, "'auth.login.denied'") !== false
        && strpos($actionAllowlist, "'member.registered'") !== false,
    'Authentication helper has an explicit action allowlist.'
);
$check(
    strpos($helperSource, "'user_agent' => ''") !== false
        && strpos($helperSource, "'password' =>") === false
        && strpos($helperSource, "'token' =>") === false,
    'Authentication events never copy passwords, tokens, or request user-agent data.'
);

$source = file_get_contents($root . '/apps/home/controller/MemberController.php');
$check(strpos($source, "require_once ROOT_PATH . '/include/member/include/member-auth-audit.fun.php';") !== false, 'Web member controller loads the authentication audit helper.');

$loginStart = strpos($source, 'public function login()');
$loginEnd = strpos($source, 'private function readerLoginRequired()', $loginStart === false ? 0 : $loginStart);
$loginBlock = $loginStart !== false && $loginEnd !== false ? substr($source, $loginStart, $loginEnd - $loginStart) : '';
$loginGate = strpos($loginBlock, 'if (! ! $login=$this->model->login(');
$inactiveGate = strpos($loginBlock, 'if (! $login->status)', $loginGate === false ? 0 : $loginGate);
$sessionBind = strpos($loginBlock, 'session(\'pboot_ucode\', $login->ucode)', $inactiveGate === false ? 0 : $inactiveGate);
$loginAudit = strpos($loginBlock, "'auth.login.succeeded'", $sessionBind === false ? 0 : $sessionBind);
$loginSuccess = strpos($loginBlock, '$x=\'登录成功！\'', $loginAudit === false ? 0 : $loginAudit);
$check(
    $loginGate !== false && $inactiveGate !== false && $sessionBind !== false && $loginAudit !== false && $loginSuccess !== false
        && $loginGate < $inactiveGate && $inactiveGate < $sessionBind && $sessionBind < $loginAudit && $loginAudit < $loginSuccess,
    'Web login audit follows the active-account gate and session binding, before success response.'
);
$check(
    strpos($loginBlock, 'sh_member_auth_audit_append(') !== false
        && strpos($loginBlock, "'legacy_member_web'") !== false
        && strpos($loginBlock, "'auth.login.succeeded'") !== false,
    'Web login audit uses the fixed legacy source and success action.'
);
$check(
    substr_count($loginBlock, "'auth.login.denied'") >= 8
        && strpos($loginBlock, "'reason' => 'login_disabled'") !== false
        && strpos($loginBlock, "'reason' => 'captcha_missing'") !== false
        && strpos($loginBlock, "'reason' => 'captcha_invalid'") !== false
        && strpos($loginBlock, "'reason' => 'username_missing'") !== false
        && strpos($loginBlock, "'reason' => 'password_missing'") !== false
        && strpos($loginBlock, "'reason' => 'account_missing'") !== false
        && strpos($loginBlock, "'reason' => 'inactive'") !== false
        && strpos($loginBlock, "'reason' => 'bad_password'") !== false,
    'Web login records only fixed denial categories for every pre-query and credential/status rejection branch.'
);

$logoutStart = strpos($source, 'public function logout()');
$logoutEnd = strpos($source, 'public function upload()', $logoutStart === false ? 0 : $logoutStart);
$logoutBlock = $logoutStart !== false && $logoutEnd !== false ? substr($source, $logoutStart, $logoutEnd - $logoutStart) : '';
$captureId = strpos($logoutBlock, '$memberId = (int) session(\'pboot_uid\')');
$captureUcode = strpos($logoutBlock, '$ucode = (int) session(\'pboot_ucode\')');
$clear = strpos($logoutBlock, '$this->clearMemberSession()', max($captureId, $captureUcode));
$logoutAudit = strpos($logoutBlock, "'auth.logout.succeeded'", $clear === false ? 0 : $clear);
$check(
    $captureId !== false && $captureUcode !== false && $clear !== false && $logoutAudit !== false
        && $captureId < $clear && $captureUcode < $clear && $clear < $logoutAudit,
    'Web logout captures server identity before clearing the session and audits afterward.'
);

$check(
    strpos($loginBlock, '$_POST[\'password\']') === false
        && strpos($loginBlock, "'password' =>") === false
        && strpos($logoutBlock, 'HTTP_REFERER') !== false,
    'Authentication audit calls do not pass passwords; redirect referer remains outside audit details.'
);

echo "PASS: member authentication audit static checks\n";
