<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

final class Rbac
{
    private const EMPTY_SCOPES = ['authors' => [], 'books' => []];

    public function __construct(private PDO $db, private Audit $audit, public readonly ?LegacyIdentity $identity = null)
    {
    }

    public function rolesFor(int $userId): array
    {
        if ($this->identity?->unified) {
            $p = $this->identity->context($userId);
            if (!$p) return [];
            // A legacy role name must never equal the reserved V2 super-admin marker.
            $codes = array_map(static fn(string $role): string => 'legacy:'.$role, $p['roles']);
            if (LegacyIdentity::fullAccess($p)) array_unshift($codes, 'super_admin');
            return array_map(static fn(string $code): array => ['code'=>$code], $codes);
        }
        $statement = $this->db->prepare(
            'SELECT r.id, r.code, r.name, r.data_scope FROM ay_v2_roles r
             INNER JOIN ay_v2_user_roles ur ON ur.role_id = r.id
             WHERE ur.user_id = :user_id AND r.active = 1 ORDER BY r.id'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    public function permissionCodes(int $userId): array
    {
        if ($this->identity?->unified) return $this->identity->context($userId)['grants'] ?? [];
        $statement = $this->db->prepare(
            'SELECT DISTINCT rp.permission_code FROM ay_v2_role_permissions rp
             INNER JOIN ay_v2_user_roles ur ON ur.role_id = rp.role_id
             INNER JOIN ay_v2_roles r ON r.id = ur.role_id AND r.active = 1
             WHERE ur.user_id = :user_id ORDER BY rp.permission_code'
        );
        $statement->execute(['user_id' => $userId]);
        $permissions = array_column($statement->fetchAll(), 'permission_code');
        $policy = $this->identity?->context($userId);
        return $policy ? array_values(array_filter($permissions,
            static fn(string $code): bool => LegacyIdentity::permits($policy, $code))) : $permissions;
    }

    public function allows(int $userId, string $permission): bool
    {
        if (!$this->identity?->unified && $this->isSuperAdmin($userId)) {
            return true;
        }
        return in_array($permission, $this->permissionCodes($userId), true);
    }

    public function isSuperAdmin(int $userId): bool
    {
        if ($this->identity?->unified) return LegacyIdentity::fullAccess($this->identity->context($userId));
        foreach ($this->rolesFor($userId) as $role) {
            if ($role['code'] === 'super_admin') {
                return true;
            }
        }
        return false;
    }

    /** Keep high-risk writes ordered with account deactivation and role removal. */
    public function lockSuperAdmin(int $userId): void
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('超级管理员写入校验需要已开启的事务。');
        }
        $roleId = $this->db->query(
            "SELECT id FROM ay_v2_roles WHERE code = 'super_admin' AND active = 1 FOR UPDATE"
        )->fetchColumn();
        if ($roleId === false) {
            throw new HttpException(403, '只有有效超级管理员可以执行此操作。');
        }
        if ($this->identity?->unified) {
            if (!$this->isSuperAdmin($userId)) throw new HttpException(403, '此操作仅限原后台总管理员。');
            return;
        }
        // Locking reads observe committed revocations even if the request passed
        // its initial permission check before waiting for the shared role lock.
        $statement = $this->db->prepare(
            'SELECT u.id FROM ay_v2_users u
             INNER JOIN ay_v2_user_roles ur ON ur.user_id = u.id
             WHERE u.id = :user_id AND u.active = 1 AND ur.role_id = :role_id
             LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['user_id' => $userId, 'role_id' => (int) $roleId]);
        if ($statement->fetchColumn() === false) {
            throw new HttpException(403, '只有有效超级管理员可以执行此操作。');
        }
    }

    public function requirePermission(array $user, string $permission): void
    {
        if (!$this->allows((int) $user['id'], $permission)) {
            throw new HttpException(403, '您没有执行此操作的权限。');
        }
    }

