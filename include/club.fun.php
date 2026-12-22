<?php
declare(strict_types=1);

use app\home\model\ClubException;
use app\home\model\ClubModel;
use core\basic\Config;

function sh_club_config(): array
{
    static $settings;
    if ($settings !== null) {
        return $settings;
    }

    $file = dirname(__DIR__) . '/config/club.php';
    if (!is_file($file)) {
        return $settings = [];
    }
    try {
        $config = require $file;
        return $settings = is_array($config) ? $config : [];
    } catch (Throwable $error) {
        error_log('club: invalid site settings (' . get_class($error) . ')');
        return $settings = [];
    }
}

function sh_club_mode(): string
{
    $mode = sh_club_config()['club_mode'] ?? 'off';
    return in_array($mode, ['pilot', 'public'], true) ? $mode : 'off';
}

function sh_club_write_enabled(): bool
{
    return sh_club_mode() !== 'off' && (sh_club_config()['club_write_enabled'] ?? false) === true;
}

function sh_club_is_pilot_member(int $memberId): bool
{
    $ids = sh_club_config()['club_pilot_member_ids'] ?? [];
    return $memberId > 0 && is_array($ids) && in_array($memberId, $ids, true);
}

function sh_club_model(): ClubModel
{
    static $model;
    if ($model !== null) {
        return $model;
    }

    $config = Config::get('database');
    if (!is_array($config) || ($config['prefix'] ?? '') !== 'ay_'
        || !in_array($config['type'] ?? '', ['mysqli', 'pdo_mysql'], true)) {
        throw new ClubException('书友圈数据库配置未就绪。', 503);
    }
    try {
        $db = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['dbname']),
            $config['user'],
            $config['passwd'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            ]
        );
        $db->exec("SET time_zone = '+08:00'");
        return $model = new ClubModel($db);
    } catch (PDOException $error) {
        error_log('club: database unavailable (SQLSTATE ' . $error->getCode() . ')');
        throw new ClubException('书友圈暂时不可用，请稍后再试。', 503);
    }
}

function sh_club_positive_id(mixed $value): int
{
    if (is_int($value)) {
        return max(0, $value);
    }
    if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,18}\z/D', $value)) {
        return 0;
    }
    $id = (int) $value;
    return (string) $id === $value ? $id : 0;
}

/** Called only after the existing site password and account checks succeed. */
function sh_club_confirm_password_login(mixed $memberId, mixed $memberCode): void
{
    unset($_SESSION['sh_club_auth']);
    unset($_SESSION['sh_club_auth_blocked']);
    $id = sh_club_positive_id($memberId);
    $ucode = sh_club_positive_id($memberCode);
    if (!$id || !$ucode || $id !== sh_club_positive_id($_SESSION['pboot_uid'] ?? null)
        || $ucode !== sh_club_positive_id($_SESSION['pboot_ucode'] ?? null)
        || session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
        return;
    }

    // The back office shares this PHP session and binds its own login to the session ID.
    // Carry forward only a binding already valid for that independent admin login.
    $adminId = sh_club_positive_id($_SESSION['id'] ?? null);
    $adminSid = $_SESSION['sid'] ?? null;
    $keepAdmin = $adminId > 0 && ($_SESSION['M'] ?? null) === 'admin' && is_string($adminSid)
        && hash_equals(encrypt_string(session_id() . $adminId), $adminSid);
    if (!session_regenerate_id(true)) {
        return;
    }
    if ($keepAdmin) {
        $_SESSION['sid'] = encrypt_string(session_id() . $adminId);
    }
    try {
        $_SESSION['sh_club_auth'] = ['id' => $id, 'ucode' => $ucode, 'csrf' => bin2hex(random_bytes(32))];
    } catch (\Random\RandomException) {
        error_log('club: could not create password session proof');
    }
}

/** Revoke community proof after logout, account switching, or non-password sync. */
function sh_club_revoke_auth(): void
{
    unset($_SESSION['sh_club_auth']);
    $_SESSION['sh_club_auth_blocked'] = true;
}

/**
 * Upgrade an already valid main-site member session without forcing a second
 * login. This is deliberately limited to an authoritative active registered
 * member row; sessions explicitly revoked by logout, bridge, or social login
 * are not eligible for adoption.
 */
function sh_club_adopt_existing_login(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE || ($_SESSION['sh_club_auth_blocked'] ?? false) === true) {
        return null;
    }
    $id = sh_club_positive_id($_SESSION['pboot_uid'] ?? null);
    $ucode = sh_club_positive_id($_SESSION['pboot_ucode'] ?? null);
    if (!$id || !$ucode || !is_string($_SESSION['pboot_username'] ?? null)
        || trim($_SESSION['pboot_username']) === '') {
        return null;
    }
    try {
        $member = sh_club_model()->member($id, $ucode);
        if ($member === null) {
            return null;
        }
        $_SESSION['sh_club_auth'] = [
            'id' => $id,
            'ucode' => $ucode,
            'csrf' => bin2hex(random_bytes(32)),
        ];
        return $_SESSION['sh_club_auth'];
    } catch (Throwable $error) {
        error_log('club: existing login adoption unavailable (' . get_class($error) . ')');
        return null;
    }
}

