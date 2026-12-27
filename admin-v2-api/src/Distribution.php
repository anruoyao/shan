<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Site-side grants only. No channel API, remote call, key, or schema mutation. */
final class Distribution
{
    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    /** Operator-supplied, reviewed copy of the active legacy sq_xxx mapping.
     * The presence of sq_N alone does not authorize editing that channel. */
    private function mapping(PDO $db): array
    {
        $mapping = trim((string) getenv('ADMIN_V2_CHANNEL_MAP'));
        if ($mapping==='') {
            return [];
        }
        $fields = array_column($db->query("SHOW COLUMNS FROM ay_content WHERE Field REGEXP '^sq_[1-9][0-9]{0,3}$'")->fetchAll(), 'Type', 'Field');
        $channels = [];
        foreach (explode(',',$mapping) as $entry) {
            if (!preg_match('/^([1-9][0-9]{0,3})-([^<>\x00-\x1f,]{1,60})$/uD',trim($entry),$m)
                || isset($channels[$m[1]]) || trim($m[2])==='' || !isset($fields['sq_'.$m[1]])
                || !str_starts_with($fields['sq_'.$m[1]], 'tinyint')) {
                throw new HttpException(503, '授权清单与旧站字段不符，已暂停，请核对渠道编号与名称。');
            }
            $channels[$m[1]]=trim($m[2]);
        }
        return $channels;
    }

    private static function select(array $channels): string
    {
        return 'b.id,b.title,b.author,b.uid,b.ucode,b.acode,b.status' . ($channels ? ',b.sq_'.implode(',b.sq_',array_keys($channels)) : '');
    }

    private static function flags(array $row, array $channels): array
    {
        $on=[];
        foreach ($channels as $id=>$name) {
            $flag=$row['sq_'.$id];
            if (!in_array($flag,[0,1],true)) {
                throw new HttpException(409, '授权字段存在异常值，请先核对旧站。');
            }
            if ($flag===1) {
                $on[]=$id;
            }
        }
        return $on;
    }

    public function page(array $actor, array $input): array
    {
        $args=[];
        $where=BookAccess::where($this->rbac,$actor,$args,'channels.read');
        $channels=$this->mapping($this->db);
        $filter=$input['channel'] ?? '';
        if ($filter!=='') {
            if (!is_string($filter) || !isset($channels[$filter])) {
                throw new HttpException(422, '请选择已配置的渠道。');
            }
            $where.=' AND b.sq_'.(int)$filter.'=1';
        }
        $where.=self::search($input,$args);
        $page=max(1,min(100000,(int)($input['current'] ?? 1)));
        $offset=($page-1)*20;
        $from=" FROM ay_content b WHERE $where";
        $total=(int) Op::query($this->db,'SELECT COUNT(*)'.$from,$args)->fetchColumn();
        $rows=Op::query($this->db,'SELECT '.self::select($channels).$from." ORDER BY b.id DESC LIMIT 20 OFFSET $offset",$args)->fetchAll();
        $writable=$channels && isset($actor['_legacy']) && Op::ready('CHANNELS') && $this->rbac->allows((int)$actor['id'],'channels.manage');
        $allowed=[];
        if ($writable && $rows) {
            $params=[];
            $scope=BookAccess::where($this->rbac,$actor,$params,'channels.manage');
            $ids=implode(',',array_map('intval',array_column($rows,'id')));
            $allowed=Op::query($this->db,"SELECT b.id FROM ay_content b WHERE $scope AND b.id IN ($ids)",$params)->fetchAll(PDO::FETCH_COLUMN);
        }
        $records=[];
        foreach ($rows as $row) {
            $records[]=['id'=>$row['id'],'title'=>$row['title'],'author'=>$row['author'],'status'=>$row['status'],
                'grants'=>self::flags($row,$channels),'version'=>Op::version([$channels,$row]),'manageable'=>in_array($row['id'],$allowed,true)];
        }
        return ['channels'=>(object)$channels,'writable'=>(bool)$writable,'records'=>$records,'total'=>$total,'current'=>$page,'size'=>20];
    }

