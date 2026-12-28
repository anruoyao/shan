<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Only search and category keys may cross the API. Never return arbitrary config rows. */
final class WapSettings
{
    private const SEARCH = ['placeholder'=>'请输入您想搜索的任何内容','hot_enabled'=>'1','rank_enabled'=>'1',
        'history_enabled'=>'1','history_limit'=>'20','hotwords'=>''];

    public function __construct(private PDO $db,private Rbac $rbac,private Op $operations)
    {
        require_once dirname(__DIR__,2).'/wap/include/search.fun.php';
        require_once dirname(__DIR__,2).'/wap/include/catalog.fun.php';
    }

    private function access(array $actor, int $category, bool $write): array
    {
        $permissions = $category ? ['catalog.read','books.read'] : ['settings.read'];
        if ($write) $permissions[] = $category ? 'catalog.manage' : 'settings.manage';
        foreach ($permissions as $permission) $this->rbac->requirePermission($actor,$permission);
        $p = $actor['_legacy'] ?? null;
        if ($category && $p && !LegacyIdentity::fullAccess($p) && !isset($p['levels']['/ContentSort/index'],$p['levels']['/ContentSort/mod'])) {
            throw new HttpException(403,'需要旧后台的栏目维护权限。');
        }
        if ($write && (!$p || getenv('ADMIN_V2_WAP_CONFIG_ENABLED')!=='1')) throw new HttpException(403,'未启用 WAP 受限写入。');
        return $permissions;
    }