/** Read the proof issued at login or by a verified existing main-site session. */
function sh_club_principal(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (headers_sent() || empty($_COOKIE[session_name()]) || !session_start()) {
            return null;
        }
    }
    $proof = $_SESSION['sh_club_auth'] ?? null;
    if (!is_array($proof)) {
        return null;
    }
    $id = sh_club_positive_id($_SESSION['pboot_uid'] ?? null);
    $code = sh_club_positive_id($_SESSION['pboot_ucode'] ?? null);
    if (!$id || !$code || ($proof['id'] ?? null) !== $id || ($proof['ucode'] ?? null) !== $code
        || !is_string($proof['csrf'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $proof['csrf'])) {
        sh_club_revoke_auth();
        return null;
    }
    return $proof;
}

function sh_club_viewer(ClubModel $model): ?array
{
    $proof = sh_club_principal();
    if ($proof === null) {
        return null;
    }
    $member = $model->member($proof['id'], $proof['ucode']);
    if ($member === null) {
        sh_club_revoke_auth();
    }
    return $member;
}

function sh_club_csrf(int $memberId): string
{
    $proof = sh_club_principal();
    return $proof !== null && $proof['id'] === $memberId ? $proof['csrf'] : '';
}

function sh_club_csrf_valid(int $memberId, mixed $token): bool
{
    $expected = sh_club_csrf($memberId);
    return $expected !== '' && is_string($token) && strlen($token) === 64 && hash_equals($expected, $token);
}

function sh_club_show_entry(): bool
{
    $mode = sh_club_mode();
    if ($mode !== 'pilot') {
        return $mode === 'public';
    }
    try {
        $proof = sh_club_principal();
        return $proof !== null && sh_club_is_pilot_member($proof['id'])
            && sh_club_viewer(sh_club_model()) !== null;
    } catch (Throwable $error) {
        error_log('club: pilot navigation unavailable (' . get_class($error) . ')');
        return false;
    } finally {
        // The pilot link is personalized; set this after any session cache headers.
        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
        }
    }
}

function sh_club_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sh_club_book_url(int $id, int $scode): string
{
    // The same dynamic detail route as pbcode('book'), without querying each card again.
    return $id > 0 && $scode >= 0 ? pcbase() . '?pbcode/contents/' . $scode . '/' . $id . '.html' : '';
}

function sh_club_profile_url(int $ucode): string
{
    return $ucode > 0 ? rtrim(wapbase('all'), '/') . '/?pbcode/profile/user/' . $ucode . '/' : '';
}

function sh_club_image_url(string $raw): string
{
    $value = trim(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'));
    if ($value === '' || strlen($value) > 2048 || preg_match('~[\x00-\x20\x7f\\\\]~', $value)) {
        return '';
    }
    if (preg_match('~\A/?uploads/club/([0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif))\z~D', $value, $match)) {
        return pcbase() . 'club/media/' . $match[1];
    }
    if (preg_match('~\A/?(?:uploads/|static/upload/)[a-zA-Z0-9_./-]+\z~D', $value)
        && !preg_match('~//|(?:^|/)\.{1,2}(?:/|$)~', $value)
        && preg_match('~\.(?:gif|jpe?g|png|webp|avif)\z~iD', $value)) {
        return pcbase() . ltrim($value, '/');
    }
    $url = parse_url($value);
    if (!$url || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
        || empty($url['host']) || isset($url['user']) || isset($url['pass'])) {
        return '';
    }
    return $value;
}

function sh_club_request_path(): string
{
    // The Nginx internal rewrite carries the original path in the first
    // __club_path argument; direct callers fall back to the normal URI.
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    if (preg_match('~(?:^|&)__club_path=([^&]*)~', $query, $match)) {
        return rawurldecode($match[1]);
    }
    return explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
}

function sh_club_is_return_path(string $path): bool
{
    return preg_match(
        '~\A/club/(?:|new/|notifications/|t/[1-9][0-9]{0,18}/(?:edit/|repost/)?|(?:r|reposts)/[1-9][0-9]{0,18}/)\z~D',
        $path,
    ) === 1;
}

/** The normal login validates the return URL first; narrow it to this site's community. */
function sh_club_is_login_return(string $returnUrl): bool
{
    $parts = parse_url($returnUrl);
    return $parts && sh_club_is_return_path($parts['path'] ?? '')
        && !isset($parts['query']) && !isset($parts['fragment'])
        && ($origin = sh_member_auth_origin($parts)) !== ''
        && $origin === sh_member_auth_origin(parse_url(get_http_url()) ?: []);
}

function sh_club_requires_password(string $returnUrl): bool
{
    if (sh_club_mode() === 'off' || !sh_club_is_login_return($returnUrl)) {
        return false;
    }
    if (sh_club_principal() === null) {
        sh_club_adopt_existing_login();
    }
    return sh_club_principal() === null;
}

function sh_club_login_url(string $canonicalPath): string
{
    require_once __DIR__ . '/member/include/auth-dialog.fun.php';
    // A partial deployment must not break public reading or a rejected guest request.
    if (!function_exists('sh_member_auth_login_url')) {
        return '';
    }
    $returnUrl = sh_member_auth_return_url(sh_club_is_return_path($canonicalPath) ? $canonicalPath : '/club/');
    if (!sh_club_is_login_return($returnUrl)) {
        return '';
    }
    $loginUrl = sh_member_auth_login_url($returnUrl);
    return sh_member_auth_origin(parse_url($loginUrl) ?: []) === sh_member_auth_origin(parse_url($returnUrl)) ? $loginUrl : '';
}