    /** Shared indexed prefix or small explicit ID list for protected book tools. */
    public static function search(array $input, array &$args): string
    {
        $keyword=$input['keyword'] ?? '';
        if (!is_string($keyword) || mb_strlen($keyword)>250) {
            throw new HttpException(422,'作品筛选无效。');
        }
        $keyword=trim($keyword);
        if ($keyword==='') {
            return '';
        }
        if (preg_match('/^[1-9][0-9]{0,9}(?:[,，\s]+[1-9][0-9]{0,9})*$/uD',$keyword)) {
            $ids=array_unique(preg_split('/[,，\s]+/u',$keyword));
            if (count($ids)>20) {
                throw new HttpException(422,'每次最多查看 20 个指定作品。');
            }
            array_push($args,...array_values($ids));
            return ' AND b.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        }
        $word=strtr($keyword,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        array_push($args,$word,$word);
        return " AND (b.title LIKE ? ESCAPE '!' OR b.author LIKE ? ESCAPE '!')";
    }

    public function submit(array $actor, int $book, array $input): array
    {
        $mode=$input['action'] ?? null;
        $selected=$input['channels'] ?? null;
        if (!isset($actor['_legacy'])) {
            throw new HttpException(403,'渠道写入需有效的原后台管理员身份。');
        }
        $args=[$book];
        $scope=BookAccess::where($this->rbac,$actor,$args,'channels.read','channels.manage');
        if (!Op::query($this->db,"SELECT 1 FROM ay_content b WHERE b.id=? AND $scope",$args)->fetchColumn()) {
            throw new HttpException(404,'作品不存在或不可操作。');
        }
        $map=$this->mapping($this->db);
        if (!$map || !in_array($mode,['replace','grant','revoke'],true) || !is_array($selected) || !array_is_list($selected)
            || count($selected)>count($map) || ($mode!=='replace' && !$selected)
            || array_diff(array_keys($input),['action','channels','version','confirm','operationId'])) {
            throw new HttpException(422,'请明确选择操作和渠道集合。');
        }
        foreach ($selected as $id) {
            if (!is_int($id) || !isset($map[$id])) {
                throw new HttpException(422,'渠道编号无效。');
            }
        }
        if (count(array_unique($selected))!==count($selected)) {
            throw new HttpException(422,'渠道编号重复。');
        }
        return $this->operations->run('CHANNELS',$actor,$input,'distribution.'.$mode,'book',(string)$book,(string)$book,
            ['books.read','channels.read','channels.manage'],function(PDO $pdo, array $current) use ($book,$input,$selected,$mode) {
                if (!isset($current['_legacy'])) {
                    throw new HttpException(403,'请使用原后台管理员账号重新登录。');
                }
                Op::requireInnoDB($pdo,'ay_content');
                $map=$this->mapping($pdo);
                $params=[$book];
                $where=BookAccess::where($this->rbac,$current,$params,'channels.read','channels.manage');
                $pdo->beginTransaction();
                $row=Op::query($pdo,'SELECT '.self::select($map)." FROM ay_content b WHERE b.id=? AND $where FOR UPDATE",$params)->fetch();
                if (!$row || !$map) {
                    throw new HttpException(409,'作品或配置已变化。');
                }
                Op::compare([$map,$row],$input['version'] ?? null);
                $before=self::flags($row,$map);
                $changes=[];
                foreach ($map as $id=>$name) {
                    $picked=in_array($id,$selected,true);
                    if ($mode!=='replace' && !$picked) {
                        continue;
                    }
                    $row['sq_'.$id]=(int)($picked && $mode!=='revoke');
                    $changes['sq_'.$id]=$row['sq_'.$id];
                }
                $after=self::flags($row,$map);
                if ($before===$after) {
                    throw new HttpException(409,'授权未发生变化，无需重复提交。');
                }
                $change=Op::query($pdo,'UPDATE ay_content SET '.implode('=?,',array_keys($changes)).'=? WHERE id=?',[...array_values($changes),$book]);
                if ($change->rowCount()!==1) {
                    throw new HttpException(409,'授权未更新，请重新核对。');
                }
                $pdo->commit();
                return ['before'=>['grants'=>$before],'after'=>['grants'=>$after]];
            });
    }
}