    /** Recheck the actor and token under the same authorization gate as account/role writes. */
    public function lockActiveWriteActor(array $actor, string ...$permissions): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('后台业务写入校验需要已开启的事务。');
        }
        if ($this->identity?->unified && !isset($actor['_token_hash'])) {
            throw new HttpException(401, '请重新登录。');
        }
        $gate = $this->db->query("SELECT id FROM ay_v2_roles WHERE code='super_admin' LOCK IN SHARE MODE")->fetchColumn();
        if ($gate === false) {
            throw new HttpException(503, '后台授权配置尚未就绪。');
        }
        $statement = $this->db->prepare('SELECT id, username, display_name, legacy_member_ucode FROM ay_v2_users WHERE id=:id AND active=1 LOCK IN SHARE MODE');
        $statement->execute(['id' => (int) ($actor['id'] ?? 0)]);
        $current = $statement->fetch();
        if (!$current) {
            throw new HttpException(403, '当前账号已停用或无权执行此操作。');
        }
        if (isset($actor['_token_hash'])) {
            $token = $this->db->prepare(
                'SELECT id FROM ay_v2_tokens WHERE token_hash=:hash AND user_id=:id AND revoked_at IS NULL
                 AND expires_at > UTC_TIMESTAMP(6) LOCK IN SHARE MODE'
            );
            $token->execute(['hash' => $actor['_token_hash'], 'id' => $current['id']]);
            if ($token->fetchColumn() === false) {
                throw new HttpException(401, '登录已失效，请重新登录。');
            }
            if ($this->identity) {
                $current += $this->identity->authenticate((int) $current['id'], $actor['_token_hash'], $this, true);
                if ($this->identity->unified) {
                    $current['display_name'] = $current['_legacy']['name'];
                    $current['legacy_member_ucode'] = null;
                }
            }
        }
        foreach ($permissions as $permission) {
            $this->requirePermission($current, $permission);
        }
        $current['roles'] = array_column($this->rolesFor((int) $current['id']), 'code');
        return $current;
    }

    /** null means unrestricted; otherwise these are the explicit IDs for this resource. */
    public function resourceValues(array $user, string $resource, ?string $permission = null): ?array
    {
        return $this->resourceScope($user, $resource, $permission)['ids'] ?? null;
    }

    /** A role contributes scope only when it also grants the requested resource permission. */
    public function resourceScope(array $user, string $resource, ?string $permission = null): ?array
    {
        if (!array_key_exists($resource, self::EMPTY_SCOPES)) {
            throw new \InvalidArgumentException('Unsupported content scope resource.');
        }
        $linked = $this->identity?->context((int) $user['id']);
        if ($this->identity?->unified) {
            // Only the verified actor can use the old site scope. BookAccess applies
            // the region, current editor and read-only unassigned-book predicates.
            if (!$linked || ($user['_legacy'] ?? null) !== $linked
                || !in_array($permission ?? $resource.'.read', $linked['grants'], true)) {
                return ['ids'=>[], 'bookOwners'=>[]];
            }
            return null;
        }
        $legacyScope = $linked ? 'EXISTS(SELECT 1 FROM ay_v2_linked_role_scopes ls WHERE ls.role_id=r.id)' : '0';
        $statement = $this->db->prepare(
            "SELECT r.code, r.data_scope, s.resource_value, $legacyScope AS legacy_scope
             FROM ay_v2_user_roles ur
             JOIN ay_v2_roles r ON r.id = ur.role_id AND r.active = 1
             LEFT JOIN ay_v2_role_permissions rp ON rp.role_id = r.id AND rp.permission_code = :permission
             LEFT JOIN ay_v2_role_scopes s ON s.role_id = r.id AND s.resource_type = :resource AND r.data_scope = 'assigned'
             WHERE ur.user_id = :user_id AND (rp.role_id IS NOT NULL OR r.code = 'super_admin')"
        );
        $statement->execute(['user_id' => (int) $user['id'], 'permission' => $permission ?? $resource . '.read', 'resource' => $resource]);
        $ids = [];
        $bookOwners = [];
        $selfId = self::scopeId($user['legacy_member_ucode'] ?? null);
        foreach ($statement->fetchAll() as $role) {
            // A linked scope still requires BookAccess's area/editor filter in every book query.
            if ($role['code'] === 'super_admin' || $role['data_scope'] === 'all' || ($linked && $role['legacy_scope']
                && $role['data_scope'] === 'assigned' && ($resource === 'books' || $permission === null || $permission === 'authors.read'))) {
                return null;
            }
            if ($role['data_scope'] === 'self' && $selfId !== null) {
                if ($resource === 'authors') {
                    $ids[] = $selfId;
                } else {
                    $bookOwners[] = $selfId;
                }
            } elseif ($role['data_scope'] === 'assigned' && ($id = self::scopeId($role['resource_value'])) !== null) {
                $ids[] = $id;
            }
        }
        return ['ids' => array_values(array_unique($ids)), 'bookOwners' => array_values(array_unique($bookOwners))];
    }

    public function scopeValuesForRole(int $roleId): array
    {
        $statement = $this->db->prepare(
            'SELECT resource_type, resource_value FROM ay_v2_role_scopes
             WHERE role_id = :role_id ORDER BY resource_type, resource_value'
        );
        $statement->execute(['role_id' => $roleId]);
        $result = self::EMPTY_SCOPES;
        foreach ($statement->fetchAll() as $row) {
            if ($row['resource_type'] === 'authors') {
                $result['authors'][] = (string) $row['resource_value'];
            } elseif ($row['resource_type'] === 'books') {
                $result['books'][] = (string) $row['resource_value'];
            }
        }
        return $result;
    }

    public function listRoles(): array
    {
        $roles = $this->db->query(
            'SELECT id, code, name, description, data_scope, active, created_at, updated_at
             FROM ay_v2_roles ORDER BY code'
        )->fetchAll();
        $permissions = $this->db->query(
            'SELECT role_id, permission_code FROM ay_v2_role_permissions ORDER BY permission_code'
        )->fetchAll();
        $byRole = [];
        foreach ($permissions as $permission) {
            $byRole[(int) $permission['role_id']][] = $permission['permission_code'];
        }
        foreach ($roles as &$role) {
            $role['permissions'] = $byRole[(int) $role['id']] ?? [];
        }
        unset($role);
        $roles[] = ['id' => 0, 'code' => '', 'name' => '可用权限', 'permissions' => $this->availablePermissions(), 'catalog' => true];
        return $roles;
    }

    public function availablePermissions(): array
    {
        return $this->db->query('SELECT code, label, resource, action FROM ay_v2_permissions ORDER BY resource, action')->fetchAll();
    }

    public function createRole(array $actor, array $input): array
    {
        $this->requireSuperAdmin($actor);
        $code = strtolower(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $scope = (string) ($input['dataScope'] ?? 'self');
        $permissions = $this->validatePermissionList($input['permissions'] ?? []);
        if (!preg_match('/\A[a-z][a-z0-9_]{2,63}\z/D', $code) || $code === 'super_admin') {
            throw new HttpException(422, '角色编码格式无效或为保留编码。');
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || mb_strlen($description, 'UTF-8') > 500) {
            throw new HttpException(422, '角色名称或说明长度不正确。');
        }
        if (!in_array($scope, ['self', 'assigned'], true)) {
            throw new HttpException(422, '普通角色的数据范围只能是本人或指定对象。');
        }
        $scopes = $scope === 'assigned'
            ? $this->validateScopes(array_key_exists('scopes', $input) ? $input['scopes'] : self::EMPTY_SCOPES)
            : self::EMPTY_SCOPES;
        $this->db->beginTransaction();
        try {
            $this->lockSuperAdmin((int) $actor['id']);
            $insert = $this->db->prepare(
                'INSERT INTO ay_v2_roles (code, name, description, data_scope, active, created_at, updated_at)
                 VALUES (:code, :name, :description, :scope, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
            );
            $insert->execute(['code' => $code, 'name' => $name, 'description' => $description, 'scope' => $scope]);
            $roleId = (int) $this->db->lastInsertId();
            $this->replacePermissions($roleId, $permissions);
            $this->replaceScopes($roleId, $scopes);
            $this->setLinkedMode($roleId, $input, $scope);
            $after = $this->roleById($roleId);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
                'actor_roles' => $actor['roles'] ?? [], 'action' => 'role.created', 'object_type' => 'role',
                'object_id' => (string) $roleId, 'object_label' => $name, 'source' => 'admin_v2', 'result' => 'success',
                'description' => "新增角色「{$name}」并配置权限。", 'after' => $after,
            ]);
            $this->db->commit();
            return $after;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function updateRole(array $actor, int $roleId, array $input): array
    {
        $this->requireSuperAdmin($actor);
        $this->db->beginTransaction();
        try {
            $this->lockSuperAdmin((int) $actor['id']);
            $before = $this->roleById($roleId, true);
            if ($before['code'] === 'super_admin') {
                throw new HttpException(403, '内置超级管理员角色不能编辑。');
            }
            $name = trim((string) ($input['name'] ?? $before['name']));
            $description = trim((string) ($input['description'] ?? $before['description']));
            $scope = (string) ($input['dataScope'] ?? $before['data_scope']);
            $permissions = $this->validatePermissionList($input['permissions'] ?? $before['permissions']);
            if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || mb_strlen($description, 'UTF-8') > 500) {
                throw new HttpException(422, '角色名称或说明长度不正确。');
            }
            if (!in_array($scope, ['self', 'assigned'], true)) {
                throw new HttpException(422, '普通角色的数据范围只能是本人或指定对象。');
            }
            $scopes = $scope === 'assigned'
                ? $this->validateScopes(array_key_exists('scopes', $input) ? $input['scopes'] : $before['scopes'])
                : self::EMPTY_SCOPES;
            $update = $this->db->prepare(
                'UPDATE ay_v2_roles SET name = :name, description = :description, data_scope = :scope, updated_at = UTC_TIMESTAMP(6) WHERE id = :id'
            );
            $update->execute(['name' => $name, 'description' => $description, 'scope' => $scope, 'id' => $roleId]);
            $this->replacePermissions($roleId, $permissions);
            $this->replaceScopes($roleId, $scopes);
            $this->setLinkedMode($roleId, $input, $scope);
            $after = $this->roleById($roleId);
            $this->audit->append([
                'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
                'actor_roles' => $actor['roles'] ?? [], 'action' => 'role.permissions.updated', 'object_type' => 'role',
                'object_id' => (string) $roleId, 'object_label' => $name, 'source' => 'admin_v2', 'result' => 'success',
                'description' => "修改角色「{$name}」的权限或数据范围。", 'before' => $before, 'after' => $after,
            ]);
            $this->db->commit();
            return $after;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function linkedMode(int $roleId): bool
    {
        if (!$this->identity) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM ay_v2_linked_role_scopes WHERE role_id=?');
        $q->execute([$roleId]);
        return (bool) $q->fetchColumn();
    }

    private function setLinkedMode(int $roleId, array $input, string $scope): void
    {
        if (!$this->identity || (!array_key_exists('linkedMode', $input) && $scope === 'assigned')) {
            return;
        }
        $this->db->prepare('DELETE FROM ay_v2_linked_role_scopes WHERE role_id=?')->execute([$roleId]);
        if ($scope === 'assigned' && ($input['linkedMode'] ?? null) === true) {
            $this->db->prepare('INSERT INTO ay_v2_linked_role_scopes (role_id) VALUES (?)')->execute([$roleId]);
        }
    }

    private function requireSuperAdmin(array $actor): void
    {
        if (!$this->isSuperAdmin((int) $actor['id'])) {
            throw new HttpException(403, '只有独立后台超级管理员可以维护角色授权。');
        }
    }

    private function validatePermissionList(mixed $permissions): array
    {
        if (!is_array($permissions) || count($permissions) > 100) {
            throw new HttpException(422, '权限列表格式无效。');
        }
        $permissions = array_values(array_unique(array_map('strval', $permissions)));
        if ($permissions) {
            $placeholders = implode(',', array_fill(0, count($permissions), '?'));
            $statement = $this->db->prepare("SELECT code FROM ay_v2_permissions WHERE code IN ($placeholders)");
            $statement->execute($permissions);
            $known = array_column($statement->fetchAll(), 'code');
            if (count($known) !== count($permissions)) {
                throw new HttpException(422, '权限列表包含未知权限码。');
            }
        }
        return $permissions;
    }

    private function replacePermissions(int $roleId, array $permissions): void
    {
        $delete = $this->db->prepare('DELETE FROM ay_v2_role_permissions WHERE role_id = :id');
        $delete->execute(['id' => $roleId]);
        $insert = $this->db->prepare('INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at) VALUES (:role_id, :permission, UTC_TIMESTAMP(6))');
        foreach ($permissions as $permission) {
            $insert->execute(['role_id' => $roleId, 'permission' => $permission]);
        }
    }

    private function validateScopes(mixed $scopes): array
    {
        if (!is_array($scopes) || array_diff_key($scopes, self::EMPTY_SCOPES)) {
            throw new HttpException(422, '数据范围只支持作者和作品列表。');
        }
        $validated = self::EMPTY_SCOPES;
        foreach ($scopes as $resource => $values) {
            if (!is_array($values) || !array_is_list($values) || count($values) > 500) {
                throw new HttpException(422, '数据范围必须是列表，每类最多可指定 500 项。');
            }
            foreach ($values as $value) {
                $id = self::scopeId($value);
                if ($id === null) {
                    throw new HttpException(422, $resource === 'authors'
                        ? '作者范围必须填写正整数旧站作者编号（ucode）。'
                        : '作品范围必须填写正整数作品 ID。');
                }
                $validated[$resource][] = $id;
            }
            $validated[$resource] = array_values(array_unique($validated[$resource]));
        }
        return $validated;
    }

    private static function scopeId(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = trim((string) $value);
        return preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) && (string) (int) $id === $id ? $id : null;
    }

    private function replaceScopes(int $roleId, array $scopeValues): void
    {
        $delete = $this->db->prepare('DELETE FROM ay_v2_role_scopes WHERE role_id = :role_id');
        $delete->execute(['role_id' => $roleId]);
        $insert = $this->db->prepare(
            'INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at)
             VALUES (:role_id, :resource_type, :resource_value, UTC_TIMESTAMP(6))'
        );
        foreach (($scopeValues['authors'] ?? []) as $authorCode) {
            $insert->execute(['role_id' => $roleId, 'resource_type' => 'authors', 'resource_value' => $authorCode]);
        }
        foreach (($scopeValues['books'] ?? []) as $bookId) {
            $insert->execute(['role_id' => $roleId, 'resource_type' => 'books', 'resource_value' => $bookId]);
        }
    }

    private function roleById(int $roleId, bool $forUpdate = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, code, name, description, data_scope, active, created_at, updated_at FROM ay_v2_roles WHERE id = :id'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['id' => $roleId]);
        $role = $statement->fetch();
        if (!$role) {
            throw new HttpException(404, '角色不存在。');
        }
        $permission = $this->db->prepare('SELECT permission_code FROM ay_v2_role_permissions WHERE role_id = :id ORDER BY permission_code');
        $permission->execute(['id' => $roleId]);
        $role['permissions'] = array_column($permission->fetchAll(), 'permission_code');
        $role['scopes'] = $this->scopeValuesForRole($roleId);
        $role['linkedMode'] = $this->linkedMode($roleId);
        return $role;
    }
}
