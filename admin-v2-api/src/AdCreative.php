<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Only round-trip the one fixed template generated here. Never send legacy markup to the SPA. */
final class AdCreative
{
    public function __construct(private PDO $db,private Rbac $rbac,private Op $ops) {}

    public function actions(array $actor): array
    {
        $p=$actor['_legacy'] ?? null;
        if (!$p || !Op::ready('CATALOG') || getenv('ADMIN_V2_AD_CREATIVE_ENABLED')!=='1'
            || (!LegacyIdentity::fullAccess($p) && !isset($p['levels']['/Ad/index']))) return [];
        foreach (['assets.read','assets.creative','media.read'] as $grant) {
            if (!$this->rbac->allows((int)$actor['id'],$grant)) return [];
        }
        $items=[];
        foreach (['add','edit','del'] as $name) {
            if ($name==='del' && !$this->rbac->allows((int)$actor['id'],'assets.delete')) continue;
            if (LegacyIdentity::fullAccess($p) || isset($p['levels']['/Ad/'.$name])) $items[]=$name;
        }
        return $items;
    }

    private static function markup(string $image,string $path,string $title): string
    {
        return '<a class="shan-placement" href="'.$path.'"><img src="'.$image.'" alt="'.$title.'" style="max-width:100%;height:auto"></a>';
    }

    private static function destination(mixed $path): string
    {
        if (!is_string($path) || !preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]*(?:\.html)?$~D',$path) || strlen($path)>200) {
            throw new HttpException(422,'请选择站内页面，不可包含脚本、查询参数或外部地址。');
        }
        return $path;
    }

    private function current(PDO $db,int $id): array
    {
        $row=Op::query($db,'SELECT id,adname,adtype,adstatus,adbody,create_time FROM ay_ad WHERE id=?',[$id])->fetch();
        if (!$row) throw new HttpException(404,'广告位不存在。');
        if (!preg_match('~href="([^"]+)".+src="(/static/upload/v2-media/[a-f0-9]{32}\.webp)"~D',$row['adbody'],$matches)
            || self::markup($matches[2],$matches[1],$row['adname'])!==$row['adbody'] || preg_match('/[<>"\\\\]/u',$row['adname'])) {
            throw new HttpException(409,'旧广告不是本站图片格式。仅可在原编辑器更改内容。');
        }
        return ['fields'=>['title'=>htmlspecialchars_decode($row['adname'],ENT_QUOTES),'image'=>$matches[2],
            'path'=>self::destination($matches[1]),'surface'=>$row['adtype']],'active'=>$row['adstatus']==='1','version'=>Op::version($row)];
    }

    public function detail(array $actor,int $id): array
    {
        if (!in_array('edit',$this->actions($actor),true)) throw new HttpException(403,'未开放广告图片维护。');
        return $this->current($this->db,$id);
    }

    public function save(array $actor,int $id,array $input): array
    {
        $action=$input['action'] ?? '';
        if (!in_array($action,$this->actions($actor),true) || (($id===0)!==($action==='add'))) throw new HttpException(403,'没有此广告位的操作权限。');
        $delete=$action==='del';
        if (array_diff(array_keys($input),['action','version','operationId','confirm',...($delete?[]:['fields'])])) throw new HttpException(422,'只支持站内图片模板。');
        $args=[];
        if (!$delete) {
            $fields=$input['fields'] ?? null;
            if (!is_array($fields) || array_diff(array_keys($fields),['image','path','surface','title'])
                || !in_array($fields['surface'] ?? null,['1','2'],true) || !is_string($fields['image'] ?? null)) {
                throw new HttpException(422,'请填写图片信息和投放端。');
            }
            $title=Catalog::clean(Manuscripts::text($fields['title'] ?? null,100),'text',['名称','text',255,true]);
            $args=[$title,$fields['surface'],self::markup($fields['image'],self::destination($fields['path'] ?? null),$title)];
        }
        $grants=['assets.read','assets.creative','media.read',...($delete?['assets.delete']:[])];
        return $this->ops->run('CATALOG',$actor,$input,'cms.creative.'.$action,'cms_ads',(string)$id,'',$grants,
            function(PDO $db,array $current) use ($input,$action,$args,$id,$delete) {
                if (!in_array($action,$this->actions($current),true)) throw new HttpException(403,'广告操作授权已变更。');
                if (!$delete) $this->ops->requireMedia($input['fields']['image']);
                if (!$id) {
                    Op::query($db,"INSERT INTO ay_ad(adname,adtype,adbody,adstatus,create_time) VALUES(?,?,?,'0',NOW())",$args);
                    return ['created'=>(int)$db->lastInsertId(),'after'=>['status'=>0,'surface'=>$args[1]]];
                }
                $db->exec('SET SESSION lock_wait_timeout=3');
                $db->exec('LOCK TABLES ay_ad WRITE');
                try {
                    $record=$this->current($db,$id);
                    if ($record['active'] || $record['version']!==($input['version'] ?? null)) throw new HttpException(409,'请先停用，并重新核对广告。');
                    $sql=$delete?'DELETE FROM ay_ad WHERE id=? LIMIT 1':'UPDATE ay_ad SET adname=?,adtype=?,adbody=?,create_time=NOW() WHERE id=? LIMIT 1';
                    if (Op::query($db,$sql,[...$args,$id])->rowCount()!==1) throw new HttpException(409,'广告没有变化。');
                    return ['before'=>['status'=>0],'after'=>['deleted'=>$delete,'status'=>0]];
                } finally {
                    $db->exec('UNLOCK TABLES');
                }
            });
    }
}
