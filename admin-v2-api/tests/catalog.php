<?php
declare(strict_types=1);

use Shan\AdminV2\{Catalog,ConsoleOperation,WapSettings};

require __DIR__.'/linked-operator.php';
putenv('ADMIN_V2_WAP_CONFIG_ENABLED=1');
putenv('ADMIN_V2_TREE_ENABLED=1');
putenv('ADMIN_V2_APP_DOWNLOAD_HOSTS=download.invalid');
$actor = linkedOperator(['/admin/Site/index','/Site/mod','/Link/index','/Link/add','/Link/mod','/Link/del',
    '/Slide/index','/ContentSort/index','/ContentSort/add','/ContentSort/mod','/Config/index','/Sort/index','/App/index','/App/add','/App/edit',
    '/Zt/index','/Zt/add','/Zt/mod','/Zt/del','/Tg/index','/Tg/add','/Tg/edit','/Tg/del','/App/del'],
    ['site.read','site.manage','assets.read','assets.manage','assets.delete','catalog.read','catalog.manage',
        'catalog.create','catalog.delete','settings.read','settings.manage','books.read','app.read','app.manage','app.force','app.retire','assets.retire']);
$ops = new ConsoleOperation($db,$rbac,$audit);
$desk = new Catalog($legacy,$rbac,$ops);
$wap = new WapSettings($legacy,$rbac,$ops);
$area = $actor['_legacy']['areas'][0];
$id = random_int(200000,900000);
$command = static fn()=>['operationId'=>bin2hex(random_bytes(16)),'confirm'=>true];
$get = static fn(string $name)=>$desk->page($actor,$name,[])['records'][0];
$edit = static fn(array $row,array $fields)=>$command()+['action'=>'edit','version'=>$row['version'],'fields'=>$fields];
$link = ['name'=>'隔离站点','link'=>'https://example.invalid','logo'=>'','gid'=>'1','sorting'=>'255'];
$version = ['version_name'=>'2.0.1','version_code'=>(string)$id,'download_url'=>'https://download.invalid/test.apk',
    'changelog'=>'隔离版本','force_update'=>'1','status'=>'0'];
