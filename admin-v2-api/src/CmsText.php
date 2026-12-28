<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Plain text in a confirmed legacy model. Never route a novel through the generic CMS. */
final class CmsText
{
    public function __construct(private PDO $db, private Rbac $rbac, private Op $ops) {}

    public static function available(): bool
    {
        return getenv('ADMIN_V2_CMS_TEXT_ENABLED')==='1' && Op::ready('CATALOG');
    }

    /** null is a generic menu grant; a model-specific URL grants only that model. */
    public static function models(?array $policy): ?array
    {
        if (!$policy || LegacyIdentity::fullAccess($policy) || isset($policy['levels']['/Content/index'])) return null;
        $models=[];
        foreach (array_keys($policy['levels']) as $url) {
            if (preg_match('~^/Content/index/mcode/([1-9][0-9]{0,2})$~D',$url,$m)
                && (int)$m[1]<=255 && !in_array((int)$m[1],[1,18],true)) $models[]=(int)$m[1];
        }
        return $models;
    }

    public static function filter(?array $policy, string $column): string
    {
        $codes=self::models($policy);
        return $codes===[]?'0=1':"$column BETWEEN 2 AND 255 AND $column<>18".
            ($codes===null?'':" AND $column IN (".implode(',',$codes).')');
    }

    private static function allowed(array $user,string $level): bool
    {
        return LegacyIdentity::fullAccess($user['_legacy'] ?? null) || isset($user['_legacy']['levels'][$level]);
    }

    public function tools(array $user,string $kind): array
    {
        if (!in_array($kind,['pages','articles'],true) || !isset($user['_legacy']) || !self::available() || !$this->rbac->allows((int)$user['id'],'catalog.read')) return [];
        $page=$kind==='pages';
        if ($page ? !self::allowed($user,'/Single/index/mcode/1') : self::models($user['_legacy'])===[]) return [];
        $actions=[];
        if (self::allowed($user,$page?'/Single/mod':'/Content/mod') && $this->rbac->allows((int)$user['id'],'cms.text')) {
            $actions[]='edit';
            if ($this->rbac->allows((int)$user['id'],'cms.publish')) $actions[]='publish';
        }
        if (!$page && self::allowed($user,'/Content/add') && $this->rbac->allows((int)$user['id'],'cms.create')) {
            $actions[]='create';
            if (in_array('edit',$actions,true)) $actions[]='copy';
            if (self::allowed($user,'/Content/addbatch') && $this->rbac->allows((int)$user['id'],'cms.batch')) $actions[]='batch';
        }
        return $actions;
    }

    private function categories(PDO $db,array $actor): array
    {
        $rows=$db->query("SELECT s.scode,s.acode,s.name,s.mcode FROM ay_content_sort s JOIN ay_model m ON m.mcode=s.mcode
            WHERE m.type='2' AND m.status=1 AND s.status=1 AND s.outlink='' AND s.gid IN ('','0') AND s.mcode REGEXP '^[1-9][0-9]{0,2}$'
            AND NOT EXISTS(SELECT 1 FROM ay_extfield e WHERE e.mcode=m.mcode) AND ".self::filter($actor['_legacy'],'s.mcode').
            ' ORDER BY s.sorting,s.scode')->fetchAll();
        return array_values(array_filter($rows,static fn($row)=>in_array($row['acode'],$actor['_legacy']['areas'],true)));
    }

