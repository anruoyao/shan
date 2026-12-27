<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Navigation has two distinct identifiers: scode for parent links and id for a category edit. */
final class CatalogTree
{
    public const NAMES = ['categories','topics'];

    public static function available(): bool
    {
        return getenv('ADMIN_V2_TREE_ENABLED')==='1' && Op::ready('CATALOG');
    }

    /** Never infer a path through an area hidden by the caller's WHERE clause. */
    public static function outline(PDO $db,string $name,string $where,array $params): array
    {
        $model=$name==='categories' ? ',mcode,acode' : '';
        $rows=Op::query($db,"SELECT scode,pcode,name,status$model$where ORDER BY sorting,scode LIMIT 501",$params)->fetchAll();
        if (count($rows)>500) return []; // Paginated list remains available for very large sites.
        $branches=[];
        foreach ($rows as $node) $branches[(int)$node['pcode']][]=$node;
        $result=$seen=[];
        $walk=static function (int $parent,int $depth) use (&$walk,&$result,&$seen,$branches) {
            if ($depth>24) return;
            foreach ($branches[$parent] ?? [] as $row) {
                $code=(int)$row['scode'];
                if (!$code || isset($seen[$code])) continue;
                $seen[$code]=true;
                $row['name']=htmlspecialchars_decode($row['name'],ENT_QUOTES);
                $result[]=$row+['depth'=>$depth];
                $walk($code,$depth+1);
            }
        };
        $walk(0,0);
        return $result;
    }

