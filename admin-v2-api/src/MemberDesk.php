<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** A distinct site-wide support grant. Never edit existing credentials or balances. */
final class MemberDesk
{
    private const FIELDS = 'm.id,m.ucode,m.nickname,m.gid,m.status,m.register_time';

    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    public static function pageNumber(array $input): int
    {
        $page = filter_var($input['current'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]);
        if (!$page) {
            throw new HttpException(422, '页码无效。');
        }
        return $page;
    }

    public static function keyword(array $input): string
    {
        $word = $input['keyword'] ?? '';
        if (!is_string($word) || mb_strlen($word) > 100 || !mb_check_encoding($word, 'UTF-8')) {
            throw new HttpException(422, '搜索条件限 100 字。');
        }
        return trim($word);
    }

    public static function prefix(string $word): string
    {
        return strtr($word, ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    }

    private static function archived(): bool
    {
        return getenv('ADMIN_V2_MEMBER_ARCHIVE_ENABLED')==='1';
    }

    private static function source(): string
    {
        return ' FROM ay_member m'.(self::archived()?' LEFT JOIN ay_member_retirement rt ON rt.member_id=m.id AND rt.ucode=m.ucode':'');
    }

    private static function fields(): string
    {
        return self::FIELDS.(self::archived()?',rt.retired_at':'');
    }

    /** One independent receipt per account, even for the bounded batch UI. Only
     * the base reader group is eligible; activation is a separate permission. */
    public function enrol(array $actor,array $input): array
    {
        $action=$input['action'] ?? null;
        if (!isset($actor['_legacy']) || getenv('ADMIN_V2_MEMBER_ENROL_ENABLED')!=='1') throw new HttpException(403,'会员开户未启用或未使用联动身份。');
        $login=$input['login'] ?? null;
        $nickname=$input['nickname'] ?? null;
        $password=$input['password'] ?? null;
        if (array_diff(array_keys($input),['action','login','nickname','password','operationId','confirm'])
            || !in_array($action,['create','generate'],true) || !is_string($login) || !is_string($password) || !is_string($nickname)
            || !preg_match('/^[a-z][a-z0-9_]{5,19}$/D',$login) || !preg_match('/^[\p{Han}a-zA-Z0-9_·-]{2,20}$/uD',$nickname)
            || LegacyReadModel::publicName($nickname)!==$nickname || !preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{16,24}$/D',$password)
            || stripos($password,$login)!==false || stripos($nickname,$password)!==false
            || ($action==='generate' && (!preg_match('/^mb[a-f0-9]{16}$/D',$login) || $nickname!=='读者'.substr($login,-6)))) {
            throw new HttpException(422,'请核对账号、昵称和独立生成的初始口令，不可夹带联系方式、权益或卡期。');
        }
        // Only the existing reader site understands this legacy format. Never
        // reuse it for V2 admins, disclose it in a response or persist a plain password.
        $hash=md5(md5($password));
        unset($input['login'],$input['password'],$input['nickname'],$password);
        return $this->operations->run('MEMBERS',$actor,$input,'member.'.$action,'member','0','',['members.read','members.'.$action],
            static function(PDO $db,array $current) use ($login,$nickname,$hash) {
                if (empty($current['_legacy'])) throw new HttpException(403,'请重新核实联动身份。');
                Op::requireInnoDB($db,'ay_member');
                $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $db->beginTransaction();
                if (!$db->query("SELECT 1 FROM ay_member_group WHERE gcode='1' AND status='1' AND lscore=0")->fetchColumn()) {
                    throw new HttpException(409,'未启用普通基础组 1，无法开户。');
                }
                $code=max(5,1+(int)$db->query('SELECT ucode FROM ay_member ORDER BY ucode DESC LIMIT 1 FOR UPDATE')->fetchColumn());
                if ($code>16777215 || Op::query($db,'SELECT 1 FROM ay_member WHERE username=? OR useremail=? OR usermobile=? LIMIT 1',[$login,$login,$login])->fetchColumn()) {
                    throw new HttpException(409,'无法使用此会员编号或登录名。');
                }
                try {
                    Op::query($db,"INSERT INTO ay_member (ucode,username,nickname,password,headpic,status,gid,wxid,qqid,wbid,register_time,
                        last_login_ip,last_login_time,payxx,mka_date,autologin,xxxaxd,last_read_time,xingming,yh_ka,yh_ming,yh_hang,wximg,validdate)
                        VALUES (?,?,?,?,?,'0','1','','','',NOW(),'','','','','','','1970-01-01 00:00:00','','','','','',NOW()+INTERVAL 100 YEAR)",
                        [$code,$login,$nickname,$hash,'/uploads/empty/'.random_int(1,100).'.gif']);
                } catch (\PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0)===1062) throw new HttpException(409,'编号或登录名已被占用，请核对。');
                    throw $e;
                }
                $id=(int)$db->lastInsertId();
                $db->commit();
                return ['created'=>$id,'after'=>['status'=>0,'ucode'=>$code,'gid'=>1]];
            });
    }

    public function members(array $actor, array $input): array
    {
        $this->rbac->requirePermission($actor, 'members.read');
        $page = self::pageNumber($input);
        $word = self::keyword($input);
        $group = $input['group'] ?? '';
        $status = $input['status'] ?? '';
        if (!in_array($status, self::archived()?['','0','1','archived']:['','0','1'], true) || !is_string($group) || ($group !== '' && !preg_match('/^[0-9]{1,10}$/D', $group))) {
            throw new HttpException(422, '会员状态或分组无效。');
        }
        $where = self::source().' WHERE m.sign=0';
        if (self::archived()) {
            $where.=$status==='archived'?' AND rt.member_id IS NOT NULL':' AND rt.member_id IS NULL';
            if ($status==='archived') $status='';
        }
        $params = [];
        if ($word !== '') {
            $where .= " AND (m.nickname LIKE ? ESCAPE '!' OR m.username=?";
            array_push($params, self::prefix($word), $word);
            if (ctype_digit($word)) {
                $where .= ' OR m.ucode=?';
                $params[] = $word;
            }
            $where .= ')';
        }
        foreach (['status'=>$status, 'gid'=>$group] as $field=>$value) {
            if ($value !== '') {
                $where .= " AND m.$field=?";
                $params[] = $value;
            }
        }
        $total = (int) Op::query($this->db, 'SELECT COUNT(*)'.$where, $params)->fetchColumn();
        $offset = ($page-1)*20;
        $rows = Op::query($this->db, 'SELECT '.self::fields().$where." ORDER BY m.id DESC LIMIT 20 OFFSET $offset", $params)->fetchAll();
        foreach ($rows as &$row) {
            $row['version'] = Op::version($row);
            $row['nickname']=LegacyReadModel::publicName($row['nickname']);
        }
        unset($row);
        // ay_member.gid refers to the public gcode, not the group's auto-increment id.
        $groups = $this->db->query("SELECT id,gcode,gname,status FROM ay_member_group
            WHERE gcode REGEXP '^[1-9][0-9]{0,9}$' ORDER BY CAST(gcode AS UNSIGNED) LIMIT 200")->fetchAll();
        $actions = [];
        if (isset($actor['_legacy']) && Op::ready('MEMBERS')) {
            $available=['status','group','profile'];
            if (getenv('ADMIN_V2_MEMBER_ENROL_ENABLED')==='1') array_push($available,'create','generate');
            if (self::archived()) $available[]='retire';
            foreach ($available as $action) {
                if ($this->rbac->allows((int)$actor['id'], 'members.'.$action)) {
                    $actions[] = $action;
                }
            }
        }
        return ['total'=>$total, 'records'=>$rows, 'size'=>20, 'current'=>$page, 'groups'=>$groups, 'actions'=>$actions,'archive'=>self::archived()];
    }

    public function change(array $actor, int $id, array $input): array
    {
        $action = $input['action'] ?? null;
        $value = $input['value'] ?? null;
        if (!isset($actor['_legacy'])) {
            throw new HttpException(403, '会员变更需有效的原后台管理员身份。');
        }
        if ($action==='profile') {
            if (!is_string($value) || !preg_match('/^[\p{Han}a-zA-Z0-9_· -]{2,20}$/uD',$value) || $value!==trim($value)
                || LegacyReadModel::publicName($value)!==$value) throw new HttpException(422,'昵称限 2–20 字，支持汉字、字母、数字、空格和 _·-，不可填写联系方式。');
        } elseif (!is_int($value) || !in_array($action, self::archived()?['status','group','retire']:['status','group'], true)
            || ($action!=='group' ? !in_array($value, [0,1], true) : ($value<1 || $value>9999999999))) {
            throw new HttpException(422, '请指定状态或会员组编号。');
        }
        if (array_diff(array_keys($input), ['action','version','value','operationId','confirm'])) {
            throw new HttpException(422, '会员变更参数不正确。');
        }
        return $this->operations->run('MEMBERS', $actor, $input, 'member.'.$action, 'member', (string)$id, '',
            ['members.read','members.'.$action], static function (PDO $pdo, array $current) use ($action,$value,$input,$id) {
                if (!isset($current['_legacy'])) {
                    throw new HttpException(403, '旧站操作身份无效。');
                }
                Op::requireInnoDB($pdo, 'ay_member',...(self::archived()?['ay_member_retirement']:[]));
                $pdo->beginTransaction();
                $row = Op::query($pdo, 'SELECT '.self::fields().self::source().' WHERE m.id=? AND m.sign=0 FOR UPDATE', [$id])->fetch();
                if (!$row) {
                    throw new HttpException(404, '找不到该普通会员，作者请在作者管理处理。');
                }
                Op::compare($row, $input['version'] ?? null);
                if ($action==='retire') {
                    if ($value) {
                        if ($row['status']!=='0' || !empty($row['retired_at'])) throw new HttpException(409,'请先停用普通会员后再归档。');
                        Op::query($pdo,'INSERT INTO ay_member_retirement(member_id,ucode,operation_id,retired_at) VALUES(?,?,?,NOW())',[$id,$row['ucode'],$input['operationId']]);
                    } elseif (empty($row['retired_at']) || Op::query($pdo,'DELETE FROM ay_member_retirement WHERE member_id=? AND ucode=?',[$id,$row['ucode']])->rowCount()!==1) {
                        throw new HttpException(409,'会员未归档或记录已变化。');
                    }
                    $pdo->commit();
                    return ['after'=>['archived'=>$value,'status'=>$row['status']]];
                }
                if (!empty($row['retired_at'])) throw new HttpException(409,'请先恢复会员档案。');
                $field = match ($action) {'status'=>'status','profile'=>'nickname','group'=>'gid'};
                if ((string)$row[$field] === (string)$value) {
                    throw new HttpException(409, '目标值没有变化。');
                }
                $sql = "UPDATE ay_member SET $field=? WHERE id=? AND ucode=? AND sign=0";
                $args = [$value,$id,$row['ucode']];
                if ($action==='group') {
                    $sql .= " AND (SELECT COUNT(*)=1 AND MIN(status)='1' FROM ay_member_group WHERE gcode=?)";
                    $args[] = (string)$value;
                }
                if (Op::query($pdo,$sql,$args)->rowCount()!==1) {
                    throw new HttpException(409, '分组已停用或会员已变化，请重新核对。');
                }
                $pdo->commit();
                if ($action==='profile') return ['after'=>['fields'=>['nickname']]];
                return ['before'=>[$field=>$row[$field]],'after'=>[$field=>$value]];
            });
    }

    /** One explicit support lookup. Do not copy financial data into the entire member list. */
    public function benefits(array $actor, int $id): array
    {
        $this->rbac->requirePermission($actor,'members.read');
        $this->rbac->requirePermission($actor,'members.benefits.read');
        $data=Op::query($this->db,'SELECT ucode,score,jinbi,mka,mka_date FROM ay_member WHERE id=? AND sign=0',[$id])->fetch();
        if (!$data) throw new HttpException(404,'仅支持核对普通会员的权益。');
        $dates=(string)$data['mka_date'];
        unset($data['mka_date']);
        $data['period']=null;
        if ((int)$data['mka']>0 && preg_match('/^([1-9][0-9]{8,9}),([1-9][0-9]{8,9})$/D',$dates,$m) && $m[2]>$m[1]) {
            $data['period']=[gmdate('Y-m-d H:i:s',(int)$m[1]+28800),gmdate('Y-m-d H:i:s',(int)$m[2]+28800)];
        }
        return $data;
    }

    /** Merchant number is an exact lookup key, not returned in clear text.
     * Unlike legacy check_order, this path never contacts the provider. */
    public function orders(array $actor, array $input, bool $withdrawal=false): array
    {
        $this->rbac->requirePermission($actor, $withdrawal ? 'withdrawals.read' : 'orders.read');
        $word = self::keyword($input);
        $page = self::pageNumber($input);
        $method = $input['method'] ?? '';
        $lookup = $input['lookup'] ?? 'order';
        $status = $input['status'] ?? '';
        $states = $withdrawal
            ? ['paid'=>"status=1 AND pay='1'",'review'=>"status=1 AND pay='2'",'cancelled'=>'status=0', 'pending'=>"status=1 AND pay='0'"]
            : ['paid'=>"pay='1'", 'review'=>"pay='3'", 'cancelled'=>"pay NOT IN ('1','3') AND status=0",
                'pending'=>"pay NOT IN ('1','3') AND status<>0"];
        if (!is_string($status) || ($status!=='' && !isset($states[$status])) || !in_array($method,$withdrawal ? [''] : ['','1','2'],true)
            || !in_array($lookup,['order','uid','idx'],true) || ($word!=='' && !preg_match('/^[0-9]{1,20}$/D', $word))) {
            throw new HttpException(422, '请输入完整数字订单号或用户 UID，并核对筛选条件。');
        }
        $where = $withdrawal ? " FROM ay_member_money WHERE lx='5' AND LOCATE('{697}',id)>0"
            : " FROM ay_member_money WHERE lx IN ('1','2')";
        $params = [];
        if ($word !== '') {
            $where .= match ($lookup) {'uid'=>' AND uid=?','idx'=>' AND idx=?',default=>' AND ding=?'};
            $params[] = $word;
        }
        if ($method!=='') {
            $where .= ' AND lx=?';
            $params[] = $method;
        }
        if ($status!=='') {
            $where .= ' AND '.$states[$status];
        }
        $summary = Op::query($this->db, "SELECT COUNT(*) AS total,COALESCE(SUM(je),0) AS amount,
            COALESCE(SUM(CASE WHEN {$states['paid']} THEN je ELSE 0 END),0) AS paid".$where, $params)->fetch();
        $offset = ($page-1)*20;
        $case = 'CASE';
        foreach ($states as $name=>$condition) $case.=" WHEN $condition THEN '$name'";
        $extra = $withdrawal ? 'jb,' : '';
        $rows = Op::query($this->db, "SELECT idx,uid,IF(CHAR_LENGTH(ding)>4,CONCAT('••••',RIGHT(ding,4)),'••••') AS number,je,lx,create_time,
            $extra $case ELSE 'unknown' END AS state"
            .$where." ORDER BY idx DESC LIMIT 20 OFFSET $offset", $params)->fetchAll();
        return $summary + ['records'=>$rows, 'current'=>$page, 'size'=>20];
    }
}
