<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use Closure;
use PDO;
use ShanEditorialAccess as EditorialAccess;

/**
 * Editor for the authoritative old administrator directory.
 *
 * The old ACL tables are MyISAM on the live site. Every write is therefore
 * serialized with a short explicit table lock and registered in the V2
 * operation ledger; this class never pretends the two databases are atomic.
 */
final class LegacyRbacDesk
{
    public function __construct(
        private PDO $reader,
        private LegacyIdentity $identity,
        private Rbac $rbac,
        private ConsoleOperation $operations,
    ) {
    }

    public function meta(): array
    {
        $areas = $this->reader->query(
            'SELECT acode,pcode,name,is_default FROM ay_area ORDER BY pcode,acode'
        )->fetchAll();
        $roles = $this->reader->query(
            'SELECT id,rcode,name,description FROM ay_role ORDER BY rcode,id'
        )->fetchAll();
        return [
            'writeEnabled' => ConsoleOperation::ready('LEGACY_RBAC'),
            'areas' => array_map(static fn(array $row): array => [
                'code' => (string) $row['acode'], 'parent' => (string) $row['pcode'],
                'name' => (string) $row['name'], 'default' => (string) $row['is_default'] === '1',
            ], $areas),
            'roles' => array_map(static fn(array $row): array => [
                'id' => (int) $row['id'], 'code' => (string) $row['rcode'],
                'name' => (string) $row['name'], 'description' => (string) $row['description'],
            ], $roles),
            'menus' => self::menus($this->reader),
        ];
    }

    private static function menus(PDO $db): array
    {
        $menus = $db->query('SELECT mcode,pcode,name,url,status FROM ay_menu ORDER BY sorting,id')->fetchAll();
        $labels = $db->query("SELECT value,item FROM ay_type WHERE tcode='T101' ORDER BY sorting,id")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $byMenu = [];
        foreach ($db->query('SELECT mcode,action FROM ay_menu_action ORDER BY id') as $action) {
            $byMenu[$action['mcode']][$action['action']] = true;
        }
        foreach ($menus as &$menu) {
            $url = (string) $menu['url'];
            $menu['actions'] = self::validPath($url) ? [['label'=>'浏览','level'=>$url]] : [];
            // The old editor takes the prefix up to the third slash, including
            // /admin/Controller/ even when the browse URL has extra parameters.
            $parts = explode('/', $url, 4);
            if (count($parts) !== 4) continue;
            foreach (array_intersect_key($labels, $byMenu[$menu['mcode']] ?? []) as $action => $label) {
                $path = implode('/', array_slice($parts, 0, 3)) . '/' . $action;
                if (self::validPath($path)) $menu['actions'][] = ['label'=>(string)$label,'level'=>$path];
            }
        }
        unset($menu);
        $menus[] = ['mcode'=>'author-message','pcode'=>'0','name'=>'作者联络','url'=>'','status'=>1,
            'actions'=>[['label'=>'给作者发送站内信','level'=>EditorialAccess::MESSAGE_LEVEL]]];
        $menus[] = ['mcode'=>'shared-review','pcode'=>'0','name'=>'审稿工作台','url'=>'','status'=>1,
            'actions'=>array_map(static fn(string $level,string $label): array => ['label'=>$label,'level'=>$level],
                array_keys(EditorialAccess::WORKBENCH_LEVELS),array_values(EditorialAccess::WORKBENCH_LEVELS))];
        return $menus;
    }