    /** All structural writes are single-row. Never emulate legacy cascade deletes or copy arbitrary templates. */
    public static function mutate(PDO $db,array $actor,string $name,string $action,int $id,array $input): array
    {
        if (!self::available() || !isset($actor['_legacy'])) throw new HttpException(403,'栏目结构变更未开放。');
        $category=$name==='categories';
        $table=$category?'ay_content_sort':'ay_zt';
        $deleting=$action==='delete';
        if ($deleting && $category) throw new HttpException(403,'禁止级联删除栏目或作品。');
        if (!$deleting) {
            $values=$input['fields'] ?? [];
            if (!is_array($values) || array_diff(array_keys($values),['name','filename','pcode',...($category?['source']:[])])) {
                throw new HttpException(422,'新建仅接收名称、地址名、上级编号和指定的参照栏目。');
            }
            $title=Catalog::clean(Manuscripts::text($values['name'] ?? null,100),'text',['名称','text',100,true]);
            $slug=$values['filename'] ?? '';
            $parent=$values['pcode'] ?? '';
            if (!is_string($slug) || !preg_match('/^[a-z][a-z0-9-]{1,29}$/D',$slug)
                || !is_string($parent) || !preg_match('/^(0|[1-9][0-9]{0,7})$/D',$parent) || (int)$parent>16777215) {
                throw new HttpException(422,'请核对上级栏目及网址名称（小写字母开头，2–30 位字母、数字和短横线）。');
            }
        }
        // No unique URL index exists. Bound the critical section to local checks and exactly one mutation.
        $db->exec('SET SESSION lock_wait_timeout=3');
        $db->exec('LOCK TABLES '.($deleting?'ay_zt WRITE,ay_ztlist READ,ay_content READ':
            ($category?'ay_content_sort WRITE,ay_zt READ':'ay_zt WRITE,ay_content_sort READ').',ay_model READ'));
        try {
            if ($deleting) {
                $row=Op::query($db,'SELECT scode,name,pcode,filename,sorting,status,title,keywords,description FROM ay_zt WHERE scode=?',[$id])->fetch();
                if (!$row) throw new HttpException(404,'未找到专题。');
                Op::compare($row,$input['version'] ?? null);
                if ((int)$row['status']!==0 || Op::query($db,'SELECT 1 FROM ay_zt WHERE pcode=? LIMIT 1',[$id])->fetchColumn()
                    || Op::query($db,'SELECT 1 FROM ay_ztlist WHERE FIND_IN_SET(?,zt)>0 LIMIT 1',[$id])->fetchColumn()
                    || Op::query($db,'SELECT 1 FROM ay_content WHERE FIND_IN_SET(?,zt)>0 LIMIT 1',[$id])->fetchColumn()) {
                    throw new HttpException(409,'只允许删除已停用、没有子专题、作品和索引引用的空专题。');
                }
                if (Op::query($db,'DELETE FROM ay_zt WHERE scode=? AND status=0 LIMIT 1',[$id])->rowCount()!==1) {
                    throw new HttpException(409,'专题已变更。');
                }
                return ['before'=>['id'=>$id,'status'=>0],'after'=>['deleted'=>true]];
            }
            if (Op::query($db,'SELECT 1 FROM ay_content_sort WHERE filename=? LIMIT 1',[$slug])->fetchColumn()
                || Op::query($db,'SELECT 1 FROM ay_zt WHERE filename=? LIMIT 1',[$slug])->fetchColumn()
                || Op::query($db,'SELECT 1 FROM ay_model WHERE urlname=? LIMIT 1',[$slug])->fetchColumn()) {
                throw new HttpException(409,'网址名称已占用，请更换。');
            }
            if ($category) {
                $area=$input['area'] ?? '';
                $source=$values['source'] ?? '';
                if (!in_array($area,$actor['_legacy']['areas'],true)) throw new HttpException(403,'所属区域不可用。');
                if (!is_string($source) || !preg_match('/^[1-9][0-9]{0,7}$/D',$source)) throw new HttpException(422,'请选择参照栏目。');
                $ref=Op::query($db,"SELECT listtpl,contenttpl,gid,gtype,gnote FROM ay_content_sort WHERE scode=? AND acode=?
                    AND mcode='18' AND status=1 AND outlink=''",[$source,$area])->fetch();
                if (!$ref || ($parent!=='0' && !Op::query($db,"SELECT 1 FROM ay_content_sort WHERE scode=? AND acode=? AND mcode='18' AND status=1",[$parent,$area])->fetchColumn())) {
                    throw new HttpException(422,'请选择同区域内已启用的小说栏目。');
                }
                foreach (['listtpl','contenttpl'] as $field) {
                    if (!preg_match('~^[a-zA-Z0-9_-]+\.html$~D',$ref[$field])) throw new HttpException(409,'原模板格式特殊，请在旧后台新建。');
                }
                $code=1+(int)$db->query('SELECT MAX(scode) FROM ay_content_sort')->fetchColumn();
                if ($code>16777215) throw new HttpException(409,'栏目编码不足。');
                $operator='v2-'.$actor['legacyUcode'];
                Op::query($db,"INSERT INTO ay_content_sort(acode,mcode,pcode,scode,name,listtpl,contenttpl,status,outlink,subname,def1,def2,def3,
                    ico,pic,title,keywords,description,filename,sorting,create_user,update_user,create_time,update_time,gid,gtype,gnote)
                    VALUES (?,'18',?,?,?,?,?,0,'','','','','','','','','','',?,255,?,?,NOW(),NOW(),?,?,?)",
                    [$area,$parent,$code,$title,$ref['listtpl'],$ref['contenttpl'],$slug,$operator,$operator,$ref['gid'],$ref['gtype'],$ref['gnote']]);
            } else {
                if ($parent!=='0' && !Op::query($db,'SELECT 1 FROM ay_zt WHERE scode=? AND pcode=0',[$parent])->fetchColumn()) {
                    throw new HttpException(422,'专题只支持两层，请选择根专题。');
                }
                Op::query($db,"INSERT INTO ay_zt(pcode,name,status,title,keywords,description,filename,sorting) VALUES (?,?,0,'','','',?,255)",[$parent,$title,$slug]);
            }
            $id=(int)$db->lastInsertId();
            return ['created'=>$id,'after'=>['id'=>$id,'scode'=>$code ?? $id,'status'=>0,'pcode'=>(int)$parent]];
        } finally {
            $db->exec('UNLOCK TABLES');
        }
    }
}
