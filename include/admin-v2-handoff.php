<?php
declare(strict_types=1);

/** Old-console side of the same-origin, opt-in login handoff. No V2 application credentials. */
final class ShanAdminHandoff
{
    public const FAMILY = '__Host-ShanAdminLink';
    public const PASS = '__Host-ShanAdminPass';

    public static function sameHost(): bool
    {
        $origin = (string) getenv('ADMIN_V2_BRIDGE_ORIGIN');
        return getenv('ADMIN_V2_BRIDGE_ENABLED') === '1'
            && preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
            && $origin === 'https://' . ($_SERVER['HTTP_HOST'] ?? '')
            && in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true);
    }

    public static function sameOriginPost(): bool
    {
        return self::sameHost() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && ($_SERVER['HTTP_ORIGIN'] ?? '') === getenv('ADMIN_V2_BRIDGE_ORIGIN')
            && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'same-origin';
    }

    public static function cookie(string $key, string $value, int $expires): void
    {
        setcookie($key, $value, ['expires' => $expires, 'path' => '/', 'secure' => true,
            'httponly' => true, 'samesite' => 'Strict']);
    }

    private static function issuer(): PDO
    {
        $dsn = (string) getenv('ADMIN_V2_ISSUER_DSN');
        $user = (string) getenv('ADMIN_V2_ISSUER_USER');
        if (strpos($dsn, 'mysql:') !== 0 || $user === '' || $user === getenv('ADMIN_V2_DB_USER')) {
            throw new RuntimeException('未配置交接专用连接。');
        }
        return new PDO($dsn, $user, (string) getenv('ADMIN_V2_ISSUER_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 2,
        ]);
    }

    /** Never called from the legacy auto-login/URL compatibility path. */
    public static function afterLogin($model): void
    {
        if (!self::sameOriginPost()) {
            return;
        }
        self::logout();
        try {
            $code = (string) ($_SESSION['ucode'] ?? '');
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', $code)) {
                return;
            }
            $account = $model->getUserInfo($code);
            if (!$account || (string) $account->id !== (string) $_SESSION['id']) {
                return;
            }
            $family = bin2hex(random_bytes(32));
            $insert = self::issuer()->prepare('INSERT INTO ay_v2_handoffs
                (family_hash, legacy_id, legacy_ucode, login_count, issued_at, valid_until)
                VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)+INTERVAL 8 HOUR)');
            $insert->execute([hash('sha256', $family), $account->id, $code, $account->login_count]);
            $_SESSION['shan_v2_family'] = $family;
            $_SESSION['shan_v2_confirm'] = bin2hex(random_bytes(24));
        } catch (Throwable $e) {
            error_log('V2 handoff registration unavailable: ' . get_class($e));
        }
    }

    public static function enter(string $id, string $code): bool
    {
        $family = $_SESSION['shan_v2_family'] ?? '';
        $csrf = $_SESSION['shan_v2_confirm'] ?? '';
        if (!self::sameOriginPost() || !is_string($family) || strlen($family) !== 64 || !is_string($csrf)
            || strlen($csrf) !== 48 || !is_string($_POST['confirm'] ?? null) || !hash_equals($csrf, $_POST['confirm'])) {
            return false;
        }
        return self::issue($id, $code);
    }

    /** Called in the same request as the normal form login, after the session ID rotated. */
    public static function afterPassword(): bool
    {
        if (!self::sameOriginPost() || empty($_SESSION['shan_v2_family']) || empty($_SESSION['shan_v2_confirm'])) {
            return false;
        }
        return self::issue((string) $_SESSION['id'], (string) $_SESSION['ucode']);
    }

    private static function issue(string $id, string $code): bool
    {
        $family = $_SESSION['shan_v2_family'];
        try {
            $_SESSION['shan_v2_confirm'] = bin2hex(random_bytes(24));
            $pass = bin2hex(random_bytes(32));
            $set = self::issuer()->prepare('UPDATE ay_v2_handoffs SET pass_hash=?, pass_until=UTC_TIMESTAMP(6)+INTERVAL 60 SECOND
                WHERE family_hash=? AND legacy_id=? AND legacy_ucode=? AND revoked_at IS NULL AND valid_until>UTC_TIMESTAMP(6)');
            $set->execute([hash('sha256', $pass), hash('sha256', $family), $id, $code]);
            if ($set->rowCount() !== 1 || headers_sent()) {
                return false;
            }
            self::cookie(self::FAMILY, $family, 0);
            self::cookie(self::PASS, $pass, time() + 60);
            return true;
        } catch (Throwable $e) {
            error_log('V2 handoff issuance unavailable: ' . get_class($e));
            return false;
        }
    }

    public static function logout(): void
    {
        $family = $_SESSION['shan_v2_family'] ?? null;
        unset($_SESSION['shan_v2_family'], $_SESSION['shan_v2_confirm']);
        if (!is_string($family) || strlen($family) !== 64) {
            return;
        }
        self::cookie(self::PASS, '', 1);
        self::cookie(self::FAMILY, '', 1);
        self::revoke('family_hash', hash('sha256', $family));
    }

    public static function accountChanged(string $code): void
    {
        if (getenv('ADMIN_V2_BRIDGE_ENABLED') === '1' && preg_match('/^[1-9][0-9]{0,17}$/D', $code)) {
            self::revoke('legacy_ucode', $code);
        }
    }

    private static function revoke(string $column, string $value): void
    {
        try {
            self::issuer()->prepare("UPDATE ay_v2_handoffs SET revoked_at=UTC_TIMESTAMP(6), pass_hash=NULL
                WHERE $column=? AND revoked_at IS NULL")->execute([$value]);
        } catch (Throwable $e) {
            error_log('V2 handoff revocation unavailable: ' . get_class($e));
        }
    }
}
