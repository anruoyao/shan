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

    private function requireAttemptsAvailable(string $username): string
    {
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
        return $usernameHash;
    }

    public function login(string $username, string $password): array
    {
        if ($this->rbac->identity?->unified) {
            throw new HttpException(410, '登录入口已更新，请刷新后使用原后台账号登录。');
        }
        $username = trim($username);
        if ($username === '' || strlen($username) > 64 || $password === '' || strlen($password) > 4096) {
            throw new HttpException(401, '账号或密码不正确。');
        }
        $usernameHash = $this->requireAttemptsAvailable($username);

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
            // A bound login must prove the current legacy session, even if the bridge is offline.
            if ($valid && $this->rbac->identity?->linked((int) $account['id'])) {
                $valid = false;
            }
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
        $linked = $this->rbac->identity?->unified ? '1' : ($this->rbac->identity
            ? 'EXISTS(SELECT 1 FROM ay_v2_admin_links l WHERE l.user_id=u.id)' : '0');
        $statement = $this->db->prepare(
            'SELECT u.id, u.username, u.display_name, u.email, u.legacy_member_ucode, ' . $linked . ' AS linked
             FROM ay_v2_tokens t INNER JOIN ay_v2_users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.revoked_at IS NULL
               AND t.expires_at > UTC_TIMESTAMP(6) AND u.active = 1 LIMIT 1'
        );
        $statement->execute(['token_hash' => hash('sha256', $header)]);
        $user = $statement->fetch();
        if (!$user) {
            throw new HttpException(401, '登录已失效，请重新登录。');
        }
        if ($this->rbac->identity) {
            $user += $this->rbac->identity->authenticate((int) $user['id'], hash('sha256', $header), $this->rbac);
            if ((bool) $user['linked'] !== isset($user['_legacy'])) {
                throw new HttpException(401, '身份绑定已变化，请重新登录。');
            }
            if ($this->rbac->identity->unified) {
                $user['display_name'] = $user['username'] = $user['_legacy']['name'];
                $user['email'] = '';
                $user['legacy_member_ucode'] = null;
            }
        }
        unset($user['linked']);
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
            if ($this->rbac->identity?->unified) {
                // Retire this handoff even if the browser cannot finish closing the PHP session.
                $this->db->prepare('UPDATE ay_v2_handoffs SET revoked_at=UTC_TIMESTAMP(6),pass_hash=NULL,pass_until=NULL
                    WHERE token_hash=? AND revoked_at IS NULL')->execute([$user['_token_hash']]);
            }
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

    public function settings(array $user): array
    {
        $who = $user['_legacy'] ?? null;
        return $this->profile($user) + [
            'legacyRoles'=>$who['roles'] ?? [],
            'legacyGuides'=>$who ? $this->legacyGuides($who,$user['permissions']) : [],
            'sessions'=>$this->rbac->identity?->unified
                ? (int)ConsoleOperation::query($this->db,'SELECT COUNT(*) FROM ay_v2_tokens t JOIN ay_v2_handoffs h ON h.token_hash=t.token_hash
                    WHERE t.user_id=? AND t.revoked_at IS NULL AND t.expires_at>UTC_TIMESTAMP(6) AND h.revoked_at IS NULL
                      AND h.valid_until>UTC_TIMESTAMP(6) AND h.login_count=?',[$user['id'],$who['count']])->fetchColumn()
                : (int)ConsoleOperation::query($this->db,'SELECT COUNT(*) FROM ay_v2_tokens
                    WHERE user_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)',[$user['id']])->fetchColumn(),
        ];
    }

    /** These are index pages only, not action URLs. The old application always
     * checks its own session. Do not copy data, search terms or auth across. */
    private function legacyGuides(array $who,array $permissions): array
    {
        $result=[];
        foreach ([
            ['/Sort/index','books.read','内容管理','复杂标签、采集封面、原始富文本及物理删除前复核'],
            ['/Member/index','members.read','会员管理','特殊会员组、卡务及账号资料的原流程'],
            ['/Member/order','orders.read','订单管理','支付渠道查单可能触发到账，先核对站内记录'],
            ['/Member/tx','withdrawals.read','提现处理','人工审核和付款状态核对'],
            ['/Content/index','catalog.read','列表内容','多模型、富文本和复制'],
            ['/ContentSort/index','catalog.read','栏目管理','网址、模板和有引用的栏目变更'],
            ['/Config/index','settings.read','系统参数','系统参数、安全与服务配置'],
            ['/File/index','media.read','文件管理','历史文件和素材维护'],
            ['/Model/index','schema.read','模型管理','结构调整须由运维先做备份和兼容性核查'],
            ['/Site/server','system.read','服务器信息','运行环境核对；配置缓存不在 V2 页面缓存清理范围内'],
        ] as [$path,$grant,$title,$note]) {
            if ((LegacyIdentity::fullAccess($who) || isset($who['levels'][$path])) && in_array($grant,$permissions,true)) {
                $result[]=compact('path','title','note');
            }
        }
        return $result;
    }

    /** Only the current identity. No profile action may change grants, scope, username or legacy credentials. */
    public function updateSettings(array $user, array $data): array
    {
        if ($this->rbac->identity?->unified) throw new HttpException(403, '请在原后台个人中心统一修改资料和密码。');
        $change = ($data['action'] ?? '') === 'password';
        if (!$change && ($data['action'] ?? '') !== 'profile') throw new HttpException(422,'请选择个人设置操作。');
        $keys = $change ? ['action','current','next'] : ['action','displayName','email'];
        if (array_diff(array_keys($data),$keys) || array_diff($keys,array_keys($data)) || count(array_filter($data,'is_string'))!==3) {
            throw new HttpException(422,'个人设置字段不完整。');
        }
        $id=(int)$user['id'];
        $event=['actor_type'=>'admin','actor_id'=>(string)$id,'actor_label'=>$user['display_name'],
            'actor_roles'=>array_column($user['roles'],'code'),'object_type'=>'admin_account','object_id'=>(string)$id];
        if ($change) {
            if (isset($user['_legacy']) || $this->rbac->identity?->linked($id)) {
                throw new HttpException(403,'绑定账号请前往旧后台个人中心修改密码。');
            }
            $this->requireAttemptsAvailable($user['username']);
            $observed = ConsoleOperation::query($this->db,'SELECT password_hash FROM ay_v2_users WHERE id=?',[$id])->fetchColumn();
            if (!$observed || strlen($data['current'])>72 || str_contains($data['current'],"\0") || !password_verify($data['current'],$observed)) {
                $this->recordAttempt($user['username'],false);
                $this->audit->append($event+['action'=>'auth.password.denied','result'=>'denied','description'=>'个人改密未通过身份核验。']);
                throw new HttpException(422,'当前密码不正确。');
            }
            if (hash_equals($data['current'],$data['next'])) throw new HttpException(422,'新密码不可与原密码相同。');
            $hash = self::hashPassword($data['next']);
        } else {
            $name=trim($data['displayName']);
            $mail=trim($data['email']);
            if ($name==='' || mb_strlen($name)>120 || preg_match('/[<>\p{C}]/u',$name) || strlen($mail)>190
                || ($mail!=='' && !filter_var($mail,FILTER_VALIDATE_EMAIL))) throw new HttpException(422,'请检查显示名称或邮箱。');
        }
        $this->db->beginTransaction();
        try {
            $this->rbac->lockActiveWriteActor($user);
            $newTime='GREATEST(UTC_TIMESTAMP(6),updated_at+INTERVAL 1 MICROSECOND)';
            if ($change) {
                if ($this->rbac->identity?->linked($id) || ConsoleOperation::query($this->db,
                    "UPDATE ay_v2_users SET password_hash=?,updated_at=$newTime WHERE id=? AND BINARY password_hash=?",
                    [$hash,$id,$observed])->rowCount()!==1) throw new HttpException(409,'登录方式或密码已变化，请重新登录。');
                ConsoleOperation::query($this->db,'UPDATE ay_v2_tokens SET revoked_at=UTC_TIMESTAMP(6) WHERE user_id=? AND revoked_at IS NULL',[$id]);
                $this->audit->append($event+['action'=>'auth.password.changed','description'=>'本人主动改密，已撤销全部 V2 登录。']);
            } else {
                $updated=ConsoleOperation::query($this->db,"UPDATE ay_v2_users SET display_name=?,email=?,updated_at=$newTime
                    WHERE id=? AND BINARY display_name=? AND BINARY email=?",[$name,$mail,$id,$user['display_name'],$user['email']]);
                if ($updated->rowCount()!==1) throw new HttpException(409,'资料发生变化，请重新加载。');
                $this->audit->append($event+['action'=>'admin_account.self_updated','description'=>'本人更新了 V2 显示资料。',
                    'detail'=>['name_changed'=>$name!==$user['display_name'],'email_changed'=>$mail!==$user['email']]]);
            }
            $this->db->commit();
            return ['signedOut'=>$change];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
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
            'linked' => isset($user['_legacy']),
            'areas' => $user['_legacy']['allAreas'] ?? [],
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