    private static function config(PDO $db,int $category): array
    {
        if ($category) {
            $keys = array_map(static fn($name)=>sh_wap_catalog_key($category,$name),[...array_keys(sh_wap_catalog_sections()),'channel']);
        } else {
            $keys = ['wap_search_placeholder','wap_search_hot_enabled','wap_search_rank_enabled','wap_search_history_enabled',
                'wap_search_history_limit','wap_search_hot_count'];
            for ($i=1;$i<=20;$i++) $keys[] = 'wap_search_hot_'.$i;
        }
        $bind = implode(',',array_fill(0,count($keys),'?'));
        $rows = Op::query($db,"SELECT id,name,value FROM ay_config WHERE name IN ($bind) ORDER BY id",$keys)->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            if (isset($result[$row['name']]) || !in_array($row['name'],$keys,true)) {
                throw new HttpException(409,'配置存在重复或大小写不一致，请在旧站核对。');
            }
            $result[$row['name']] = $row;
        }
        return $result;
    }

    private static function eligible(PDO $db,int $category,string $scope,array $params): array
    {
        $sorts = $db->query('SELECT scode,pcode,acode,name FROM ay_content_sort WHERE mcode=18 AND status=1')->fetchAll();
        $index = array_column($sorts,null,'scode');
        $sort = $index[$category] ?? throw new HttpException(404,'未找到已启用的小说分类。');
        $allowed = [$category];
        foreach ($sorts as $row) {
            if ($row['acode']!==$sort['acode']) continue;
            $parent = (int)$row['pcode'];
            $seen = [];
            while ($parent && isset($index[$parent]) && !isset($seen[$parent])) {
                if ($parent===$category) {
                    $allowed[] = (int)$row['scode'];
                    break;
                }
                $seen[$parent] = true;
                $parent = (int)$index[$parent]['pcode'];
            }
        }
        $in = implode(',', $allowed);
        $books = Op::query($db,"SELECT b.id,b.title,b.subtitle FROM ay_content AS b WHERE b.mcode=18 AND b.acode=?
            AND b.status=1 AND b.scode IN ($in) AND $scope ORDER BY b.id DESC LIMIT 3001",[$sort['acode'],...$params])->fetchAll();
        if (count($books)>3000) throw new HttpException(422,'分类过大，请先使用旧站流程。');
        return [$sort,array_column($books,null,'id')];
    }

    private function context(PDO $db,array $actor,int $category,string $scope,array $params): array
    {
        $config = self::config($db,$category);
        $version = Op::version($config);
        $fields = $category ? [] : self::SEARCH;
        $books = [];
        $title = 'WAP 搜索';
        $fallback = !isset($config['wap_search_hot_count']);
        if ($category) {
            [$sort,$eligible] = self::eligible($db,$category,$scope,$params);
            if (isset($actor['_legacy']) && !in_array($sort['acode'],$actor['_legacy']['areas'],true)) {
                throw new HttpException(404,'未找到已授权的栏目。');
            }
            $title = htmlspecialchars_decode($sort['name'],ENT_QUOTES);
            foreach ($eligible as $book) {
                $books[] = ['id'=>(int)$book['id'],'title'=>htmlspecialchars_decode($book['title'],ENT_QUOTES),'serial'=>(string)$book['subtitle']!=='1'];
            }
            foreach (sh_wap_catalog_sections() as $section=>$label) {
                $ids = self::ids($config[sh_wap_catalog_key($category,$section)]['value'] ?? '');
                if (array_diff($ids,array_keys($eligible))) throw new HttpException(409,'推荐位含范围外或已下架的作品，需由有权管理员处理。');
                $fields[$section] = $ids;
            }
            $fields['channel'] = $config[sh_wap_catalog_key($category,'channel')]['value'] ?? 'auto';
        } else {
            foreach (self::SEARCH as $key=>$default) {
                $fields[$key] = htmlspecialchars_decode($config['wap_search_'.$key]['value'] ?? $default,ENT_QUOTES);
            }
            $count = min(20,(int)($config['wap_search_hot_count']['value'] ?? 0));
            $words = [];
            for ($i=1;$i<=$count;$i++) $words[] = htmlspecialchars_decode($config['wap_search_hot_'.$i]['value'] ?? '',ENT_QUOTES);
            $fields['hotwords'] = implode("\n",$words);
        }
        return compact('version','fields','title','books','fallback','config');
    }

    private static function ids(string $list): array
    {
        try {
            return sh_wap_catalog_ids($list);
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422,$e->getMessage());
        }
    }

    public function view(array $actor,int $category): array
    {
        $this->access($actor,$category,false);
        $params = [];
        $scope = $category ? BookAccess::where($this->rbac,$actor,$params) : '';
        $data = $this->context($this->db,$actor,$category,$scope,$params);
        unset($data['config']);
        $data['writable'] = isset($actor['_legacy']) && Op::ready('SITE') && getenv('ADMIN_V2_WAP_CONFIG_ENABLED')==='1'
            && $this->rbac->allows((int)$actor['id'],$category?'catalog.manage':'settings.manage');
        $data['sections'] = sh_wap_catalog_sections();
        return $data;
    }

    private static function normalize(int $category,array $input,array $data): array
    {
        $fields = $input['fields'] ?? null;
        if (!is_array($fields) || array_diff_key($fields,$data['fields']) || array_diff_key($data['fields'],$fields)) {
            throw new HttpException(422,'须完整提交设置。');
        }
        $values = [];
        if (!$category) {
            foreach ($fields as $key=>$value) {
                if (!is_string($value)) throw new HttpException(422,'请输入文字或选项。');
                $values['wap_search_'.$key] = $value;
            }
            try {
                $values = sh_wap_search_config_values($values);
            } catch (\InvalidArgumentException $e) {
                throw new HttpException(422,$e->getMessage());
            }
            foreach ($values as $k=>$v) $values[$k] = Catalog::clean($v,'text',['WAP 搜索设置','text',200]);
            return $values;
        }
        $books = array_column($data['books'],null,'id');
        foreach (sh_wap_catalog_sections() as $section=>$label) {
            $list = $fields[$section];
            if (!is_array($list) || !array_is_list($list) || array_filter($list,static fn($id)=>!is_int($id))) {
                throw new HttpException(422,'书籍编号列表有误。');
            }
            $ids = self::ids(implode(',',$list));
            foreach ($ids as $book) {
                if (!isset($books[$book]) || ($section==='serial' && !$books[$book]['serial'])) {
                    throw new HttpException(422,$label.'仅接受范围内符合条件的上架作品。');
                }
            }
            $values[sh_wap_catalog_key($category,$section)] = implode(',',$ids);
        }
        if (!in_array($fields['channel'],['auto','boy','girl'],true)) throw new HttpException(422,'请选择频道。');
        $values[sh_wap_catalog_key($category,'channel')] = $fields['channel'];
        return $values;
    }

    public function submit(array $actor,int $category,array $input): array
    {
        $permissions = $this->access($actor,$category,true);
        return $this->operations->run('SITE',$actor,$input,$category?'wap.categories.edit':'wap.search.edit','wap',(string)$category,'',$permissions,
            function (PDO $db,array $current) use ($category,$input) {
                $this->access($current,$category,true);
                $params = [];
                $scope = $category ? BookAccess::where($this->rbac,$current,$params) : '';
                // Legacy name has no unique index. Lock briefly so a concurrent first save cannot create duplicate keys.
                $db->exec('SET SESSION lock_wait_timeout=3');
                $db->exec('LOCK TABLES ay_config WRITE'.($category?', ay_content AS b READ, ay_content_sort READ':''));
                try {
                    $data = $this->context($db,$current,$category,$scope,$params);
                    Op::compare($data['config'],$input['version'] ?? null);
                    $values = self::normalize($category,$input,$data);
                    $bind = $rows = [];
                    foreach ($values as $key=>$value) {
                        if (($data['config'][$key]['value'] ?? null)===$value) continue;
                        $rows[] = '(?,?,?,2,255,?)';
                        array_push($bind,$data['config'][$key]['id'] ?? null,$key,$value,$category?'WAP分类推荐':'WAP搜索设置');
                    }
                    if (!$rows) throw new HttpException(422,'设置未更改。');
                    // One statement. Storage/connection errors on MyISAM are indeterminate and stay pending.
                    Op::query($db,'INSERT INTO ay_config(id,name,value,type,sorting,description) VALUES '.implode(',',$rows)
                        .' AS incoming ON DUPLICATE KEY UPDATE value=incoming.value',$bind);
                    $saved = self::config($db,$category);
                    if (array_diff_assoc($values,array_column($saved,'value','name'))) throw new \RuntimeException('WAP read-back mismatch.');
                    return ['before'=>['items'=>count($data['config'])],'after'=>['items'=>count($saved),'changes'=>count($rows)]];
                } finally {
                    $db->exec('UNLOCK TABLES');
                }
            });
    }
}
