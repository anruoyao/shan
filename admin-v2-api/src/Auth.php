<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class Auth
{
    private const DUMMY_PASSWORD_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    public function __construct(private PDO $db, private Audit $audit, private Rbac $rbac)
    {
    }

    public static function hashPassword(string $password): string
    {
        if (strlen($password) < 14 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new HttpException(422, '密码必须为 14 至 72 字节且不能包含空字符。');
        }
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function login(string $username, string $password): array
    {
        $username = trim($username);
        if ($username === '' || strlen($username) > 64 || $password === '' || strlen($password) > 4096) {
            throw new HttpException(401, '账号或密码不正确。');
        }
        $ip = self::clientIp();
        $usernameHash = hash('sha256', mb_strtolower($username, 'UTF-8'));
        $throttle = $this->db->prepare(
            'SELECT COUNT(*) FROM ay_v2_login_attempts
             WHERE username_hash = :username_hash AND ip_address = :ip
               AND succeeded = 0 AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 15 MINUTE)'
        );
        $throttle->execute(['username_hash' => $usernameHash, 'ip' => $ip]);
        $ipThrottle = $this->db->prepare(
            'SELECT COUNT(*) FROM ay_v2_login_attempts
             WHERE ip_address = :ip AND succeeded = 0
               AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 15 MINUTE)'
        );
        $ipThrottle->execute(['ip' => $ip]);
        if ((int) $throttle->fetchColumn() >= 5 || (int) $ipThrottle->fetchColumn() >= 20) {
            // Do not persist/audit already-throttled requests: that would turn the limiter into a write amplifier.
            throw new HttpException(429, '登录失败次数过多，请 15 分钟后再试。');
        }

        // Capture a lifecycle marker before waiting for the account-row lock. If
        // an administrator revokes sessions while this login is in flight, the
        // locked re-read below sees a newer marker and refuses to mint a token.
        $versionQuery = $this->db->prepare(
            'SELECT password_hash, updated_at FROM ay_v2_users WHERE username = :username LIMIT 1'
        );
        $versionQuery->execute(['username' => $username]);
        $observedAccount = $versionQuery->fetch();
        $observedVersion = $observedAccount ? (string) $observedAccount['updated_at'] : null;
        $observedPasswordHash = $observedAccount ? (string) $observedAccount['password_hash'] : null;
        $passwordMatches = password_verify(
            $password,
            $observedPasswordHash ?? self::DUMMY_PASSWORD_HASH
        );

        $this->db->beginTransaction();
        try {
            // Account lifecycle operations lock this row before changing active
            // state/revoking tokens. Holding the same lock through token insert
            // prevents a racing login from creating a token after revocation.
            $query = $this->db->prepare(
                'SELECT id, username, display_name, email, password_hash, legacy_member_ucode, active, updated_at
                 FROM ay_v2_users WHERE username = :username LIMIT 1 FOR UPDATE'
            );
            $query->execute(['username' => $username]);
            $account = $query->fetch();
            $currentVersion = $account ? (string) $account['updated_at'] : null;
            $lifecycleChanged = $observedVersion !== $currentVersion;
            $hashUnchanged = $account && $observedPasswordHash !== null
                && hash_equals($observedPasswordHash, (string) $account['password_hash']);
            $valid = $account && (int) $account['active'] === 1 && $passwordMatches && $hashUnchanged && !$lifecycleChanged;
            if (!$valid) {
                // Bad credentials can be distributed across many IPs; release the
                // account row before writing throttling/audit records so failures
                // cannot serialize all requests for a targeted username.
                $this->db->commit();
                $this->recordAttempt($username, false);
                $this->audit->append([
                    'actor_type' => 'anonymous', 'actor_label' => '登录失败请求', 'action' => 'auth.login.failed',
                    'object_type' => 'admin_account', 'source' => 'admin_v2', 'result' => 'denied',
                    'description' => '后台登录未成功（账号不存在、密码错误或账号已停用）。',
                    'detail' => ['identity_sha256' => $usernameHash],
                ]);
                throw new HttpException(401, '账号或密码不正确。');
            }

            $token = bin2hex(random_bytes(32));
            $ttl = max(900, min(43200, (int) (getenv('ADMIN_V2_TOKEN_TTL') ?: 28800)));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $expires = $now->modify('+' . $ttl . ' seconds')->format('Y-m-d H:i:s.u');
            $roles = $this->rbac->rolesFor((int) $account['id']);
            $insert = $this->db->prepare(
                'INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
                 VALUES (:user_id, :token_hash, UTC_TIMESTAMP(6), :expires_at)'
            );
            $insert->execute([
                'user_id' => (int) $account['id'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expires,
            ]);
            $this->recordAttempt($username, true);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $account['id'], 'actor_label' => $account['display_name'],
                'actor_roles' => array_column($roles, 'code'), 'action' => 'auth.login.succeeded',
                'object_type' => 'admin_account', 'object_id' => (string) $account['id'],
                'object_label' => $account['display_name'], 'source' => 'admin_v2', 'result' => 'success',
                'description' => "管理员「{$account['display_name']}」登录新后台。",
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return ['token' => $token, 'expiresAt' => $expires];
    }

    public function authenticate(): array
    {
        $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($header, 'Bearer ') === 0) {
            $header = trim(substr($header, 7));
        }
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $header)) {
            throw new HttpException(401, '请先登录新后台。');
        }
        $statement = $this->db->prepare(
            'SELECT u.id, u.username, u.display_name, u.email, u.legacy_member_ucode
             FROM ay_v2_tokens t INNER JOIN ay_v2_users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.revoked_at IS NULL
               AND t.expires_at > UTC_TIMESTAMP(6) AND u.active = 1 LIMIT 1'
        );
        $statement->execute(['token_hash' => hash('sha256', $header)]);
        $user = $statement->fetch();
        if (!$user) {
            throw new HttpException(401, '登录已失效，请重新登录。');
        }
        $touch = $this->db->prepare(
            'UPDATE ay_v2_tokens SET last_used_at = UTC_TIMESTAMP(6)
             WHERE token_hash = :hash AND (last_used_at IS NULL OR last_used_at <= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 MINUTE))'
        );
        $touch->execute(['hash' => hash('sha256', $header)]);
        $user['roles'] = $this->rbac->rolesFor((int) $user['id']);
        $user['permissions'] = $this->rbac->permissionCodes((int) $user['id']);
        $user['_token_hash'] = hash('sha256', $header);
        return $user;
    }

    public function logout(array $user): void
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('UPDATE ay_v2_tokens SET revoked_at = UTC_TIMESTAMP(6) WHERE token_hash = :hash AND revoked_at IS NULL');
            $statement->execute(['hash' => $user['_token_hash']]);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $user['id'], 'actor_label' => $user['display_name'],
                'actor_roles' => array_column($user['roles'], 'code'), 'action' => 'auth.logout',
                'object_type' => 'admin_account', 'object_id' => (string) $user['id'], 'object_label' => $user['display_name'],
                'source' => 'admin_v2', 'result' => 'success', 'description' => "管理员「{$user['display_name']}」退出新后台。",
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function profile(array $user): array
    {
        return [
            'userId' => (int) $user['id'],
            'userName' => (string) $user['username'],
            'nickName' => (string) $user['display_name'],
            'email' => (string) $user['email'],
            'roles' => array_column($user['roles'], 'code'),
            'buttons' => $user['permissions'],
        ];
    }

    private function recordAttempt(string $username, bool $succeeded): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO ay_v2_login_attempts (username_hash, ip_address, succeeded, attempted_at)
             VALUES (:username_hash, :ip, :succeeded, UTC_TIMESTAMP(6))'
        );
        $statement->execute([
            'username_hash' => hash('sha256', mb_strtolower(trim($username), 'UTF-8')),
            'ip' => self::clientIp(),
            'succeeded' => $succeeded ? 1 : 0,
        ]);
    }

    private static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
}
