<?php
declare(strict_types=1);

// Static web contract checks for the public profile/security split.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $body = file_get_contents($root . '/' . $relative);
    if (!is_string($body)) {
        throw new RuntimeException('无法读取 ' . $relative);
    }
    return str_replace("\r\n", "\n", $body);
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "ok - {$message}\n";
};
$contains = static function (string $body, string $needle, string $message) use ($check): void {
    $check(strpos($body, $needle) !== false, $message);
};
$absent = static function (string $body, string $needle, string $message) use ($check): void {
    $check(strpos($body, $needle) === false, $message);
};

$controller = $read('apps/home/controller/MemberController.php');
$profileStart = strpos($controller, "    // 用户修改\n");
$profileEnd = strpos($controller, "    // 退出登录\n", $profileStart === false ? 0 : $profileStart);
$infoStart = strpos($controller, "    public function info()\n");
$infoEnd = strpos($controller, '    public function tpl(', $infoStart === false ? 0 : $infoStart);
$check($profileStart !== false && $profileEnd !== false && $profileEnd > $profileStart, 'umodify controller segment is present');
$check($infoStart !== false && $infoEnd !== false && $infoEnd > $infoStart, 'info controller segment is present');
$umodify = substr($controller, $profileStart, $profileEnd - $profileStart);
$info = substr($controller, $infoStart, $infoEnd - $infoStart);

$contains($controller, "require_once ROOT_PATH . '/include/member-profile.fun.php';", 'web controller loads the shared profile helper');
$contains($umodify, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'GET\') === \'POST\')', 'umodify only mutates on POST');
$contains($umodify, "header('Cache-Control: private, no-store');", 'umodify marks private data as non-cacheable');
$contains($umodify, "header('Vary: Cookie');", 'umodify varies private pages by session cookie');
$contains($umodify, '5*1024*1024+65536', 'umodify rejects oversized multipart bodies');
$contains($umodify, 'author_require_csrf();', 'umodify enforces the author CSRF token');
$contains($umodify, '$dsql->query($sql,\'master\',null,true)', 'umodify primary reads use the master connection');
$contains($umodify, 'select autologin,useremail,usermobile from ay_member where id=$memberId and ucode=$uid limit 1', 'autologin and safe security-state snapshot use the bound member identity');
$absent($umodify, '$this->model->checkUsername', 'security uniqueness checks do not use a replica-backed model read');
$contains($umodify, "http_response_code(503);", 'primary read failures use a generic 503 response');
$contains($umodify, 'if ($intent === \'profile\')', 'umodify has a discrete public profile intent');
$contains($umodify, 'if ($intent === \'security\')', 'umodify has a discrete security intent');
$contains($umodify, '$_FILES[\'avatar\']', 'profile intent consumes the native avatar file field');
$contains($umodify, 'sh_member_profile_update($memberId,$uid,$nickname,$avatar)', 'profile intent delegates writes to the shared helper');
$absent(strtolower($read('include/member-profile.fun.php')), 'ay_content', 'shared nickname and avatar storage does not access the works table');
$contains($umodify, '$nickname=$nickname===\'\'?null:$nickname;', 'blank public nickname is an unchanged value');
$absent($umodify, '$_FILES[\'headpic\']', 'public profile intent does not accept the legacy headpic field');
$absent($umodify, 'uf($headpic', 'public profile intent does not use the legacy avatar writer');
$absent($umodify, 'update ay_content set author=', 'umodify does not perform a broad byline update');
$contains($umodify, 'author_sql_text($useremail)', 'security email writes use SQL-safe text literals');
$contains($umodify, 'author_sql_text($usermobile)', 'security mobile writes use SQL-safe text literals');
$contains($umodify, "'legacy_member_web'", 'security audit is attributed to the server-side member session');
$writePosition = strpos($umodify, 'if (!$dsql->amd(\'update ay_member set \'');
$auditPosition = strpos($umodify, 'sh_member_profile_audit_append(');
$check($writePosition !== false && $auditPosition !== false && $auditPosition > $writePosition,
    'security audit append follows the successful primary write');
$contains($umodify, "\$auditChangedFields[]='password';", 'security audit records only the changed password field name');
$contains($umodify, "\$auditAfter['password_changed']=true;", 'security audit records only a password-changed boolean');

$contains($info, 'author_require_csrf();', 'author info keeps CSRF protection');
$contains($info, "header('Cache-Control: private, no-store');", 'author info marks private data as non-cacheable');
$contains($info, "header('Vary: Cookie');", 'author info varies private pages by session cookie');
$absent($info, '$_FILES[\'headpic\']', 'author info no longer consumes a public avatar upload');
$absent($info, 'uf($headpic', 'author info no longer writes headpic through the legacy uploader');
$absent($info, 'update ay_content set author=', 'author info no longer updates all work bylines');
$absent($info, '\'nickname\' => $nickname', 'author info no longer writes the public nickname');

foreach (['include/member/pc/umodify.html', 'include/member/wap/umodify.html'] as $template) {
    $body = $read($template);
    $contains($body, 'name="author_csrf_token"', "$template keeps the CSRF hidden field");
    $contains($body, 'name="intent" value="profile"', "$template has the profile intent");
    $contains($body, 'name="intent" value="security"', "$template has the security intent");
    $contains($body, 'name="avatar"', "$template uses the avatar field");
    $contains($body, 'name="useremail"', "$template keeps email in the security form");
    $contains($body, 'name="usermobile"', "$template keeps mobile in the security form");
    $contains($body, '修改昵称不会改变已发布或已保存作品的署名。', "$template distinguishes profile nickname from a stored byline");
    $absent($body, 'name="headpic"', "$template removes the legacy public headpic field");
}
$infoTemplate = $read('include/member/pc/info.html');
$contains($infoTemplate, "pbcode('member','umodify')", 'author info links to the public profile editor');
$absent($infoTemplate, 'name="nickname"', 'author info has no public nickname input');
$absent($infoTemplate, 'name="headpic"', 'author info has no public avatar input');
$pbcode = $read('include/pbcode.fun.php');
$contains($pbcode, 'uploads/media/avatars/[0-9]{4}', 'avatar CDN bypass is limited to the canonical media path');
$absent($pbcode, "str_starts_with(\$img,'uploads/media/avatars/')", 'avatar CDN bypass does not trust an arbitrary path prefix');

fwrite(STDOUT, "PASS: member profile web static contract\n");