    private function source(PDO $db,array $user,string $kind,int $id,bool $lock): array
    {
        $page=$kind==='pages';
        $cond=$page?"c.mcode=1 AND m.type='1'":"m.type='2' AND ".self::filter($user['_legacy'],'c.mcode');
        $row=Op::query($db,"SELECT c.id,c.acode,c.scode,c.mcode,c.title,c.filename,c.keywords,c.description,c.sorting,c.status,c.update_time,
            CASE WHEN OCTET_LENGTH(c.content)<=48000 THEN c.content END AS body,s.name AS category,s.status AS categoryStatus,
            EXISTS(SELECT 1 FROM ay_extfield e WHERE e.mcode=m.mcode) AS extended
            FROM ay_content c JOIN ay_content_sort s ON s.scode=c.scode AND s.acode=c.acode AND s.mcode=CAST(c.mcode AS CHAR)
            JOIN ay_model m ON m.mcode=s.mcode AND m.status=1 WHERE c.id=? AND c.uid=0 AND c.status IN (0,1) AND c.gid IN ('','0')
            AND s.gid IN ('','0') AND c.outlink='' AND s.outlink='' AND $cond".($lock?' FOR UPDATE':''),[$id])->fetch();
        if (!$row || !in_array($row['acode'],$user['_legacy']['areas'],true)) throw new HttpException(404,'当前区域、模型或访问条件下无此内容。');
        if ($page && (int)Op::query($db,'SELECT MAX(id) FROM ay_content WHERE scode=?',[ $row['scode'] ])->fetchColumn()!==$id) {
            throw new HttpException(409,'仅可编辑该栏目当前使用的单页。');
        }
        return $row;
    }

    private static function plain(array $row): array
    {
        $body=$row['body'];
        if (!is_string($body)) throw new HttpException(409,'长文请在原编辑器中操作。');
        $body=htmlspecialchars_decode($body,ENT_QUOTES);
        if (str_starts_with($body,'<p>') && str_ends_with($body,'</p>')) $body=str_replace('</p><p>',"\n",substr($body,3,-4));
        $fields=['body'=>$body];
        foreach (['title','description','keywords'] as $key) $fields[$key]=htmlspecialchars_decode($row[$key],ENT_QUOTES);
        foreach ($fields as $text) {
            if (preg_match('/[<>{}\\\\]|pboot\s*:/iu',$text)) throw new HttpException(409,'含富文本或模板指令，请用原编辑器以保留排版。');
        }
        return $fields+['sorting'=>(string)$row['sorting']];
    }

    public function detail(array $user,string $kind,int $id): array
    {
        $actions=$this->tools($user,$kind);
        if (!in_array($id?'edit':'create',$actions,true)) throw new HttpException(403,'当前身份未开放正文维护。');
        if (!$id) {
            $categories=$this->categories($this->db,$user);
            return ['categories'=>$categories,'version'=>Op::version($categories),'actions'=>$actions];
        }
        $row=$this->source($this->db,$user,$kind,$id,false);
        if ($row['extended'] || !$row['categoryStatus']) $actions=array_values(array_diff($actions,['copy']));
        return ['fields'=>self::plain($row),'category'=>$row['category'],'status'=>(int)$row['status'],'version'=>Op::version($row),'actions'=>$actions];
    }

    private static function validate(mixed $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input),['body','title','description','keywords','sorting'])) throw new HttpException(422,'请仅提交文章文本。');
        $fields=[];
        foreach (['title'=>255,'description'=>500,'keywords'=>200,'body'=>14000] as $key=>$limit) {
            $text=Manuscripts::text($input[$key] ?? null,$limit,in_array($key,['title','body'],true));
            $fields[$key]=Catalog::clean($text,$key==='body'||$key==='description'?'memo':'text',[$key,'text',$key==='body'?48000:$limit]);
        }
        $fields['sorting']=Catalog::clean(Manuscripts::text($input['sorting'] ?? null,10),'number',['排序','number']);
        // The old controller stores entity-escaped markup, not arbitrary HTML.
        $fields['body']='&lt;p&gt;'.implode('&lt;/p&gt;&lt;p&gt;',preg_split('/\R/u',$fields['body'])).'&lt;/p&gt;';
        if (strlen($fields['body'])>48000) throw new HttpException(422,'排版后内容过长。');
        return $fields;
    }

    public function submit(array $user,string $kind,int $id,array $input): array
    {
        $action=$input['action'] ?? '';
        if (!in_array($action,$this->tools($user,$kind),true)) throw new HttpException(403,'未开放此项操作。');
        $create=in_array($action,['create','batch','copy'],true);
        $copy=$action==='copy';
        $publish=$action==='publish';
        $extra=$publish?['status']:['fields',...($create?($copy?['slug']:['slug','category']):[])];
        if (($id===0)!==($create && !$copy) || array_diff(array_keys($input),['confirm','operationId','action','version',...$extra])) throw new HttpException(422,'操作和字段不匹配。');
        $fields=$publish?[]:self::validate($input['fields'] ?? null);
        $slug=$input['slug'] ?? null;
        if ($create && (!is_string($slug) || !preg_match('/^[a-z][a-z0-9-]{1,79}$/D',$slug))) throw new HttpException(422,'请为每条新内容指定唯一的英文网址名。');
        $grants=['catalog.read',$create?'cms.create':'cms.text'];
        if ($copy) $grants[]='cms.text';
        if ($publish || $action==='batch') $grants[]='cms.'.$action;
        return $this->ops->run('CATALOG',$user,$input,'cms.text.'.$action,'cms_'.$kind,$create?'0':(string)$id,'',$grants,
            function(PDO $db,array $current) use ($action,$kind,$input,$fields,$create,$id,$copy,$publish,$slug) {
                if (!in_array($action,$this->tools($current,$kind),true)) throw new HttpException(403,'原授权已变更。');
                Op::requireInnoDB($db,'ay_content');
                $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $db->beginTransaction();
                if ($id) {
                    $row=$this->source($db,$current,$kind,$id,true);
                    Op::compare($row,$input['version'] ?? null);
                    $previous=self::plain($row);
                }
                $editor='v2-'.$current['legacyUcode'];
                if ($create) {
                    $categories=$this->categories($db,$current);
                    if (!$copy) Op::compare($categories,$input['version'] ?? null);
                    $code=$copy?(int)$row['scode']:($input['category'] ?? null);
                    $cat=is_int($code)?(array_column($categories,null,'scode')[$code] ?? null):null;
                    if (!$cat || ($copy && ($row['extended'] || $row['acode']!==$cat['acode']))) throw new HttpException(422,'仅可选取同区无扩展的普通栏目。');
                    if (Op::query($db,'SELECT id FROM ay_content WHERE filename=? LIMIT 1 FOR UPDATE',[$slug])->fetchColumn()) throw new HttpException(409,'网址名不可用，请更换。');
                    Op::query($db,"INSERT INTO ay_content(acode,scode,subscode,title,titlecolor,subtitle,filename,author,source,outlink,`date`,ico,pics,picstitle,
                        content,tags,enclosure,keywords,description,status,create_user,update_user,create_time,update_time,gid,mcode,zt,num_zs_month,sorting,jinbi)
                        VALUES (?,?,'',?,'','',?,'','','',NOW(),'','','',?,'','',?,?,0,?,?,NOW(),NOW(),'0',?,'','',?,0)",
                        [$cat['acode'],$code,$fields['title'],$slug,$fields['body'],$fields['keywords'],$fields['description'],$editor,$editor,$cat['mcode'],$fields['sorting']]);
                    $new=(int)$db->lastInsertId();
                    $db->commit();
                    return ['created'=>$new,'after'=>['status'=>0,'sourceId'=>$id,'category'=>$code]];
                }
                if ($publish) {
                    $state=$input['status'] ?? null;
                    if (!in_array($state,[0,1],true) || (int)$row['status']===$state || ($state && (!$row['categoryStatus'] || !trim($previous['body'])))) {
                        throw new HttpException(409,'状态未改变、栏目已停用或正文为空。');
                    }
                    Op::query($db,'UPDATE ay_content SET status=?,update_user=?,update_time=NOW() WHERE id=?',[$state,$editor,$id]);
                } else {
                    if ($row['status'] && !$this->rbac->allows((int)$current['id'],'cms.publish')) throw new HttpException(403,'修改已发布的正文须有发布权限。');
                    Op::query($db,'UPDATE ay_content SET title=?,keywords=?,description=?,content=?,sorting=?,update_user=?,update_time=NOW() WHERE id=?',
                        [$fields['title'],$fields['keywords'],$fields['description'],$fields['body'],$fields['sorting'],$editor,$id]);
                }
                $db->commit();
                return ['before'=>['status'=>$row['status']],'after'=>['status'=>$state ?? $row['status'],'textChanged'=>!$publish]];
            });
    }
}