foreach (['ay_link','ay_config','ay_site','ay_app_version','ay_tg','ay_tg_jinbi'] as $table) {
    checkConsole(!(int)$legacy->query("SELECT COUNT(*) FROM $table")->fetchColumn(), 'empty fixture required: '.$table);
}
// Other tests can have unrelated book fixtures; this suite owns only a fresh area and two exact IDs.
foreach (['ay_content_sort'=>'scode','ay_content'=>'id'] as $table=>$column) {
    checkConsole(!$legacy->query("SELECT 1 FROM $table WHERE acode='$area' OR $column IN ($id,$id+1) LIMIT 1")->fetchColumn(),'reserved catalog fixtures');
}
try {
    $resources = array_column($desk->resources($actor),'code');
    checkConsole(!in_array('ads',$resources,true) && in_array('site',$resources,true),'resource visibility');
    rejected(403,fn()=>$desk->page($actor,'ads',[]));
    rejected(403,fn()=>$desk->submit($actor,'slides',0,$command()+['action'=>'create','fields'=>[]]));
    fixtureRow($legacy,'ay_site',['id'=>1,'acode'=>$area,'title'=>'本机网站','icp'=>'<b>旧代码</b>','statistical'=>'绝不返回']);
    $site = $get('site');
    checkConsole(!isset($site['values']['statistical']) && in_array('icp',$site['locked'],true),'unsafe fields absent');
    rejected(422,fn()=>$desk->submit($actor,'site',1,$edit($site,['statistical'=>'修改'])));
    rejected(422,fn()=>$desk->submit($actor,'site',1,$edit($site,['title'=>'<script>禁止</script>'])));
    $desk->submit($actor,'site',1,$edit($site,['title'=>'山海 & 书盟']));
    checkConsole($get('site')['values']['title']==='山海 & 书盟','escaped plain text');
    rejected(409,fn()=>$desk->submit($actor,'site',1,$edit($site,['title'=>'陈旧'])));
    $add = static fn(array $fields,string $zone)=>$command()+['action'=>'create','fields'=>$fields,'area'=>$zone];
    rejected(403,fn()=>$desk->submit($actor,'links',0,$add($link,'wrong')));
    rejected(422,fn()=>$desk->submit($actor,'links',0,$add(['link'=>'//external.invalid']+$link,$area)));
    $desk->submit($actor,'links',0,$add($link,$area));
    $item = $get('links');
    $desk->submit($actor,'links',$item['id'],$edit($item,['sorting'=>'4']));
    checkConsole($get('links')['values']['sorting']==='4','updated ranking');
    $desk->submit($actor,'links',$item['id'],$command()+['action'=>'delete','version'=>$get('links')['version']]);
    checkConsole($desk->page($actor,'links',[])['total']===0,'deleted selected link only');
    rejected(422,fn()=>$desk->submit($actor,'app',0,$add($version,$area)));
    rejected(422,fn()=>$desk->submit($actor,'app',0,$add(['download_url'=>'https://unexpected.invalid/file']+$version,$area)+['forceConfirmed'=>true]));
    $desk->submit($actor,'app',0,$add($version,$area)+['forceConfirmed'=>true]);
    checkConsole($get('app')['values']['force_update']==='1','forced update recorded');
    $del=static fn(string $name,array $row,bool $confirm=false)=>$desk->submit($actor,$name,$row['id'],
        $command()+['action'=>'delete','version'=>$row['version'],'forceConfirmed'=>$confirm]);
    putenv('ADMIN_V2_RETIRE_RELEASES_ENABLED=0');
    rejected(403,fn()=>$del('app',$get('app'),true));
    putenv('ADMIN_V2_RETIRE_RELEASES_ENABLED=1');
    rejected(422,fn()=>$del('app',$get('app')));
    $db->exec("DELETE FROM ay_v2_role_permissions WHERE role_id=2 AND permission_code='app.force'");
    rejected(403,fn()=>$del('app',$get('app'),true));
    $db->exec("INSERT INTO ay_v2_role_permissions VALUES (2,'app.force',NOW())");
    $release=$get('app');
    $desk->submit($actor,'app',$release['id'],$edit($release,['status'=>'1'])+['forceConfirmed'=>true]);
    rejected(409,fn()=>$del('app',$get('app'),true));
    $desk->submit($actor,'app',$release['id'],$edit($get('app'),['status'=>'0'])+['forceConfirmed'=>true]);
    checkConsole($del('app',$get('app'),true)['state']==='success','inactive release only');
    $desk->submit($actor,'promotion',0,$add(['link'=>'/fixture-'.$id,'status'=>'0'],$area));
    $promo=$get('promotion');
    $tid=$promo['id'];
    fixtureRow($legacy,'ay_tg_jinbi',['tgid'=>$tid,'ding'=>'test'.$id]);
    rejected(409,fn()=>$del('promotion',$promo));
    $legacy->exec("DELETE FROM ay_tg_jinbi WHERE tgid=$tid AND ding='test$id'");
    $legacy->exec("UPDATE ay_tg SET visits=1 WHERE id=$tid");
    rejected(409,fn()=>$del('promotion',$get('promotion')));
    $legacy->exec("UPDATE ay_tg SET visits=0 WHERE id=$tid");
    checkConsole($del('promotion',$get('promotion'))['state']==='success','no traffic and no ledger');
    fixtureRow($legacy,'ay_config',['name'=>'irrelevant','value'=>'绝不返回']);
    fixtureRow($legacy,'ay_config',['name'=>'smtp_password','value'=>'绝不返回']);
    fixtureRow($legacy,'ay_config',['name'=>'comment_verify','value'=>'1']);
    $params=json_encode($desk->page($actor,'parameters',[]),JSON_UNESCAPED_UNICODE);
    checkConsole(!str_contains($params,'绝不返回') && !str_contains($params,'smtp_password') && str_contains($params,'已配置') && str_contains($params,'开启'),'configuration flags only');
    rejected(404,fn()=>$desk->submit($actor,'parameters',1,$edit($site,['api_open'=>'1'])));
    $search = $wap->view($actor,0);
    checkConsole($search['fallback'] && !str_contains(json_encode($search,JSON_UNESCAPED_UNICODE),'绝不返回'),'allowlisted search keys');
    $save = static fn(array $row,array $updates)=>$command()+['fields'=>$updates+$row['fields'],'version'=>$row['version']];
    $wap->submit($actor,0,$save($search,['hotwords'=>"山海\n飞鱼\n山海"]));
    rejected(409,fn()=>$wap->submit($actor,0,$save($search,[])));
    $saved = $wap->view($actor,0);
    checkConsole(!$saved['fallback'] && $saved['fields']['hotwords']==="山海\n飞鱼",'old term rules, no duplicates');
    $wap->submit($actor,0,$save($saved,['hotwords'=>'','history_limit'=>'6']));
    checkConsole($wap->view($actor,0)['fields']['history_limit']==='6','update existing config');
    fixtureRow($legacy,'ay_content_sort',['scode'=>$id,'pcode'=>'0','acode'=>$area,'mcode'=>'18','name'=>'分类','status'=>1,'listtpl'=>'list.html','contenttpl'=>'article.html']);
    fixtureRow($legacy,'ay_content_sort',['scode'=>$id+1,'pcode'=>$id,'acode'=>$area,'mcode'=>'18','name'=>'子分类','status'=>1]);
    foreach (['0','1'] as $key=>$done) {
        fixtureRow($legacy,'ay_content',['id'=>$id+$key,'acode'=>$area,'mcode'=>18,'title'=>'测试作品','status'=>1,
            'scode'=>$id+$key,'subtitle'=>$done,'ucode'=>$actor['legacyUcode']]);
    }
    $cat = $wap->view($actor,$id);
    checkConsole(count($cat['books'])===2,'active category and children');
    rejected(422,fn()=>$wap->submit($actor,$id,$save($cat,['serial'=>[$id+1]])));
    $wap->submit($actor,$id,$save($cat,['serial'=>[$id],'hot'=>[$id+1,$id],'channel'=>'girl']));
    checkConsole($wap->view($actor,$id)['fields']['hot']===[$id+1,$id],'ordered WAP recommendations');
    $fields=['name'=>'试行栏目','filename'=>'v2-sh-'.$id,'pcode'=>(string)$id,'source'=>(string)$id];
    rejected(403,fn()=>$desk->submit($actor,'categories',0,$add($fields,'wrong')));
    $made=$desk->submit($actor,'categories',0,$add($fields,$area));
    checkConsole(isset($made['objectId']) && $made['state']==='success','category draft, generated ID');
    $tree=$desk->page($actor,'categories',[])['tree'];
    checkConsole(count($tree)===3 && $tree[2]['status']===0 && $tree[2]['depth']===1,'outline, no inactive publishing');
    $node=$desk->page($actor,'categories',['node'=>(string)$tree[2]['scode']]);
    checkConsole($node['total']===1 && $node['records'][0]['values']['name']==='试行栏目','exact node and tree');
    rejected(409,fn()=>$desk->submit($actor,'categories',0,$add($fields,$area)));
    rejected(403,fn()=>$desk->submit($actor,'categories',$id,$command()+['action'=>'delete']));
    $topic=['name'=>'试行专题','filename'=>'v2-zt-'.$id,'pcode'=>'0'];
    $top=$desk->submit($actor,'topics',0,$add($topic,''))['objectId'];
    $leaf=$desk->submit($actor,'topics',0,$add(['pcode'=>$top,'filename'=>'v2-sub-'.$id]+$topic,''))['objectId'];
    $remove=static fn($number)=>$desk->submit($actor,'topics',(int)$number,$command()+['action'=>'delete',
        'version'=>$desk->page($actor,'topics',['node'=>$number])['records'][0]['version']]);
    rejected(409,fn()=>$remove($top));
    $legacy->exec("UPDATE ay_content SET zt=',$leaf,' WHERE id=$id");
    rejected(409,fn()=>$remove($leaf));
    $legacy->exec("UPDATE ay_content SET zt='' WHERE id=$id");
    checkConsole($remove($leaf)['state']==='success' && $remove($top)['state']==='success','only empty leaf topics can be deleted');
    checkConsole(!str_contains(json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE),'飞鱼'),'no config values in audit');
    echo "Catalog policy, site, links, version, WAP search and categories passed.\n";
} finally {
    $legacy->exec("DELETE FROM ay_zt WHERE filename IN ('v2-zt-$id','v2-sub-$id') AND name='试行专题'");
    $legacy->exec("DELETE FROM ay_site WHERE id=1 AND acode='$area'");
    $legacy->exec("DELETE FROM ay_link WHERE acode='$area'");
    $legacy->exec("DELETE FROM ay_app_version WHERE version_code=$id");
    $legacy->exec("DELETE FROM ay_tg_jinbi WHERE ding='test$id'");
    $legacy->exec("DELETE FROM ay_tg WHERE link='/fixture-$id'");
    $legacy->exec("DELETE FROM ay_config WHERE name IN ('irrelevant','smtp_password','comment_verify') OR name LIKE 'wap!_search!_%' ESCAPE '!' OR name LIKE 'wap!_cat!_{$id}!_%' ESCAPE '!'");
    $legacy->exec("DELETE FROM ay_content_sort WHERE acode='$area'");
    $legacy->exec("DELETE FROM ay_content WHERE acode='$area'");
}
