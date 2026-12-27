<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOException;

/** Restricted lifecycle operations for independent Shan Admin V2 accounts. */
final class AdminAccounts
{
    public function __construct(private PDO $db, private Rbac $rbac, private Audit $audit)
    {
    }

    public function list(array $actor, int $current, int $size, string $keyword): array
    {
        $this->requireSuperAdmin($actor);
        $current = max(1, min(100000, $current));
        $size = max(1, min(100, $size));
        $keyword = mb_substr(trim($keyword), 0, 100, 'UTF-8');
        $where = '';
        $params = [];
        if ($keyword !== '') {
            $where = " WHERE username LIKE :username ESCAPE '!' OR display_name LIKE :display_name ESCAPE '!' OR email LIKE :email ESCAPE '!'";
            $pattern = self::prefixPattern($keyword);
            $params = ['username' => $pattern, 'display_name' => $pattern, 'email' => $pattern];
        }
        $count = $this->db->prepare('SELECT COUNT(*) FROM ay_v2_users' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $query = $this->db->prepare(
            'SELECT id, username, display_name, email, legacy_member_ucode, active, created_at, updated_at
             FROM ay_v2_users' . $where . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) {
            $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', ($current - 1) * $size, PDO::PARAM_INT);
        $query->execute();
        $records = $query->fetchAll();
        $this->attachRoles($records);
        return ['records' => $records, 'current' => $current, 'size' => $size, 'total' => $total];
    }

    public function effectivePermissions(array $actor, int $userId): array
    {
        $this->requireSuperAdmin($actor);
        $account = $this->account($userId);
        $user = ['id' => $userId, 'legacy_member_ucode' => $account['legacy_member_ucode']];
        return [
            'userId' => $userId,
            'active' => (int) $account['active'] === 1,
            'roles' => $this->assignedRoles($userId),
            'permissions' => (int) $account['active'] === 1 ? $this->rbac->permissionCodes($userId) : [],
            'dataScopes' => (int) $account['active'] === 1 ? [
                'authors' => $this->rbac->resourceScope($user, 'authors'),
                'books' => $this->rbac->resourceScope($user, 'books'),
            ] : [
                'authors' => ['ids' => [], 'bookOwners' => []],
                'books' => ['ids' => [], 'bookOwners' => []],
            ],
        ];
    }

    public function create(array $actor, array $input): array
    {
        $this->requireSuperAdmin($actor);
        foreach (['userName', 'displayName', 'email', 'password'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                throw new HttpException(422, '账号资料和密码必须为文本。');
            }
        }
        $username = trim((string) ($input['userName'] ?? ''));
        $displayName = trim((string) ($input['displayName'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $legacyUcode = self::optionalScopeId($input['legacyMemberUcode'] ?? null);
        $roleIds = $this->validateRoleIds($input['roleIds'] ?? null);
        self::validateProfile($username, $displayName, $email);
        $link = $input['legacy'] ?? null;
        if ($link !== null && (!$this->rbac->identity || !is_array($link) || $password !== ''
            || array_diff(array_keys($link), ['legacyId','legacyUcode','version']))) {
            throw new HttpException(422,'联动账号只使用旧站登录，不可在此提交密码。');
        }
        $passwordHash = Auth::hashPassword($link === null ? $password : bin2hex(random_bytes(32)));
        $password = '';

        $this->db->beginTransaction();
        try {
            $this->rbac->lockSuperAdmin((int) $actor['id']);
            $roles = $this->activeRoles($roleIds, true);
            if ($link !== null && self::hasSuperAdmin($roles)) {
                throw new HttpException(403, '联动账号不能授予 V2 超级管理员。');
            }
            $insert = $this->db->prepare(
                'INSERT INTO ay_v2_users (username, display_name, email, password_hash, legacy_member_ucode, active, created_at, updated_at)
                 VALUES (:username, :display_name, :email, :password_hash, :legacy_ucode, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
            );
            try {
                $insert->execute([
                    'username' => $username,
                    'display_name' => $displayName,
                    'email' => $email,
                    'password_hash' => $passwordHash,
                    'legacy_ucode' => $legacyUcode,
                ]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062) {
                    throw new HttpException(409, '登录账号已存在。');
                }
                throw $error;
            } finally {
                $password = '';
            }
            $userId = (int) $this->db->lastInsertId();
            $this->replaceRoles($userId, $roles);
            if ($link !== null) {
                $this->rbac->identity->bindInTransaction($actor, $userId, $link, $this->rbac, true);
                $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$actor['id'],'actor_label'=>$actor['display_name'],
                    'actor_roles'=>$actor['roles'],'source'=>'admin_v2','action'=>'admin_account.linked',
                    'object_type'=>'admin_account','object_id'=>(string)$userId,'result'=>'success',
                    'description'=>'新账号已核对绑定，仅开放旧后台交接登录。',
                    'detail'=>['legacy_id'=>$link['legacyId'],'legacy_ucode'=>$link['legacyUcode']]]);
            }
            $after = $this->accountSnapshot($userId);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
                'actor_roles' => $actor['roles'] ?? [], 'action' => 'admin_account.created',
                'object_type' => 'admin_account', 'object_id' => (string) $userId, 'object_label' => $displayName,
                'source' => 'admin_v2', 'result' => 'success', 'description' => "创建后台账号「{$displayName}」并分配角色。",
                'after' => self::auditSnapshot($after),
            ]);
            $this->db->commit();
            return $after;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function update(array $actor, int $userId, array $input): array
    {
        $this->requireSuperAdmin($actor);
        $allowed = ['displayName', 'email', 'legacyMemberUcode', 'active', 'roleIds'];
        if (array_diff(array_keys($input), $allowed)) {
            throw new HttpException(422, '账号更新包含不支持的字段。');
        }
        if (!$input) {
            throw new HttpException(422, '没有提供账号变更。');
        }
        foreach (['displayName', 'email'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                throw new HttpException(422, '账号资料必须为文本。');
            }
        }
        if ($userId === (int) $actor['id'] && (array_key_exists('active', $input) || array_key_exists('roleIds', $input))) {
            throw new HttpException(403, '不能通过账号管理停用或调整当前登录账号的角色。');
        }

        $this->db->beginTransaction();
        try {
            $this->rbac->lockSuperAdmin((int) $actor['id']);
            $before = $this->accountSnapshot($userId, true);
            $displayName = trim((string) ($input['displayName'] ?? $before['display_name']));
            $email = trim((string) ($input['email'] ?? $before['email']));
            $legacyUcode = array_key_exists('legacyMemberUcode', $input)
                ? self::optionalScopeId($input['legacyMemberUcode'])
                : $before['legacy_member_ucode'];
            $active = array_key_exists('active', $input) ? self::booleanValue($input['active']) : (int) $before['active'];
            self::validateProfile((string) $before['username'], $displayName, $email);
            $roles = array_key_exists('roleIds', $input)
                ? $this->activeRoles($this->validateRoleIds($input['roleIds']), true)
                : null;
            $nextRoles = $roles === null ? $before['roles'] : array_map([$this, 'publicRole'], $roles);

            $wasSuperAdmin = (int) $before['active'] === 1 && self::hasSuperAdmin($before['roles']);
            $willBeSuperAdmin = $active === 1 && self::hasSuperAdmin($nextRoles);
            if (self::hasSuperAdmin($nextRoles) && $this->rbac->identity?->linked($userId)) {
                throw new HttpException(409, '绑定旧后台的账号不能授予 V2 超级管理员。');
            }
            if ($wasSuperAdmin && !$willBeSuperAdmin && $this->activeSuperAdminCount() <= 1) {
                throw new HttpException(409, '不能停用或移除最后一个有效超级管理员。');
            }

            $update = $this->db->prepare(
                'UPDATE ay_v2_users SET display_name = :display_name, email = :email, legacy_member_ucode = :legacy_ucode,
                 active = :active, updated_at = GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id = :id'
            );
            $update->execute([
                'display_name' => $displayName,
                'email' => $email,
                'legacy_ucode' => $legacyUcode,
                'active' => $active,
                'id' => $userId,
            ]);
            if ($roles !== null) {
                $this->replaceRoles($userId, $roles);
            }

            $revoked = 0;
            // Revoke on disable and on re-enable: never revive sessions left by an
            // older/manual status change that may not have revoked tokens.
            if ($active === 0 || ($active === 1 && (int) $before['active'] === 0)) {
                $revoked = $this->revokeAll($userId);
            }
            $after = $this->accountSnapshot($userId);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
                'actor_roles' => $actor['roles'] ?? [], 'action' => 'admin_account.updated',
                'object_type' => 'admin_account', 'object_id' => (string) $userId, 'object_label' => $displayName,
                'source' => 'admin_v2', 'result' => 'success', 'description' => "更新后台账号「{$displayName}」的资料、状态或角色。",
                'before' => self::auditSnapshot($before), 'after' => self::auditSnapshot($after),
                'detail' => ['revokedTokenCount' => $revoked, 'emailChanged' => $before['email'] !== $after['email']],
            ]);
            $this->db->commit();
            return $after;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function revokeTokens(array $actor, int $userId): array
    {
        $this->requireSuperAdmin($actor);
        if ($userId === (int) $actor['id']) {
            throw new HttpException(403, '不能撤销当前登录账号的令牌；请使用退出登录。');
        }
        $this->db->beginTransaction();
        try {
            $this->rbac->lockSuperAdmin((int) $actor['id']);
            $account = $this->account($userId, true);
            $revoked = $this->revokeAll($userId);
            $touchAccount = $this->db->prepare(
                'UPDATE ay_v2_users SET updated_at = GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id = :id'
            );
            $touchAccount->execute(['id' => $userId]);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
                'actor_roles' => $actor['roles'] ?? [], 'action' => 'admin_account.tokens_revoked',
                'object_type' => 'admin_account', 'object_id' => (string) $userId, 'object_label' => $account['display_name'],
                'source' => 'admin_v2', 'result' => 'success', 'description' => "撤销后台账号「{$account['display_name']}」的全部未撤销登录令牌。",
                'detail' => ['revokedTokenCount' => $revoked],
            ]);
            $this->db->commit();
            return ['userId' => $userId, 'revokedCount' => $revoked];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function requireSuperAdmin(array $actor): void
    {
        if (!$this->rbac->isSuperAdmin((int) ($actor['id'] ?? 0))) {
            throw new HttpException(403, '只有超级管理员可以维护后台账号。');
        }
    }

    private function account(int $userId, bool $forUpdate = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, username, display_name, email, legacy_member_ucode, active, created_at, updated_at
             FROM ay_v2_users WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['id' => $userId]);
        $account = $statement->fetch();
        if (!$account) {
            throw new HttpException(404, '后台账号不存在。');
        }
        return $account;
    }

    private function accountSnapshot(int $userId, bool $forUpdate = false): array
    {
        $account = $this->account($userId, $forUpdate);
        $account['roles'] = $this->assignedRoles($userId);
        return $account;
    }

    private function assignedRoles(int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT r.id, r.code, r.name, r.data_scope, r.active
             FROM ay_v2_user_roles ur JOIN ay_v2_roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user_id ORDER BY r.id'
        );
        $statement->execute(['user_id' => $userId]);
        return array_map([$this, 'publicRole'], $statement->fetchAll());
    }

    private function attachRoles(array &$accounts): void
    {
        if (!$accounts) {
            return;
        }
        $ids = array_map(static fn(array $account): int => (int) $account['id'], $accounts);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            'SELECT ur.user_id, r.id, r.code, r.name, r.data_scope, r.active
             FROM ay_v2_user_roles ur JOIN ay_v2_roles r ON r.id = ur.role_id
             WHERE ur.user_id IN (' . $placeholders . ') ORDER BY ur.user_id, r.id'
        );
        $statement->execute($ids);
        $byUser = [];
        foreach ($statement->fetchAll() as $role) {
            $byUser[(int) $role['user_id']][] = self::publicRole($role);
        }
        foreach ($accounts as &$account) {
            $account['id'] = (int) $account['id'];
            $account['active'] = (int) $account['active'];
            $account['roles'] = $byUser[$account['id']] ?? [];
        }
        unset($account);
    }

    private static function publicRole(array $role): array
    {
        return [
            'id' => (int) $role['id'],
            'code' => (string) $role['code'],
            'name' => (string) $role['name'],
            'data_scope' => (string) $role['data_scope'],
            'active' => (int) $role['active'],
        ];
    }

    private static function auditSnapshot(array $account): array
    {
        $account['email_set'] = (string) ($account['email'] ?? '') !== '';
        unset($account['email']);
        return $account;
    }

    private function validateRoleIds(mixed $roleIds): array
    {
        if (!is_array($roleIds) || !array_is_list($roleIds) || !$roleIds || count($roleIds) > 32) {
            throw new HttpException(422, '必须至少分配一个角色，最多可分配 32 个角色。');
        }
        $ids = [];
        foreach ($roleIds as $value) {
            if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $value)) {
                throw new HttpException(422, '角色编号必须是正整数。');
            }
            $id = (int) $value;
            if ((string) $id !== (string) $value) {
                throw new HttpException(422, '角色编号超出支持范围。');
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) !== count($roleIds)) {
            throw new HttpException(422, '角色列表不能包含重复编号。');
        }
        return $ids;
    }

    private function activeRoles(array $roleIds, bool $forUpdate = false): array
    {
        $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
        $statement = $this->db->prepare(
            'SELECT id, code, name, data_scope, active FROM ay_v2_roles
             WHERE active = 1 AND id IN (' . $placeholders . ') ORDER BY id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute($roleIds);
        $roles = $statement->fetchAll();
        if (count($roles) !== count($roleIds)) {
            throw new HttpException(422, '角色列表含不存在或已停用的角色。');
        }
        return $roles;
    }

    private function replaceRoles(int $userId, array $roles): void
    {
        $delete = $this->db->prepare('DELETE FROM ay_v2_user_roles WHERE user_id = :user_id');
        $delete->execute(['user_id' => $userId]);
        $insert = $this->db->prepare(
            'INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (:user_id, :role_id, UTC_TIMESTAMP(6))'
        );
        foreach ($roles as $role) {
            $insert->execute(['user_id' => $userId, 'role_id' => (int) $role['id']]);
        }
    }

    private function activeSuperAdminCount(): int
    {
        return (int) $this->db->query(
            "SELECT COUNT(DISTINCT u.id) FROM ay_v2_users u
             JOIN ay_v2_user_roles ur ON ur.user_id = u.id
             JOIN ay_v2_roles r ON r.id = ur.role_id
             WHERE u.active = 1 AND r.active = 1 AND r.code = 'super_admin'"
        )->fetchColumn();
    }

    private function revokeAll(int $userId): int
    {
        $statement = $this->db->prepare(
            'UPDATE ay_v2_tokens SET revoked_at = UTC_TIMESTAMP(6) WHERE user_id = :user_id AND revoked_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->rowCount();
    }

    private static function validateProfile(string $username, string $displayName, string $email): void
    {
        if (!preg_match('/\A[a-zA-Z0-9._-]{3,64}\z/D', $username)) {
            throw new HttpException(422, '登录账号格式无效（3 至 64 位字母、数字、点、下划线或短横线）。');
        }
        if ($displayName === '' || mb_strlen($displayName, 'UTF-8') > 120) {
            throw new HttpException(422, '显示名称必须为 1 至 120 个字符。');
        }
        if (strlen($email) > 190 || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new HttpException(422, '邮箱格式无效或长度超过 190 字节。');
        }
    }

    private static function optionalScopeId(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !is_string($value)) {
            throw new HttpException(422, '关联作者编号必须是 1 至 19 位正整数。');
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/\A[1-9][0-9]{0,18}\z/D', $value)) {
            throw new HttpException(422, '关联作者编号必须是 1 至 19 位正整数。');
        }
        $id = $value;
        if ((string) (int) $id !== $id) {
            throw new HttpException(422, '关联作者编号超出支持范围。');
        }
        return $id;
    }

    private static function booleanValue(mixed $value): int
    {
        if ($value === true || $value === 1 || $value === '1') {
            return 1;
        }
        if ($value === false || $value === 0 || $value === '0') {
            return 0;
        }
        throw new HttpException(422, '账号状态必须为启用或停用。');
    }

    private static function hasSuperAdmin(array $roles): bool
    {
        foreach ($roles as $role) {
            if (($role['code'] ?? '') === 'super_admin' && (int) ($role['active'] ?? 1) === 1) {
                return true;
            }
        }
        return false;
    }

    private static function prefixPattern(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
