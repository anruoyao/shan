<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Legacy CMS: one row and one compare-and-set per operation, including MyISAM tables. */
final class Catalog
{
    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    public static function permittedByLegacy(array $p, string $permission): bool
    {
        [$family, $verb] = explode('.', $permission, 2);
        foreach (CatalogMap::definitions() as $def) {
            if ($def[1] !== $family || !self::matches($p,$def,'index')) {
                continue;
            }
            if ($verb === 'read' || (in_array($verb,['delete','create'],true) && self::matches($p,$def,$verb)
                    && self::capability($def,$verb)===$permission)
                || (in_array($verb,['manage','force'],true) && (self::matches($p,$def,'edit') || self::matches($p,$def,'create')))) {
                return true;
            }
        }
        return false;
    }

    private static function matches(?array $p, array $def, string $action): bool
    {
        if ($def[2]==='Content' && $action==='index') return CmsText::models($p)!==[];
        $route = $def[$action] ?? ($action === 'index' ? 'index' : null);
        return $route !== null && ((!$p && $action==='index') || LegacyIdentity::fullAccess($p) || isset($p['levels']['/'.$def[2].'/'.$route]));
    }

    private static function module(array $def): string
    {
        return $def[1] === 'site' ? 'SITE' : 'CATALOG';
    }

    private static function capability(array $def,string $action): string
    {
        if ($def[2]==='MemberGroup' && $action==='edit') return 'groups.manage';
        if ($action==='delete' && in_array($def[2],['App','Tg'],true)) return $def[1].'.retire';
        if ($action==='delete' && in_array($def[3],['ay_rep','ay_jin'],true)) return 'assets.words.remove';
        $special=$action==='delete' || ($action==='create' && $def[1]==='catalog');
        return $def[1].'.'.($special?$action:'manage');
    }

    public function resources(array $user): array
    {
        $permissions = $this->rbac->permissionCodes((int)$user['id']);
        $super = $this->rbac->isSuperAdmin((int)$user['id']);
        $items = [];
        foreach (CatalogMap::definitions() as $slug=>$def) {
            if (($super || in_array($def[1].'.read', $permissions, true)) && self::matches($user['_legacy'] ?? null,$def,'index')) {
                $items[] = ['code'=>$slug,'title'=>$def[0],'group'=>$def[1]];
            }
        }
        if ($super || in_array('settings.read',$permissions,true)) {
            $items[] = ['code'=>'search','title'=>'WAP 搜索','group'=>'site'];
            $items[] = ['code'=>'parameters','title'=>'全局参数核对','group'=>'site'];
        }
        return $items;
    }

    private function check(array $user, string $name, string $action): array
    {
        $def = CatalogMap::definitions()[$name] ?? throw new HttpException(404,'资源不存在。');
        $this->rbac->requirePermission($user,$def[1].'.read');
        $policy = $user['_legacy'] ?? null;
        if (!self::matches($policy,$def,'index') || !self::matches($policy,$def,$action)) {
            throw new HttpException(403,'此项操作需要对应的旧后台授权。');
        }
        if ($action !== 'index') {
            $this->rbac->requirePermission($user,self::capability($def,$action));
        }
        return $def;
    }