    public function account(string $id): array
    {
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $id)) {
            throw new HttpException(422, '管理员编号无效。');
        }
        $row = $this->accountFrom($this->reader, $id);
        $row['version'] = ConsoleOperation::version(self::accountSnapshot($row));
        return $row;
    }

    public function role(string $rcode): array
    {
        $rcode = self::roleCode($rcode);
        return $this->roleSnapshot($this->reader, $rcode);
    }

    public function createAccount(array $actor, array $input): array
    {
        $this->requireDirectoryAdmin($actor);
        self::only($input, ['username','realname','password','status','roles','operationId','confirm']);
        $username = self::text($input['username'] ?? null, 1, 30, '管理员账号');
        if (!preg_match('/\A[\x{4e00}-\x{9fa5}\w.@-]+\z/u', $username)) {
            throw new HttpException(422, '登录账号须符合原后台的命名规则。');
        }
        $realname = self::text($input['realname'] ?? null, 1, 30, '真实姓名');
        $password = self::password($input['password'] ?? null);
        $status = self::status($input['status'] ?? 1);
        $roles = self::roles($input['roles'] ?? null);
        // Keep the original login format; do not copy a password into V2 or the operation ledger.
        require_once dirname(__DIR__, 2) . '/core/function/handle.php';
        $credential = \encrypt_string(\escape_string($password));
        unset($input['password'], $password);
        return $this->operations->run('LEGACY_RBAC', $actor, $input,
            'admin_account.created', 'legacy_admin_account', '0', '', ['accounts.manage'],
            function (PDO $writer, array $current) use ($username, $realname, $credential, $status, $roles): array {
                return $this->locked($writer, $current, ['ay_user','ay_user_role'], ['ay_role'], function () use ($writer, $current, $username, $realname, $credential, $status, $roles): array {
                    $this->assertKnownRoles($writer, $roles);
                    if (ConsoleOperation::query($writer, 'SELECT 1 FROM ay_user WHERE username=? LIMIT 1', [$username])->fetchColumn()) {
                        throw new HttpException(409, '管理员账号已存在。');
                    }
                    $ucode = self::nextCode($writer, 'ay_user', 'ucode', '', 10001);
                    $name = self::actorName($current);
                    ConsoleOperation::query($writer,
                        'INSERT INTO ay_user (ucode,username,realname,password,status,login_count,last_login_ip,create_user,update_user,create_time,update_time)
                         VALUES (?,?,?,?,0,0,\'0\',?,?,NOW(),NOW())', [$ucode,$username,$realname,$credential,$name,$name]);
                    $id = (int)$writer->lastInsertId();
                    self::changeLinks($writer, 'ay_user_role', 'ucode', 'rcode', $ucode, [], $roles);
                    if ($status) ConsoleOperation::query($writer, 'UPDATE ay_user SET status=1 WHERE id=?', [$id]);
                    return ['created'=>$id, 'after'=>['ucode'=>$ucode,'username'=>$username,'realname'=>$realname,'status'=>$status,'roles'=>$roles]];
                });
            });
    }

    public function updateAccount(array $actor, string $id, array $input): array
    {
        $this->requireDirectoryAdmin($actor);
        self::only($input, ['realname','status','roles','version','operationId','confirm']);
        $before = $this->account($id);
        if ((string) ($actor['_legacy']['id'] ?? '') === $id || $id === '1' || (string) ($before['ucode'] ?? '') === '10001') {
            throw new HttpException(403, '不能在新后台修改当前总编或内置管理员。');
        }
        $realname = array_key_exists('realname', $input) ? self::text($input['realname'], 1, 30, '真实姓名') : (string) $before['realname'];
        $status = array_key_exists('status', $input) ? self::status($input['status']) : (int) $before['status'];
        $roles = array_key_exists('roles', $input) ? self::roles($input['roles']) : array_column($before['roles'], 'code');
        return $this->operations->run('LEGACY_RBAC', $actor, $input,
            'admin_account.updated', 'legacy_admin_account', (string) $before['ucode'], '', ['accounts.manage'],
            function (PDO $writer, array $current) use ($before, $realname, $status, $roles, $input): array {
                $change = $this->locked($writer, $current, ['ay_user','ay_user_role'], ['ay_role'], function () use ($writer, $current, $before, $realname, $status, $roles, $input): array {
                    $this->assertKnownRoles($writer, $roles);
                    $fresh = $this->accountFrom($writer, (string) $before['id']);
                    ConsoleOperation::compare(self::accountSnapshot($fresh), $input['version'] ?? null);
                    if ((string) $fresh['ucode'] === '10001') throw new HttpException(403, '内置管理员不可修改。');
                    if (!$status) ConsoleOperation::query($writer, 'UPDATE ay_user SET status=0 WHERE id=?', [$fresh['id']]);
                    self::changeLinks($writer, 'ay_user_role', 'ucode', 'rcode', (string)$fresh['ucode'], array_column($fresh['roles'], 'code'), $roles);
                    ConsoleOperation::query($writer, 'UPDATE ay_user SET realname=?,status=?,update_user=?,update_time=NOW() WHERE id=?',
                        [$realname,$status,self::actorName($current),$fresh['id']]);
                    return ['before' => self::accountSnapshot($fresh), 'after' => [
                        'ucode' => (string) $fresh['ucode'], 'realname' => $realname, 'status' => $status, 'roles' => $roles,
                    ]];
                });
                if ($change['before']['status'] !== $status) $this->identity->revokeDirectoryHandoffs((string)$before['ucode']);
                return $change;
            });
    }

    public function createRole(array $actor, array $input): array
    {
        $this->requireDirectoryAdmin($actor);
        self::only($input, ['name','description','areas','levels','operationId','confirm']);
        $name = self::text($input['name'] ?? null, 1, 30, '角色名称');
        $description = self::text($input['description'] ?? '', 0, 50, '角色说明');
        $areas = self::areas($input['areas'] ?? null);
        $levels = self::levels($input['levels'] ?? null);
        return $this->operations->run('LEGACY_RBAC', $actor, $input,
            'role.created', 'legacy_role', '0', '', ['roles.manage'],
            function (PDO $writer, array $current) use ($name, $description, $areas, $levels): array {
                return $this->locked($writer, $current, ['ay_role','ay_role_area','ay_role_level'], ['ay_user','ay_area','ay_menu','ay_menu_action','ay_type'], function () use ($writer, $current, $name, $description, $areas, $levels): array {
                    $this->assertKnownAreas($writer, $areas);
                    self::assertKnownLevels($writer, $levels, []);
                    // The system role code must never be reassigned to a new custom role.
                    $rcode = self::nextCode($writer, 'ay_role', 'rcode', 'R', (int) substr(EditorialAccess::CHIEF_ROLE, 1));
                    ConsoleOperation::query($writer, 'INSERT INTO ay_role (rcode,name,description,create_user,update_user,create_time,update_time) VALUES (?,?,?,?,?,NOW(),NOW())',
                        [$rcode,$name,$description,self::actorName($current),self::actorName($current)]);
                    $id = (int) $writer->lastInsertId();
                    self::changeLinks($writer, 'ay_role_area', 'rcode', 'acode', $rcode, [], $areas);
                    self::changeLinks($writer, 'ay_role_level', 'rcode', 'level', $rcode, [], $levels);
                    return ['created' => $id, 'after' => ['rcode'=>$rcode,'name'=>$name,'areas'=>$areas,'levels'=>$levels]];
                });
            });
    }

    public function updateRole(array $actor, string $rcode, array $input): array
    {
        $this->requireDirectoryAdmin($actor);
        $rcode = self::roleCode($rcode);
        self::only($input, ['name','description','areas','levels','version','operationId','confirm']);
        $before = $this->role($rcode);
        $name = self::text($input['name'] ?? $before['name'], 1, 30, '角色名称');
        $description = self::text($input['description'] ?? $before['description'], 0, 50, '角色说明');
        $areas = array_key_exists('areas', $input) ? self::areas($input['areas']) : $before['areas'];
        $levels = array_key_exists('levels', $input) ? self::levels($input['levels']) : $before['levels'];
        return $this->operations->run('LEGACY_RBAC', $actor, $input,
            'role.permissions.updated', 'legacy_role', $rcode, '', ['roles.manage'],
            function (PDO $writer, array $current) use ($rcode, $name, $description, $areas, $levels, $input): array {
                return $this->locked($writer, $current, ['ay_role','ay_role_area','ay_role_level'], ['ay_user','ay_area','ay_menu','ay_menu_action','ay_type'], function () use ($writer, $current, $rcode, $name, $description, $areas, $levels, $input): array {
                    $fresh = $this->roleSnapshot($writer, $rcode);
                    ConsoleOperation::compare(self::roleSnapshotForVersion($fresh), $input['version'] ?? null);
                    $this->assertKnownAreas($writer, $areas);
                    self::assertKnownLevels($writer, $levels, $fresh['levels']);
                    // Remove superseded access in both dimensions before granting either.
                    self::changeLinks($writer, 'ay_role_level', 'rcode', 'level', $rcode, $fresh['levels'], array_intersect($fresh['levels'], $levels));
                    self::changeLinks($writer, 'ay_role_area', 'rcode', 'acode', $rcode, $fresh['areas'], array_intersect($fresh['areas'], $areas));
                    self::changeLinks($writer, 'ay_role_area', 'rcode', 'acode', $rcode, $fresh['areas'], array_merge($fresh['areas'], $areas));
                    self::changeLinks($writer, 'ay_role_level', 'rcode', 'level', $rcode, $fresh['levels'], array_merge($fresh['levels'], $levels));
                    ConsoleOperation::query($writer, 'UPDATE ay_role SET name=?,description=?,update_user=?,update_time=NOW() WHERE rcode=?',
                        [$name,$description,self::actorName($current),$rcode]);
                    return ['before'=>self::roleSnapshotForVersion($fresh),'after'=>[
                        'rcode'=>$rcode,'name'=>$name,'description'=>$description,'areas'=>$areas,'levels'=>$levels,
                    ]];
                });
            });
    }

    private function requireDirectoryAdmin(array $actor): void
    {
        if (!$this->identity->unified) throw new HttpException(403, '旧账号统一登录未启用。');
        if (!$this->rbac->isSuperAdmin((int) ($actor['id'] ?? 0))) {
            throw new HttpException(403, '只有总编或内置管理员可以维护管理员权限。');
        }
    }

    private function roleSnapshot(PDO $db, string $rcode): array
    {
        $query = $db->prepare('SELECT id,rcode,name,description FROM ay_role WHERE rcode=?');
        $query->execute([$rcode]);
        $row = $query->fetch();
        if (!$row) throw new HttpException(404, '角色不存在。');
        $areas = $db->prepare('SELECT acode FROM ay_role_area WHERE rcode=? ORDER BY acode');
        $areas->execute([$rcode]);
        $levels = $db->prepare('SELECT level FROM ay_role_level WHERE rcode=? ORDER BY level');
        $levels->execute([$rcode]);
        $snapshot = ['id'=>(int)$row['id'],'code'=>$rcode,'name'=>(string)$row['name'],'description'=>(string)$row['description'],
            'areas'=>array_values(array_map('strval',$areas->fetchAll(PDO::FETCH_COLUMN))),
            'levels'=>array_values(array_map('strval',$levels->fetchAll(PDO::FETCH_COLUMN)))];
        $snapshot['version'] = ConsoleOperation::version(self::roleSnapshotForVersion($snapshot));
        return $snapshot;
    }

    private function accountFrom(PDO $db, string $id): array
    {
        $q = $db->prepare('SELECT id,ucode,username,realname,status,login_count,update_time FROM ay_user WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        if (!$row) throw new HttpException(404, '管理员不存在。');
        $r = $db->prepare('SELECT DISTINCT ay_user_role.rcode,ay_role.name FROM ay_user_role LEFT JOIN ay_role ON ay_role.rcode=ay_user_role.rcode WHERE ay_user_role.ucode=? ORDER BY ay_user_role.rcode');
        $r->execute([$row['ucode']]);
        $row['id']=(int)$row['id']; $row['status']=(int)$row['status']; $row['login_count']=(int)$row['login_count'];
        $row['roles']=array_map(static fn(array $role): array=>['code'=>(string)$role['rcode'],'name'=>(string)$role['name']],$r->fetchAll());
        return $row;
    }

    private static function accountSnapshot(array $row): array
    {
        return ['id'=>(int)$row['id'],'ucode'=>(string)$row['ucode'],'username'=>(string)$row['username'],
            'realname'=>(string)$row['realname'],'status'=>(int)$row['status'],
            'roles'=>array_values(array_map(static fn(array $role): string=>(string)($role['code'] ?? $role['rcode'] ?? ''),$row['roles'] ?? []))];
    }

    private static function roleSnapshotForVersion(array $row): array
    {
        return ['id'=>(int)$row['id'],'code'=>(string)$row['code'],'name'=>(string)$row['name'],
            'description'=>(string)$row['description'],'areas'=>array_values(array_map('strval',$row['areas'])),
            'levels'=>array_values(array_map('strval',$row['levels']))];
    }

    /** Table/column names are internal constants, never request fields. */
    private static function changeLinks(PDO $db, string $table, string $owner, string $value, string $code, array $before, array $after): void
    {
        $removed = array_values(array_unique(array_diff($before, $after)));
        if ($removed) {
            $marks = implode(',', array_fill(0, count($removed), '?'));
            ConsoleOperation::query($db, "DELETE FROM $table WHERE $owner=? AND BINARY $value IN ($marks)", [$code, ...$removed]);
        }
        $added = array_values(array_unique(array_diff($after, $before)));
        if ($added) {
            $marks = implode(',', array_fill(0, count($added), '(?,?)'));
            $values = [];
            foreach ($added as $item) array_push($values, $code, $item);
            ConsoleOperation::query($db, "INSERT INTO $table ($owner,$value) VALUES $marks", $values);
        }
    }

    private function assertKnownRoles(PDO $db, array $roles): void
    {
        $marks = implode(',', array_fill(0, count($roles), '?'));
        $count = ConsoleOperation::query($db, "SELECT COUNT(*) FROM ay_role WHERE BINARY rcode IN ($marks)", $roles)->fetchColumn();
        if ((int) $count !== count($roles)) throw new HttpException(422, '编辑组列表包含不存在的角色。');
    }

    private function assertKnownAreas(PDO $db, array $areas): void
    {
        $marks = implode(',', array_fill(0, count($areas), '?'));
        $count = ConsoleOperation::query($db, "SELECT COUNT(*) FROM ay_area WHERE BINARY acode IN ($marks)", $areas)->fetchColumn();
        if ((int) $count !== count($areas)) throw new HttpException(422, '管辖区域列表包含不存在的区域。');
    }

    private static function assertKnownLevels(PDO $db, array $levels, array $existing): void
    {
        $known = array_fill_keys($existing, true);
        foreach (self::menus($db) as $menu) {
            foreach ($menu['actions'] as $action) $known[$action['level']] = true;
        }
        foreach ($levels as $level) {
            if (!isset($known[$level])) throw new HttpException(422, '只能新增现有菜单定义中的权限。');
        }
    }

    private function locked(PDO $db, array $actor, array $writes, array $reads, Closure $callback): array
    {
        $reads = array_diff(array_unique([...$reads, 'ay_user','ay_user_role','ay_role']), $writes);
        $names = implode(',', [...array_map(static fn(string $t): string => "$t WRITE", $writes),
            ...array_map(static fn(string $t): string => "$t READ", $reads)]);
        $db->exec('SET SESSION lock_wait_timeout=3');
        $db->exec('LOCK TABLES '.$names);
        try {
            // The actor could have waited for a lock after the central token check.
            $policy = $actor['_legacy'] ?? [];
            $row = ConsoleOperation::query($db, 'SELECT ucode,status,create_time,login_count FROM ay_user WHERE id=?', [$policy['id'] ?? 0])->fetch();
            if (!LegacyIdentity::fullAccess($policy) || !$row || (string)$row['ucode'] !== $policy['code']
                || (int)$row['status'] !== 1 || (string)$row['create_time'] !== $policy['created']
                || (int)$row['login_count'] !== $policy['count']) {
                throw new HttpException(403, '总管理员身份已改变，请重新登录。');
            }
            if (!$policy['founder'] && !ConsoleOperation::query($db, 'SELECT 1 FROM ay_user_role JOIN ay_role ON ay_role.rcode=ay_user_role.rcode
                WHERE ay_user_role.ucode=? AND BINARY ay_user_role.rcode=? AND BINARY ay_role.rcode=? LIMIT 1',
                [$policy['code'], EditorialAccess::CHIEF_ROLE, EditorialAccess::CHIEF_ROLE])->fetchColumn()) {
                throw new HttpException(403, '总编角色已撤销，请刷新权限。');
            }
            return $callback();
        } finally {
            $db->exec('UNLOCK TABLES');
        }
    }

    private static function levels(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > 500) throw new HttpException(422, '至少选择一项菜单权限。');
        foreach ($values as $value) {
            if (!is_string($value) || !self::validPath($value)) throw new HttpException(422, '角色权限路径无效。');
        }
        return array_values(array_unique($values));
    }

    private static function roles(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > 32) throw new HttpException(422, '至少选择一个编辑组。');
        $result=[];
        foreach ($values as $value) {
            if (!is_string($value)) throw new HttpException(422, '角色编码无效。');
            $code=self::roleCode($value);
            if (!in_array($code,$result,true)) $result[]=$code;
        }
        return $result;
    }

    private static function areas(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !$values || count($values)>100) throw new HttpException(422, '至少选择一个管辖区域。');
        $result=[];
        foreach ($values as $value) {
            if (!is_string($value) || !preg_match('/\A[a-zA-Z0-9_-]{1,20}\z/D',$value)) throw new HttpException(422,'区域编码无效。');
            if (!in_array($value,$result,true)) $result[]=$value;
        }
        return $result;
    }

    private static function roleCode(string $value): string
    {
        $value=trim($value);
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,19}\z/D',$value)) throw new HttpException(422,'角色编码无效。');
        return $value;
    }

    private static function text(mixed $value,int $min,int $max,string $label): string
    {
        if (!is_string($value)) throw new HttpException(422,$label.'必须为文本。');
        $value=trim($value);
        $length=mb_strlen($value,'UTF-8');
        if (!mb_check_encoding($value, 'UTF-8') || $length<$min || $length>$max
            || preg_match('/[\x00-\x1f\x7f<>"\'&{}\[\]\\\\]/',$value)) throw new HttpException(422,$label.'长度或内容无效。');
        return $value;
    }

    private static function password(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[!-~]{12,72}\z/D',$value)
            || preg_match('/x3c|x3e|pboot:(if|sql)|(?:GET|POST)\[/i',$value)) {
            throw new HttpException(422,'初始密码需为 12 至 72 位可打印半角字符，不能包含空格或旧登录会改写的片段。');
        }
        return $value;
    }

    private static function status(mixed $value): int
    {
        if ($value===true || $value===1 || $value==='1') return 1;
        if ($value===false || $value===0 || $value==='0') return 0;
        throw new HttpException(422,'账号状态无效。');
    }

    private static function only(array $input,array $allowed): void
    {
        if (array_diff(array_keys($input),$allowed)) throw new HttpException(422,'请求包含不支持的字段。');
    }

    private static function actorName(array $actor): string
    {
        $name=trim((string)($actor['_legacy']['name'] ?? $actor['display_name'] ?? '管理员'));
        return mb_substr($name,0,30,'UTF-8');
    }

    private static function nextCode(PDO $db, string $table, string $column, string $prefix, int $floor): string
    {
        $max = $floor;
        foreach ($db->query("SELECT $column FROM $table")->fetchAll(PDO::FETCH_COLUMN) as $code) {
            if (preg_match('/\A' . $prefix . '([0-9]{1,18})\z/Di', (string)$code, $match)) $max = max($max, (int)$match[1]);
        }
        if ($max >= 999999999999999999) throw new HttpException(409, '管理员或角色编码已用尽。');
        return $prefix . ($max + 1);
    }

    private static function validPath(string $path): bool
    {
        return strlen($path) <= 50 && preg_match('~\A(/[a-zA-Z0-9_-]+)+\z~D', $path) === 1;
    }
}
