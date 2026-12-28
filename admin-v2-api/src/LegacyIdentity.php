<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOException;
use ShanAdminHandoff as Bridge;
use ShanEditorialAccess as EditorialAccess;

require_once dirname(__DIR__, 2) . '/include/admin-v2-handoff.php';
require_once dirname(__DIR__, 2) . '/include/editorial-access.php';

/** The deployed console derives every grant from a verified, live administrator. */
final class LegacyIdentity
{
    private ?array $active = null;
    private const INVALID = '管理员登录状态已变更，请使用原账号密码重新登录。';

    public function __construct(private PDO $db, private ?PDO $legacy, private Audit $audit,
        public readonly bool $unified = true)
    {
        // The former provider only exists for historical regression fixtures.
        // It cannot be selected by a request, deployment switch or production DB.
        if (!$unified && (!in_array(PHP_SAPI, ['cli','cli-server'], true)
            || !preg_match('/^shan_admin_v2_test(?:_[a-z0-9_]+)?$/D', (string) $db->query('SELECT DATABASE()')->fetchColumn()))) {
            throw new \LogicException('The previous account provider is restricted to offline tests.');
        }
    }

    public function linked(int $user): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM ay_v2_admin_links WHERE user_id=?');
        $q->execute([$user]);
        return (bool) $q->fetchColumn();
    }

    public function context(int $id): ?array
    {
        return ($this->active['userId'] ?? null) === $id ? $this->active : null;
    }

    public function revokeDirectoryHandoffs(string $code): void
    {
        if (!$this->unified || !self::fullAccess($this->active) || !$this->db->inTransaction()
            || $code === '10001' || !preg_match('/^[1-9][0-9]{0,17}$/D', $code)) {
            throw new \LogicException('A verified directory administrator write transaction is required.');
        }
        $this->db->prepare('UPDATE ay_v2_handoffs SET revoked_at=UTC_TIMESTAMP(6),pass_hash=NULL
            WHERE legacy_ucode=? AND revoked_at IS NULL')->execute([$code]);
    }

    /** Same host only. No ticket, bearer token or return URL in query parameters. */
    public function exchange(Rbac $rbac): array
    {
        if (!Bridge::sameOriginPost() || !$this->legacy) {
            throw new HttpException(403, '本站未开启同源旧后台登录。');
        }
        $this->active = null;
        try {
            $family = self::cookieHash(Bridge::FAMILY);
            $pass = self::cookieHash(Bridge::PASS);
            Bridge::cookie(Bridge::PASS, '', 1);
            $this->db->beginTransaction();
            // Validate and lock the issuer's single-use pass BEFORE resolving a local audit ID.
            // Never accept an operator ID, username, role or area from a login request.
            if ($this->unified) {
                $q = $this->db->prepare('SELECT legacy_id,legacy_ucode,login_count,issued_at,valid_until
                    FROM ay_v2_handoffs WHERE family_hash=? AND pass_hash=? AND pass_until>UTC_TIMESTAMP(6)
                    AND revoked_at IS NULL AND valid_until>UTC_TIMESTAMP(6) FOR UPDATE');
                $q->execute([$family, $pass]);
                $ticket = $q->fetch();
                $actor = $ticket ? $this->resolveOperator($ticket) : null;
            } else {
                $q = $this->db->prepare('SELECT u.id,u.display_name,h.valid_until FROM ay_v2_handoffs h
                JOIN ay_v2_admin_links l ON l.legacy_id=h.legacy_id AND l.legacy_ucode=h.legacy_ucode
                JOIN ay_v2_users u ON u.id=l.user_id AND u.active=1
                WHERE h.family_hash=? AND h.pass_hash=? AND h.pass_until>UTC_TIMESTAMP(6)
                  AND h.revoked_at IS NULL AND h.valid_until>UTC_TIMESTAMP(6)
                  AND h.issued_at>=l.linked_at AND h.issued_at>=u.updated_at FOR UPDATE');
                $q->execute([$family, $pass]);
                $actor = $q->fetch();
            }
            if (!$actor) {
                throw new HttpException(403, '本次进入凭证已使用或已过期，请重新进入或直接登录。');
            }
            $user = (int) $actor['id'];
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $ttl = max(900, min(28800, (int) (getenv('ADMIN_V2_TOKEN_TTL') ?: 28800)));
            $expires = min($actor['valid_until'], gmdate('Y-m-d H:i:s', time() + $ttl));
            $this->db->prepare('UPDATE ay_v2_tokens t JOIN ay_v2_handoffs h ON h.token_hash=t.token_hash
                SET t.revoked_at=UTC_TIMESTAMP(6) WHERE h.family_hash=? AND t.revoked_at IS NULL')->execute([$family]);
            $this->db->prepare('UPDATE ay_v2_handoffs SET pass_hash=NULL,pass_until=NULL,token_hash=? WHERE family_hash=?')->execute([$hash, $family]);
            $this->authenticate($user, $hash, $rbac);
            if (!$rbac->permissionCodes($user)) {
                throw new HttpException(403, '当前管理员没有可用权限，请核对原后台角色。');
            }
            $this->db->prepare('INSERT INTO ay_v2_tokens (user_id,token_hash,created_at,expires_at) VALUES (?,?,UTC_TIMESTAMP(6),?)')
                ->execute([$user, $hash, $expires]);
            $this->audit->append(['actor_type'=>'admin','actor_id'=>(string) $user,'actor_label'=>$actor['display_name'],
                'actor_roles'=>array_column($rbac->rolesFor($user), 'code'), 'source'=>'admin_v2','action'=>'auth.legacy.succeeded',
                'object_type'=>'admin_account','object_id'=>(string) $user,'result'=>'success','description'=>'已核对旧后台身份、区域及角色。']);
            $this->db->commit();
            return ['token'=>$token, 'expiresAt'=>$expires];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->active = null;
            if ($e instanceof HttpException) {
                $this->audit->append(['actor_type'=>'anonymous','actor_label'=>'旧后台登录请求','source'=>'admin_v2',
                    'action'=>'auth.legacy.denied','object_type'=>'admin_account','result'=>'denied','description'=>'未能核实有效交接及账号授权。',
                    'detail'=>['status'=>$e->status]]);
            }
            throw $e;
        }
    }

    /** The existing token and audit schema references a stable V2 numeric key. Allocate
     * only this key, not credentials or roles. Never join by name or reuse a local admin. */
    private function resolveOperator(array $ticket): array
    {
        $id = (string) $ticket['legacy_id'];
        $code = (string) $ticket['legacy_ucode'];
        $policy = $this->policy(0, $id, $code);
        if ($policy['count'] !== (int) $ticket['login_count']) {
            throw new HttpException(401, self::INVALID);
        }
        $query = $this->db->prepare('SELECT l.*,u.active FROM ay_v2_admin_links l
            INNER JOIN ay_v2_users u ON l.user_id=u.id WHERE l.legacy_id=? OR l.legacy_ucode=? FOR UPDATE');
        $query->execute([$id,$code]);
        $rows = $query->fetchAll();
        if ($rows) {
            $link = $rows[0];
            if (count($rows)!==1 || (string)$link['legacy_id']!==$id || $link['legacy_ucode']!==$code
                || $link['legacy_created']!==$policy['created'] || !$link['active'] || $ticket['issued_at']<$link['linked_at']) {
                throw new HttpException(409, '管理员记录已变更或停用，请联系站点管理员核对。');
            }
            $user = (int)$link['user_id'];
        } else {
            // The three rows (audit identity, link and session) commit as one. Existing
            // independent credentials remain unreachable and are never overwritten.
            $this->db->prepare("INSERT INTO ay_v2_users (username,display_name,password_hash,created_at,updated_at)
                VALUES (?,?,'!',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
                ->execute(['@operator:'.bin2hex(random_bytes(16)), '管理员 #'.$id]);
            $user = (int)$this->db->lastInsertId();
            $this->db->prepare('INSERT INTO ay_v2_admin_links (user_id,legacy_id,legacy_ucode,legacy_created,linked_at,linked_by)
                VALUES (?,?,?,?,?,?)')->execute([$user,$id,$code,$policy['created'],$ticket['issued_at'],$user]);
            $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$user,'actor_label'=>'管理员 #'.$id,
                'action'=>'auth.identity.initialized','object_type'=>'admin_account','object_id'=>(string)$user,
                'description'=>'首次使用统一管理员身份，登记审计编号。','detail'=>['legacy_id'=>$id]]);
        }
        return ['id'=>$user,'display_name'=>$policy['name'],'valid_until'=>$ticket['valid_until']];
    }

    /** Re-read authoritative membership even when the token itself is still valid. */
    public function authenticate(int $user, string $hash, Rbac $rbac, bool $lock = false): array
    {
        $this->active = null;
        if (!$this->unified && !$this->linked($user)) {
            return [];
        }
        if (!Bridge::sameHost() || !$this->legacy || (!$this->unified && $rbac->isSuperAdmin($user))) {
            throw new HttpException(401, self::INVALID);
        }
        $q = $this->db->prepare('SELECT l.legacy_id,l.legacy_ucode,l.legacy_created,h.login_count
            FROM ay_v2_admin_links l JOIN ay_v2_handoffs h ON h.legacy_id=l.legacy_id AND h.legacy_ucode=l.legacy_ucode
            WHERE l.user_id=? AND h.family_hash=? AND h.token_hash=? AND h.revoked_at IS NULL
              AND h.valid_until>UTC_TIMESTAMP(6) AND h.issued_at>=l.linked_at' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $q->execute([$user, self::cookieHash(Bridge::FAMILY), $hash]);
        $link = $q->fetch();
        if (!$link) {
            throw new HttpException(401, self::INVALID);
        }
        $policy = $this->policy($user, (string) $link['legacy_id'], $link['legacy_ucode']);
        if ($policy['created'] !== $link['legacy_created'] || $policy['count'] !== (int) $link['login_count']) {
            throw new HttpException(401, self::INVALID);
        }
        // A tab may narrow its editorial region. Reapply after a lock/re-read; never
        // accept role, user or an area list supplied by the browser as authority.
        $policy['allAreas'] = $policy['areas'];
        $area = $_SERVER['HTTP_X_CONSOLE_AREA'] ?? '';
        if ($area !== '') {
            if (!in_array($area, $policy['areas'], true)) {
                throw new HttpException(403, '当前工作区域不在授权范围内，请刷新并重新选择。');
            }
            $policy['areas'] = [$area];
            $policy['selectedArea'] = $area;
        }
        if ($this->unified) {
            $policy['grants'] = self::effective($policy, $this->db->query('SELECT code FROM ay_v2_permissions ORDER BY code')->fetchAll(PDO::FETCH_COLUMN));
        }
        $this->active = $policy;
        return ['legacyUserId'=>$policy['id'], 'legacyUcode'=>$policy['code'], '_legacy'=>$policy];
    }

    private static function cookieHash(string $name): string
    {
        $value = $_COOKIE[$name] ?? null;
        if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
            throw new HttpException(401, self::INVALID);
        }
        return hash('sha256', $value);
    }

    public function directoryPolicy(string $id, string $code): array
    {
        if (!$this->unified) throw new HttpException(403, '未启用统一身份。');
        return $this->policy(0, $id, $code);
    }

    private function policy(int $user, string $id, string $code): array
    {
        if (!$this->legacy || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $code)) {
            throw new HttpException(401, self::INVALID);
        }
        $founder = EditorialAccess::isFounder($id, $code) && ($this->unified ||
            ($user > 0 && getenv('ADMIN_V2_BRIDGE_FOUNDER_USER') === (string) $user));
        if (($id === '1' || $code === '10001') && !$founder) {
            throw new HttpException(403, '内置管理员身份不匹配，请核对原后台记录。');
        }
        $q = $this->legacy->prepare('SELECT id,ucode,username,status,create_time,login_count FROM ay_user WHERE ucode=? LIMIT 2');
        $q->execute([$code]);
        $rows = $q->fetchAll();
        if (count($rows) !== 1 || (string) $rows[0]['id'] !== $id || (string) $rows[0]['ucode'] !== $code || (int) $rows[0]['status'] !== 1) {
            throw new HttpException(401, self::INVALID);
        }
        // Keep assigned roles with no URL grants or no remaining definition.
        // Binary projections preserve the exact case of the system role and action.
        $q = $this->legacy->prepare('SELECT DISTINCT CAST(ur.rcode AS BINARY) AS rcode, CAST(r.rcode AS BINARY) AS defined_role,
            CAST(rl.level AS BINARY) AS level FROM ay_user_role ur LEFT JOIN ay_role r ON r.rcode=ur.rcode
            LEFT JOIN ay_role_level rl ON rl.rcode=r.rcode WHERE ur.ucode=? ORDER BY rcode,level');
        $q->execute([$code]);
        $entries = $q->fetchAll();
        $roles = array_values(array_unique(array_column($entries, 'rcode')));
        $levels = [];
        $chief = false;
        $message = false;
        $workbench = [];
        foreach ($entries as $row) {
            $chief = $chief || ($this->unified && $row['rcode'] === EditorialAccess::CHIEF_ROLE
                && $row['defined_role'] === EditorialAccess::CHIEF_ROLE);
            $message = $message || $row['level'] === EditorialAccess::MESSAGE_LEVEL;
            if ($this->unified && $row['rcode'] === $row['defined_role'] && isset(EditorialAccess::WORKBENCH_LEVELS[$row['level']])) {
                $workbench[$row['level']]=true;
            }
            if ($row['level'] === null || $row['level'] === '') continue;
            // Only the literal /Sort/index activates the legacy controller's
            // implicit edit, chapter, royalty and channel grants. The prefixed
            // form alone permits the list, not all of its secondary actions.
            $level = $row['level'] === '/admin/Sort/index' ? $row['level'] : preg_replace('~^/admin/~', '/', $row['level']);
            $levels[$level][] = $row['rcode'];
        }
        $full = $founder || $chief;
        $q = $this->legacy->prepare($full ? 'SELECT acode FROM ay_area ORDER BY acode'
            : 'SELECT DISTINCT a.acode FROM ay_user_role ur JOIN ay_role r ON r.rcode=ur.rcode
              JOIN ay_role_area ra ON ra.rcode=r.rcode JOIN ay_area a ON a.acode=ra.acode WHERE ur.ucode=? ORDER BY a.acode');
        $q->execute($full ? [] : [$code]);
        $areas = array_values(array_filter(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)),
            static fn(string $area): bool => preg_match('/^[a-zA-Z0-9_-]{1,20}$/D', $area) === 1));
        if (!$areas || (!$full && (!$roles || !$levels))) {
            throw new HttpException(403, '旧后台未授权有效区域和角色。');
        }
        return ['userId'=>$user, 'id'=>$id, 'code'=>$code, 'name'=>(string)$rows[0]['username'], 'founder'=>$founder, 'chief'=>$chief,
            'message'=>$message, 'sharedReview'=>isset($workbench[EditorialAccess::SHARED_REVIEW_LEVEL]),
            'workbench'=>$workbench, 'unified'=>$this->unified, 'levels'=>$levels,
            'areas'=>$areas, 'roles'=>$roles, 'count'=>(int) $rows[0]['login_count'], 'created'=>(string) $rows[0]['create_time']];
    }

    public static function fullAccess(?array $policy): bool
    {
        return ($policy['founder'] ?? false) || ($policy['chief'] ?? false);
    }

    /** A V2-only capability with no equivalent legacy action is not a default grant. */
    public static function effective(array $p, array $codes): array
    {
        return array_values(array_filter($codes, static function (string $code) use ($p): bool {
            if ($code === 'authors.message') return self::permits($p, $code);
            if (self::fullAccess($p)) return true;
            return match ($code) {
                'accounts.read'=>isset($p['levels']['/User/index']),
                'roles.read'=>isset($p['levels']['/Role/index']),
                'analytics.site.read'=>isset($p['levels']['/Tj/index']),
                'analytics.readers.read','audit.archive.read','audit.site.read','audit.fields.read',
                'audit.channel.read','system.cache','authors.review'=>false,
                default=>self::permits($p,$code),
            };
        }));
    }

    public static function permits(array $p, string $permission): bool
    {
        $level = $p['levels'];
        $sort = isset($level['/Sort/index']);
        $scopedComments = $sort && isset($level['/MemberComment/index'],$p['workbench'][EditorialAccess::COMMENT_REVIEW_LEVEL]);
        // Even a chief editor uses the independent sending grant. The original
        // recovery account retains its built-in access. The old fixture-only
        // identity provider keeps its historical permission intersection.
        if ($permission === 'authors.message') {
            return ($p['founder'] ?? false) || (($p['unified'] ?? false) ? ($p['message'] ?? false) : $sort);
        }
        if (in_array($permission, ['accounts.read','accounts.manage','roles.read','roles.manage','audit.channel.read'], true)) {
            return self::fullAccess($p);
        }
        if (self::fullAccess($p)) {
            return true;
        }
        return match ($permission) {
            'dashboard.read','audit.read','audit.archive.read','audit.site.read','audit.fields.read','analytics.site.read','analytics.readers.read','profile.read' => true,
            'audit.books.read' => $sort,
            'analytics.legacy.read' => isset($level['/Tj/index']),
            'books.read' => $sort || isset($level['/admin/Sort/index']),
            'books.display.manage','books.edit','books.review','books.create','chapters.read','chapters.review.read',
            'chapters.read.body','chapters.review','chapters.edit','chapters.create','channels.read','channels.manage',
            'royalties.read','analytics.books.read','books.topics.manage','chapters.schedule',
            'books.tags','books.retire','chapters.retire' => $sort,
            'authors.read' => $sort || isset($level['/Member/author']),
            'books.app.manage' => $sort && isset($level['/Content/mod']),
            'authors.status.manage' => isset($level['/Member/mod']),
            'authors.review' => isset($level['/Member/author']),
            'royalties.manage' => $sort,
            'royalties.ledger.manage' => $sort && $p['roles']===['R103'],
            'contracts.read','contracts.manage','contracts.document','contracts.supplement' => isset($level['/BookContract/index']),
            'club.read','club.reports.manage','club.content.manage','club.flags.manage','club.logs.read' => isset($level['/ClubModeration/index']),
            'members.read' => isset($level['/Member/index']),
            'members.create'=>isset($level['/Member/add']),
            'members.generate'=>isset($level['/Member/addnew']),
            'members.retire'=>isset($level['/Member/del'],$level['/Member/mod']),
            'members.status','members.group','members.profile' => isset($level['/Member/mod']),
            'groups.manage' => isset($level['/MemberGroup/index'],$level['/MemberGroup/mod']),
            'orders.read' => isset($level['/Member/order']),
            'withdrawals.read' => isset($level['/Member/tx']),
            'members.benefits.read' => isset($level['/Member/index'],$level['/Member/mod']),
            'comments.read' => isset($level['/MemberComment/index']),
            'comments.replies' => isset($level['/MemberComment/re']) || $scopedComments,
            'comments.manage' => isset($level['/MemberComment/mod']) || $scopedComments,
            'comments.resolve'=>isset($level['/MemberComment/mod'],$level['/MemberComment/index']) || $scopedComments,
            'comments.delete'=>isset($level['/MemberComment/del']) && (!($p['unified'] ?? false) || isset($level['/MemberComment/mod'])),
            'site.read','site.manage' => Catalog::permittedByLegacy($p, $permission),
            'settings.read','settings.manage' => isset($level['/Config/index']),
            'system.read' => isset($level['/Site/server']),
            'system.cache'=>isset($level['/Site/server']),
            'cms.text','cms.publish'=>isset($level['/Single/mod']) || isset($level['/Content/mod']),
            'cms.create'=>isset($level['/Content/add']),
            'cms.batch'=>isset($level['/Content/addbatch'],$level['/Content/add']),
            'forms.read'=>isset($level['/Form/index']),
            'assets.creative'=>isset($level['/Ad/index']) && (isset($level['/Ad/add']) || isset($level['/Ad/edit'])),
            'assets.words.remove'=>isset($level['/Tags/index'],$level['/Tags/del']),
            'app.retire'=>isset($level['/App/index'],$level['/App/del']),
            'assets.retire'=>isset($level['/Tg/index'],$level['/Tg/del']),
            'assets.delete'=>isset($level['/Ad/index'],$level['/Ad/del']) || Catalog::permittedByLegacy($p,$permission),
            'media.read' => isset($level['/File/index']) || ($sort && isset($p['workbench'][EditorialAccess::COVER_CHOICE_LEVEL])),
            'media.upload' => isset($level['/File/index']),
            'catalog.read','catalog.manage','catalog.create','catalog.delete','assets.read','assets.manage','schema.read','schema.manage',
            'app.read','app.manage','app.force' => Catalog::permittedByLegacy($p, $permission),
            default => false,
        };
    }

    /** Read only one explicitly identified operator, never search by login name. User 0 means new V2 account. */
    public function preview(array $actor, int $user, array $input, Rbac $rbac): array
    {
        if ($this->unified) throw new HttpException(403, '管理员统一由原后台维护。');
        if (!$rbac->isSuperAdmin((int)$actor['id']) || $user === (int)$actor['id'] || $user < 0) {
            throw new HttpException(403, '只有独立超级管理员可核对其他账号。');
        }
        if (!Bridge::sameOriginPost() || !$this->legacy) {
            throw new HttpException(409, '请先在同一域名开启旧后台登录交接。');
        }
        $id = $input['legacyId'] ?? null;
        $code = $input['legacyUcode'] ?? null;
        if (!is_string($id) || !is_string($code)) throw new HttpException(422, '请输入旧管理员 ID 和编码。');
        try {
            $p = $this->policy($user, $id, $code);
        } catch (HttpException $e) {
            throw new HttpException(422, $e->status === 401 ? '旧管理员 ID、编码不匹配或已停用。' : $e->getMessage());
        }
        $q = $this->legacy->prepare('SELECT username FROM ay_user WHERE id=? AND ucode=? AND status=1 AND create_time=?');
        $q->execute([$id,$code,$p['created']]);
        $name = $q->fetchColumn();
        if (!$name) throw new HttpException(409, '旧身份已变化。');
        $q = $this->db->prepare('SELECT 1 FROM ay_v2_admin_links WHERE legacy_id=? OR legacy_ucode=? OR user_id=?');
        $q->execute([$id,$code,$user]);
        if ($q->fetchColumn()) throw new HttpException(409, '该身份已有绑定，禁止重复绑定。');
        $info = ['legacyId'=>$id,'legacyUcode'=>$code,'name'=>$name,'roles'=>$p['roles'],'areas'=>$p['areas']];
        return $info + ['created'=>$p['created'],'version'=>hash('sha256',json_encode([
            (int)$actor['id'],$user,$info,$p['created'],$p['levels']
        ],JSON_THROW_ON_ERROR))];
    }

    /** V2 identity and grant creation must roll back together, including any failed old-account check. */
    public function bindInTransaction(array $actor, int $user, array $input, Rbac $rbac, bool $new): void
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Identity link requires a locked account.');
        $info = $this->preview($actor,$new ? 0 : $user,$input,$rbac);
        if (($input['version'] ?? null) !== $info['version']) {
            throw new HttpException(409, '待绑定的身份、区域或角色已变化，请重新核对。');
        }
        try {
            $this->db->prepare('INSERT INTO ay_v2_admin_links (user_id,legacy_id,legacy_ucode,legacy_created,linked_at,linked_by)
                VALUES (?,?,?,?,UTC_TIMESTAMP(6),?)')->execute([$user,$info['legacyId'],$info['legacyUcode'],$info['created'],$actor['id']]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new HttpException(409, '身份已绑定，请核对当前账号。');
            throw $e;
        }
        $status = $this->describe($user,$rbac->permissionCodes($user));
        if (!$status || !$status['enabled'] || !$status['permissions']) {
            throw new HttpException(409,'旧账号与 V2 未形成有效权限交集，请核对身份和所选角色。');
        }
    }

    /** Supply both numeric keys. No username lookup, privilege cloning or implicit creation. */
    public function change(array $actor, int $user, array $input, Rbac $rbac): array
    {
        if ($this->unified) throw new HttpException(403, '管理员统一由原后台维护。');
        $id = $input['legacyId'] ?? null;
        $code = $input['legacyUcode'] ?? null;
        $unlink = ($input['action'] ?? '') === 'unlink';
        if (!$rbac->isSuperAdmin((int) $actor['id']) || $user === (int) $actor['id']) {
            throw new HttpException(403, '仅独立超级管理员可维护其他账号的绑定。');
        }
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id)
            || !is_string($code) || !preg_match('/^[1-9][0-9]{0,17}$/D', $code) || !in_array($input['action'] ?? null, ['link','unlink'], true)
            || array_diff(array_keys($input), ['legacyId','legacyUcode','action','version'])) {
            throw new HttpException(422, '请明确指定旧管理员 ID、编码及绑定动作。');
        }
        $this->db->beginTransaction();
        try {
            $rbac->lockSuperAdmin((int) $actor['id']);
            $q = $this->db->prepare('SELECT id,active,display_name FROM ay_v2_users WHERE id=? FOR UPDATE');
            $q->execute([$user]);
            $target = $q->fetch();
            if (!$target || $rbac->isSuperAdmin($user)) {
                throw new HttpException(409, '账号不存在或为独立超级管理员。');
            }
            if ($unlink) {
                $q = $this->db->prepare('DELETE FROM ay_v2_admin_links WHERE user_id=? AND legacy_id=? AND legacy_ucode=?');
                $q->execute([$user, $id, $code]);
                if ($q->rowCount() !== 1) {
                    throw new HttpException(409, '绑定已变化，请刷新账号列表。');
                }
            } else {
                if (!Bridge::sameHost() || !$target['active']) {
                    throw new HttpException(409, '请启用账号及本站同源交接后再绑定。');
                }
                $this->bindInTransaction($actor,$user,$input,$rbac,false);
            }
            $this->db->prepare('UPDATE ay_v2_users SET active=?,updated_at=GREATEST(UTC_TIMESTAMP(6),updated_at+INTERVAL 1 MICROSECOND) WHERE id=?')
                ->execute([$unlink ? 0 : 1, $user]);
            $this->db->prepare('UPDATE ay_v2_tokens SET revoked_at=UTC_TIMESTAMP(6) WHERE user_id=? AND revoked_at IS NULL')->execute([$user]);
            $this->audit->append(['actor_type'=>'admin','actor_id'=>(string) $actor['id'],'actor_label'=>$actor['display_name'],
                'actor_roles'=>$actor['roles'],'source'=>'admin_v2','action'=>$unlink?'admin_account.unlinked':'admin_account.linked',
                'object_type'=>'admin_account','object_id'=>(string) $user,'object_label'=>$target['display_name'],'result'=>'success',
                'description'=>$unlink?'解除旧后台身份绑定、停用账号并撤销登录。':'绑定旧后台身份并撤销原有登录。',
                'detail'=>['legacy_id'=>$id,'legacy_ucode'=>$code]]);
            $this->db->commit();
            return ['linked'=>!$unlink];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new HttpException(409, '该身份已有绑定，禁止重复绑定。');
            }
            throw $e;
        }
    }

    /** A live, non-mutating diagnostic for the account panel. */
    public function describe(int $user, array $permissions): ?array
    {
        $q = $this->db->prepare('SELECT legacy_id,legacy_ucode,legacy_created FROM ay_v2_admin_links WHERE user_id=?');
        $q->execute([$user]);
        $link = $q->fetch();
        if (!$link) {
            return null;
        }
        $info = ['legacyId'=>(string) $link['legacy_id'], 'legacyUcode'=>$link['legacy_ucode']];
        try {
            $policy = $this->policy($user, $info['legacyId'], $info['legacyUcode']);
            if ($policy['created'] !== $link['legacy_created'] || !Bridge::sameHost()) {
                throw new HttpException(403, self::INVALID);
            }
            $granted = array_values(array_filter($permissions, static fn(string $code) => self::permits($policy, $code)));
            return $info + ['enabled'=>true,'roles'=>$policy['roles'],'areas'=>$policy['areas'],
                'permissions'=>$granted,'excluded'=>array_values(array_diff($permissions,$granted))];
        } catch (\Throwable) {
            return $info + ['enabled'=>false,'roles'=>[],'areas'=>[],'permissions'=>[],'excluded'=>$permissions];
        }
    }
}