    private static function scope(array $user, string $name, array $def, array &$values): string
    {
        $where = match($name) {
            'site'=>'id=1', 'pages'=>"mcode=1 AND EXISTS (SELECT 1 FROM ay_model m WHERE m.mcode='1' AND m.type='1' AND m.status=1)",
            'articles'=>CmsText::filter($user['_legacy'] ?? null,'mcode')." AND EXISTS (SELECT 1 FROM ay_model m
                WHERE m.mcode=CAST(ay_content.mcode AS CHAR) AND m.type='2' AND m.status=1)",
            'rewards'=>'tgid>0 AND uid>0', default=>'1=1',
        };
        if (!empty($def['area']) && isset($user['_legacy'])) {
            $areas = $user['_legacy']['areas'];
            if (!$areas) return '0=1';
            $where .= ' AND acode IN ('.implode(',',array_fill(0,count($areas),'?')).')';
            array_push($values,...$areas);
        }
        return $where;
    }

    private static function columns(array $def): string
    {
        $fields = [$def['primary'] ?? 'id', ...array_keys($def[4])];
        if (!empty($def['area'])) $fields[] = 'acode';
        return '`'.implode('`,`',$fields).'`'.($def[3]==='ay_ad'?',SHA2(adbody,256) AS creative_hash':'');
    }

    private static function visible(string $name, array $row, array $def): array
    {
        $fields = [];
        $locked = [];
        foreach ($def[4] as $key=>$meta) {
            $value = htmlspecialchars_decode((string)$row[$key], ENT_QUOTES);
            if ($name==='labels' && $key==='value' && $row['type']==='7') {
                $value = str_replace('<br>',"\n",$value);
            }
            if (($name==='labels' && $key==='value' && !in_array($row['type'],['1','6','7'],true))
                || ($name==='site' && preg_match('/[<>]/u',$value))
                || (in_array($meta[1] ?? '', ['link','download'], true) && preg_match('/(?:[?&](?:[^=]*token|key|sign|pass\w*|secret|auth|signature)=|:\/\/[^\/]+@)/i',$value))) {
                $value = '（仅限原流程处理）';
                $locked[] = $key;
            }
            $fields[$key] = $value;
        }
        return ['id'=>(int)$row[$def['primary'] ?? 'id'],'version'=>Op::version($row),'area'=>$row['acode'] ?? null,
            'values'=>$fields,'locked'=>$locked];
    }

    public function page(array $user, string $name, array $input): array
    {
        if ($name==='parameters') return $this->parameters($user);
        $def = $this->check($user,$name,'index');
        $primary = $def['primary'] ?? 'id';
        $page = MemberDesk::pageNumber($input);
        $word = MemberDesk::keyword($input);
        $params = [];
        $where = ' FROM `'.$def[3].'` WHERE '.self::scope($user,$name,$def,$params);
        $hierarchy=in_array($name,CatalogTree::NAMES,true);
        $tree=$hierarchy?CatalogTree::outline($this->db,$name,$where,$params):[];
        if (($input['node'] ?? '')!=='') {
            if (!$hierarchy || !is_string($input['node']) || !preg_match('/^[1-9][0-9]{0,9}$/D',$input['node'])) throw new HttpException(422,'请选择有效栏目。');
            $where.=' AND scode=?';
            $params[]=$input['node'];
        }
        if ($word !== '') {
            $parts = [];
            // A protected URL or value must not be discoverable through search totals either.
            foreach (array_slice(array_keys($def[4]),0,3) as $key) {
                if (in_array($def[4][$key][1] ?? '',['link','image','download'],true) || $key==='value') continue;
                $parts[] = "`$key` LIKE ? ESCAPE '!'";
                $params[] = '%'.MemberDesk::prefix($word);
            }
            if (ctype_digit($word)) {
                $parts[] = "`$primary`=?";
                $params[] = $word;
            }
            $where .= $parts ? ' AND ('.implode(' OR ',$parts).')' : ' AND 0=1';
        }
        $total = (int)Op::query($this->db, 'SELECT COUNT(*)'.$where,$params)->fetchColumn();
        $order = $name==='app' ? 'version_code DESC,' : (isset($def[4]['sorting']) ? 'sorting,' : '');
        $rows = Op::query($this->db, 'SELECT '.self::columns($def).$where." ORDER BY $order`$primary` DESC LIMIT 20 OFFSET ".(($page-1)*20),$params)->fetchAll();
        $fields = $actions = [];
        foreach ($def[4] as $key=>$meta) {
            $fields[] = ['key'=>$key, 'title'=>$meta[0], 'kind'=>$meta[1] ?? 'readonly', 'max'=>$meta[2] ?? 0, 'required'=>$meta[3] ?? false];
        }
        if (Op::ready(self::module($def)) && isset($user['_legacy'])) {
            foreach (['create','edit','delete'] as $action) {
                if ($hierarchy && $action!=='edit' && !CatalogTree::available()) continue;
                if (!self::toolEnabled($name,$action)) continue;
                if (self::matches($user['_legacy'],$def,$action) && $this->rbac->allows((int)$user['id'],self::capability($def,$action))) {
                    $actions[] = $action;
                }
            }
        }
        $textTools=in_array($name,['articles','pages'],true)?(new CmsText($this->db,$this->rbac,$this->operations))->tools($user,$name):[];
        $creative=$name==='ads' ? (new AdCreative($this->db,$this->rbac,$this->operations))->actions($user) : [];
        return ['total'=>$total,'current'=>$page,'fields'=>$fields,'size'=>20,'actions'=>$actions,'title'=>$def[0],'tree'=>$tree,
            'textTools'=>$textTools,'creative'=>$creative,'submissions'=>$name==='forms' && FormRecords::allowed($this->rbac,$user),
            'areas'=>!empty($def['area']) ? ($user['_legacy']['areas'] ?? []) : [], 'note'=>$def['note'] ?? '',
            'records'=>array_map(static fn(array $row)=>self::visible($name,$row,$def),$rows)];
    }

    /** Read-only coverage of the old configuration sections. Secret values, addresses,
     * templates and malformed settings never leave the SQL server. */
    private function parameters(array $user): array
    {
        $this->rbac->requirePermission($user,'settings.read');
        $groups=[
            '网站与会员'=>['close_site'=>'整站关闭','login_status'=>'会员登录','login_check_code'=>'登录验证码',
                'watermark_open'=>'图片水印','index_title'=>'首页标题模板','content_title'=>'内容标题模板'],
            '留言与评论'=>['message_status'=>'接收留言','message_verify'=>'留言审核','message_rqlogin'=>'留言需要登录',
                'comment_status'=>'接收评论','comment_verify'=>'评论审核','comment_anonymous'=>'匿名评论'],
            '邮件通知'=>['smtp_server'=>'发件服务','smtp_username'=>'发件账号','smtp_password'=>'发件授权',
                'smtp_ssl'=>'安全连接','message_send_mail'=>'留言通知','comment_send_mail'=>'评论通知'],
            '接口与收录'=>['api_open'=>'旧 CMS 接口','api_auth'=>'接口认证','api_appid'=>'认证账号','api_secret'=>'认证密钥',
                'baidu_zz_token'=>'普通收录授权','baidu_ks_token'=>'快速收录授权'],
        ];
        $presence=['smtp_server','smtp_username','smtp_password','api_appid','api_secret','baidu_zz_token',
            'baidu_ks_token','index_title','content_title'];
        $keys=array_keys(array_merge(...array_values($groups)));
        $holds=static fn(array $names)=>implode(',',array_fill(0,count($names),'?'));
        $sql="SELECT name, CASE WHEN name IN (".$holds($presence).") THEN IF(CHAR_LENGTH(TRIM(value))>0,'已配置','未填写')
                WHEN BINARY value='1' THEN '开启' WHEN BINARY value='0' THEN '关闭' ELSE '请核对' END AS flag
              FROM ay_config WHERE name IN (".$holds($keys).')';
        $labels=[];
        foreach (Op::query($this->db,$sql,[...$presence,...$keys]) as $row) {
            $key=strtolower($row['name']);
            $labels[$key]=!isset($labels[$key]) && $key===$row['name'] ? $row['flag'] : '请核对';
        }
        $result=[];
        foreach ($groups as $title=>$fields) {
            $items=[];
            foreach ($fields as $key=>$label) $items[]=['label'=>$label,'status'=>$labels[$key] ?? '未登记'];
            $result[]=compact('title','items');
        }
        return $result;
    }

    private static function toolEnabled(string $name,string $action): bool
    {
        if ($action==='delete' && in_array($name,['app','promotion'],true)) return getenv('ADMIN_V2_RETIRE_RELEASES_ENABLED')==='1';
        if (in_array($name,['models','fields','forms','form-fields','member-fields'],true)
            || ($name==='labels' && $action==='create') || ($name==='types' && $action!=='edit')
            || (in_array($name,['keywords','replace'],true) && $action==='delete')) return getenv('ADMIN_V2_CATALOG_TOOLS_ENABLED')==='1';
        return true;
    }

    public function submit(array $user, string $name, int $id, array $input): array
    {
        $action = $input['action'] ?? '';
        if (!in_array($action,['create','edit','delete'],true) || ($id===0)!==($action==='create')
            || array_diff(array_keys($input), ['action','version','area','fields','operationId','confirm','forceConfirmed'])
            || !is_array($input['fields'] ?? []) || ($action==='delete' && !empty($input['fields']))) {
            throw new HttpException(422,'请明确指定操作与字段。');
        }
        $def = $this->check($user,$name,$action);
        if (!self::toolEnabled($name,$action)) throw new HttpException(403,'未开启目录专项维护。');
        $permissions = [$def[1].'.read', self::capability($def,$action)];
        return $this->operations->run(self::module($def),$user,$input,'cms.'.$name.'.'.$action,'cms_'.$name,(string)$id,'',$permissions,
            function (PDO $db,array $current) use ($name,$action,$id,$input) {
                $def = $this->check($current,$name,$action);
                if (in_array($name,CatalogTree::NAMES,true) && $action!=='edit') {
                    return CatalogTree::mutate($db,$current,$name,$action,$id,$input);
                }
                if (in_array($name,['types','labels'],true) && $action==='create') {
                    return self::dictionary($db,$current,$name,$input['fields'] ?? []);
                }
                $params = [];
                $table = $def[3];
                $where = self::scope($current,$name,$def,$params);
                $old = [];
                if ($id) {
                    $primary = $def['primary'] ?? 'id';
                    $where .= " AND `$primary`=?";
                    $params[] = $id;
                    $old = Op::query($db,'SELECT '.self::columns($def)." FROM `$table` WHERE $where LIMIT 1",$params)->fetch();
                    if (!$old) throw new HttpException(404,'记录不存在或超出管理区域。');
                    Op::compare($old,$input['version'] ?? null);
                    foreach ($old as $key=>$value) {
                        if ($key==='creative_hash') {
                            $where.=' AND SHA2(adbody,256)=?';
                            $params[]=$value;
                            continue;
                        }
                        $where .= " AND CAST(`$key` AS BINARY) <=> CAST(? AS BINARY)";
                        $params[] = $value;
                    }
                }
                $resultId = $id;
                if ($action==='delete') {
                    if ($name==='types' && $id<7) throw new HttpException(409,'保留类型不能删除。');
                    if (in_array($name,['app','promotion'],true) && (string)$old['status']!=='0') {
                        throw new HttpException(409,'请先停用并重新核对记录。');
                    }
                    if ($name==='app' && (int)$old['force_update']===1) {
                        $this->rbac->requirePermission($current,'app.force');
                        if (($input['forceConfirmed'] ?? null)!==true) throw new HttpException(422,'强制更新版本需要额外确认。');
                    }
                    if ($name==='promotion') {
                        // Keep even disabled campaigns once they have generated traffic or a ledger reference.
                        $where.=' AND visits=0 AND NOT EXISTS (SELECT 1 FROM ay_tg_jinbi j WHERE j.tgid=?)';
                        $params[]=$id;
                    }
                    $statement = Op::query($db,"DELETE FROM `$table` WHERE $where LIMIT 1",$params);
                    if ($name==='promotion' && !$statement->rowCount()) throw new HttpException(409,'推广已使用或状态发生变化，请停用保留。');
                    $changes = [];
                } else {
                    $changes = $this->fields($current,$name,$def,$old,$input);
                    $now = gmdate('Y-m-d H:i:s',time()+28800);
                    if (!empty($def['stamps'])) {
                        $changes['update_user'] = 'v2-'.$current['legacyUcode'];
                        if (!$id) $changes['create_user'] = $changes['update_user'];
                    }
                    if (!empty($def['stamps']) || in_array($name,['app','promotion'],true)) {
                        $changes['update_time'] = $now;
                        if (!$id && $name!=='promotion') $changes['create_time'] = $now;
                    }
                    if ($id) {
                        $set = implode(',',array_map(static fn($field)=>"`$field`=?",array_keys($changes)));
                        $statement = Op::query($db,"UPDATE `$table` SET $set WHERE $where LIMIT 1",[...array_values($changes),...$params]);
                    } else {
                        if (!empty($def['area'])) {
                            $area = $input['area'] ?? '';
                            if (!in_array($area,$current['_legacy']['areas'],true)) throw new HttpException(403,'管理区域未授权。');
                            $changes['acode'] = $area;
                        }
                        $list = '`'.implode('`,`',array_keys($changes)).'`';
                        $bind = implode(',',array_fill(0,count($changes),'?'));
                        $statement = Op::query($db,"INSERT INTO `$table` ($list) VALUES ($bind)",array_values($changes));
                        $resultId = (int)$db->lastInsertId();
                    }
                }
                if ($statement->rowCount()!==1) throw new HttpException(409,'记录已改变，请刷新再核实。');
                $safe = array_flip(['status','adstatus','force_update','sorting','version_code']);
                return ($action==='create' ? ['created'=>$resultId] : []) + ['before'=>$old ? ['id'=>$id]+array_intersect_key($old,$safe) : null,
                    'after'=>['id'=>$resultId,'changed'=>array_keys($input['fields'] ?? []),'deleted'=>$action==='delete']+array_intersect_key($changes,$safe)];
            });
    }

    private static function dictionary(PDO $db,array $current,string $name,array $fields): array
    {
        $type=$name==='types';
        $keys=$type?['name','tcode','item','value','sorting']:['name','description','type'];
        if (array_diff(array_keys($fields),$keys) || array_diff($keys,array_keys($fields))) throw new HttpException(422,'字典字段不完整。');
        $operator='v2-'.$current['legacyUcode'];
        $text=static fn(string $key)=>self::clean(Manuscripts::text($fields[$key],30),'text',['名称','text',30,true]);
        $code=static fn(string $key)=>is_string($fields[$key]) && preg_match('/^[A-Za-z0-9_]{1,20}$/D',$fields[$key]);
        if ($type) {
            if (!$code('tcode') || !$code('value')) throw new HttpException(422,'类型编码与项值仅允许字母、数字、下划线，最多 20 位。');
            $title=$text('name');
            $args=[$fields['tcode'],$title,$text('item'),$fields['value'],self::clean(Manuscripts::text($fields['sorting'],10),'number',['排序','number']),$operator,$operator];
        } else {
            if (!$code('name') || !preg_match('/^[a-z]/D',$fields['name']) || !in_array($fields['type'],['1','6','7'],true)) throw new HttpException(422,'请用小写字母开头的标识，并选择文本、开关或多行文字。');
            $args=[$fields['name'],$text('description'),$fields['type'],$fields['type']==='6'?'0':'',$operator,$operator];
        }
        $db->exec('SET SESSION lock_wait_timeout=3');
        $db->exec($type?'LOCK TABLES ay_type WRITE':'LOCK TABLES ay_label WRITE');
        try {
            if ($type) {
                if (Op::query($db,'SELECT 1 FROM ay_type WHERE tcode=? AND (BINARY name<>BINARY ? OR item=? OR value=?) LIMIT 1',array_slice($args,0,4))->fetchColumn()) {
                    throw new HttpException(409,'同一类型需同名且不能重复添加相同项或值。');
                }
                Op::query($db,'INSERT INTO ay_type(tcode,name,item,value,sorting,create_user,update_user,create_time,update_time) VALUES(?,?,?,?,?,?,?,NOW(),NOW())',$args);
            } else {
                if (Op::query($db,'SELECT 1 FROM ay_label WHERE name=? LIMIT 1',[$args[0]])->fetchColumn()) throw new HttpException(409,'标签标识已存在。');
                Op::query($db,'INSERT INTO ay_label(name,description,type,value,create_user,update_user,create_time,update_time) VALUES(?,?,?,?,?,?,NOW(),NOW())',$args);
            }
            return ['created'=>(int)$db->lastInsertId(),'after'=>['changed'=>$keys]];
        } finally {
            $db->exec('UNLOCK TABLES');
        }
    }

    private function fields(array $user,string $name,array $def,array $old,array $input): array
    {
        $fields = $input['fields'] ?? [];
        $locked = $old ? self::visible($name,$old,$def)['locked'] : [];
        if (!$fields || array_diff_key($fields,$def[4]) || array_intersect(array_keys($fields),$locked)) {
            throw new HttpException(422,'未提交有效更改或含受限字段。');
        }
        $result = [];
        foreach ($def[4] as $key=>$meta) {
            if (!array_key_exists($key,$fields) && ($old || !isset($meta[1]))) continue;
            if (!isset($meta[1]) || !is_string($fields[$key] ?? null)) throw new HttpException(422,'字段不可编辑或提交不完整。');
            $value = trim($fields[$key]);
            if ($name==='keywords' && $key==='key') {
                $words=array_map('trim',explode(',',str_replace(['，','|'],',',$value)));
                if (in_array('',$words,true) || in_array('0',$words,true)) throw new HttpException(422,'词组不能含空项或单个 0。');
                $value=implode(',',$words);
            }
            if (preg_match('/[\x{10000}-\x{10ffff}]/u',$value) && $name!=='app') throw new HttpException(422,'此历史表不支持四字节字符。');
            $kind = $name==='labels' && $key==='value' && ($old['type'] ?? '')==='6' ? 'switch' : $meta[1];
            $result[$key] = self::clean($value,$kind,$meta);
            if ($name==='labels' && $key==='value' && ($old['type'] ?? '')==='7') {
                $result[$key] = preg_replace('/\R/u','<br>',$result[$key]);
                if (mb_strlen($result[$key])>500) throw new HttpException(422,'多行内容过长。');
            }
            if (isset($old[$key]) && (string)$old[$key]===$result[$key]) unset($result[$key]);
        }
        if (!$result) throw new HttpException(422,'尚未改动任何字段。');
        if ($name==='app') {
            $target = $result + $old;
            if (!preg_match('/^[0-9A-Za-z._-]{1,20}$/D',$target['version_name'])) throw new HttpException(422,'版本名称格式不正确。');
            self::url($target['download_url'],true);
            if ((int)$target['force_update']===1 || (int)($old['force_update'] ?? 0)===1) {
                $this->rbac->requirePermission($user,'app.force');
                if (($input['forceConfirmed'] ?? null)!==true) throw new HttpException(422,'强制更新版本需要额外确认。');
            }
        }
        return $result;
    }

    public static function clean(string $value,string $kind,array $meta): string
    {
        if ($kind==='switch' && in_array($value,['0','1'],true)) return $value;
        if (in_array($kind,['positive','number'],true) && preg_match('/^(0|[1-9][0-9]{0,9})$/D',$value)
            && (int)$value<=2147483647 && ($kind==='number' || (int)$value>0)) return $value;
        if (in_array($kind,['switch','positive','number'],true) || ($value==='' && !empty($meta[3]))
            || !mb_check_encoding($value,'UTF-8') || preg_match('/[<>\\\\{}\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|pboot\s*:/iu',$value)
            || ($kind!=='memo' && preg_match('/\R/u',$value))) {
            throw new HttpException(422,$meta[0].'格式不正确，请使用纯文本或规定的值。');
        }
        if ($value!=='' && in_array($kind,['link','download'],true)) self::url($value,$kind==='download');
        if ($kind==='image' && $value!=='' && !preg_match('~^/(?:static|uploads?)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpe?g|webp|png|gif)$~iD',$value)) {
            throw new HttpException(422,'请选择已上传的站内图片路径。');
        }
        $escaped = htmlspecialchars($value,ENT_QUOTES,'UTF-8');
        if (mb_strlen($escaped)>$meta[2]) throw new HttpException(422,$meta[0].'超过存储长度，请缩短。');
        return $escaped;
    }

    private static function url(string $value,bool $download): void
    {
        $url = parse_url($value);
        if (!$url || preg_match('~[\s<>"\x27\\\\]|(?:[?&](?:[^=]*token|key|sign|pass\w*|secret|auth|signature)=)~i',$value)
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
            throw new HttpException(422,'请勿使用带凭据或特殊端口的链接。');
        }
        if (!$download && str_starts_with($value,'/') && !str_starts_with($value,'//')) return;
        if (($url['scheme'] ?? '')!=='https' || !filter_var($value,FILTER_VALIDATE_URL) || !isset($url['host'])) {
            throw new HttpException(422,'请使用 HTTPS 地址或站内绝对路径。');
        }
        if ($download && (!in_array(strtolower($url['host']),explode(',',strtolower((string)getenv('ADMIN_V2_APP_DOWNLOAD_HOSTS'))),true)
            || isset($url['query']) || isset($url['fragment']))) {
            throw new HttpException(422,'下载地址必须来自核准的 HTTPS 主机，且不可包含查询串或锚点。');
        }
    }
}
