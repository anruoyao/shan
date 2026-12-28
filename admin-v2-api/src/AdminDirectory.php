<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** Read the source directory, including administrators who have never opened V2. */
final class AdminDirectory
{
    public function __construct(private PDO $reader, private LegacyIdentity $identity, private Rbac $rbac)
    {
    }

    public function page(string $section, int $current, int $size, string $keyword): array
    {
        $staff = $section === 'accounts';
        $from = $staff ? 'ay_user u' : 'ay_role r';
        $select = $staff ? 'u.id,u.username AS name,u.realname,u.ucode AS code,u.status AS active,u.login_count,u.update_time' : 'r.id,r.rcode AS code,r.name,r.description';
        $order = $staff ? 'u.id' : 'r.rcode';
        $where = $staff ? '(u.username LIKE ? OR u.ucode LIKE ?)' : 'r.rcode LIKE ?';
        $prefix = addcslashes($keyword, '\\%_').'%';
        $params = $staff ? [$prefix,$prefix] : [$prefix];
        $total = (int)ConsoleOperation::query($this->reader, "SELECT COUNT(*) FROM $from WHERE $where", $params)->fetchColumn();
        $rows = ConsoleOperation::query($this->reader, "SELECT $select FROM $from WHERE $where ORDER BY $order LIMIT ? OFFSET ?",
            [...$params,$size,($current-1)*$size])->fetchAll();
        if ($rows) {
            $codes = array_column($rows, 'code');
            $marks = implode(',', array_fill(0,count($codes),'?'));
            $queries = $staff ? ['roles'=>"SELECT ur.ucode,ur.rcode FROM ay_user_role ur JOIN ay_role r ON r.rcode=ur.rcode WHERE ur.ucode IN ($marks)"]
                : ['areas'=>"SELECT ra.rcode,ra.acode FROM ay_role_area ra JOIN ay_area a ON a.acode=ra.acode WHERE ra.rcode IN ($marks)",
                   'levels'=>"SELECT rcode,level FROM ay_role_level WHERE rcode IN ($marks) AND level<>''"];
            foreach ($queries as $field=>$sql) {
                $groups = ConsoleOperation::query($this->reader, $sql.' ORDER BY 1,2', $codes)->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
                foreach ($rows as &$row) $row[$field] = array_values(array_unique($groups[$row['code']] ?? []));
                unset($row);
            }
        }
        return ['records'=>$rows,'total'=>$total,'current'=>$current,'size'=>$size];
    }

    public function permissions(string $id): array
    {
        $code = ConsoleOperation::query($this->reader,'SELECT ucode FROM ay_user WHERE id=? AND status=1',[$id])->fetchColumn();
        if (!$code) throw new HttpException(404,'管理员不存在或已停用。');
        try {
            $policy = $this->identity->directoryPolicy($id,(string)$code);
        } catch (HttpException $e) {
            throw new HttpException(409, '管理员身份、角色或区域不完整，请在原后台核对。');
        }
        $labels = array_column($this->rbac->availablePermissions(),'label','code');
        $permissions = LegacyIdentity::effective($policy,array_keys($labels));
        return ['name'=>$policy['name'],'roles'=>$policy['roles'],'areas'=>$policy['areas'],'founder'=>$policy['founder'],'chief'=>$policy['chief'],
            'actions'=>array_map(static fn(string $p): array => ['code'=>$p,'label'=>$labels[$p]], $permissions)];
    }
}
