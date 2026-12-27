<?php
declare(strict_types=1);

use Shan\AdminV2\{AdCreative,Catalog,CmsText,ConsoleOperation,FormRecords};

require __DIR__.'/linked-operator.php';
temporaryFixture($db,'ay_v2_media');
$actor=linkedOperator(['/Content/index/mcode/23','/Content/add','/Content/addbatch','/Content/mod','/Single/index/mcode/1','/Single/mod',
    '/Label/index','/Label/add','/Type/index','/Type/add','/Type/del','/Form/index','/Form/mod','/Model/index','/Model/mod',
    '/File/index','/Ad/add','/Ad/index','/Ad/status','/Ad/edit','/Ad/del','/Tags/index','/Tags/add','/Tags/del'],
    ['catalog.read','catalog.create','catalog.manage','catalog.delete','cms.create','cms.text','cms.batch','cms.publish',
    'assets.read','assets.manage','assets.delete','assets.creative','media.read','forms.read','schema.read','schema.manage','assets.words.remove']);
$ops=new ConsoleOperation($db,$rbac,$audit);
$cms=new CmsText($legacy,$rbac,$ops);
$catalog=new Catalog($legacy,$rbac,$ops);
$ads=new AdCreative($legacy,$rbac,$ops);
$area=$actor['_legacy']['areas'][0];
$code=random_int(200000,700000);
$cmd=static fn(string $action,array $fields=[],array $extra=[])=>['action'=>$action,'operationId'=>bin2hex(random_bytes(16)),'confirm'=>true]+$extra+($fields?['fields'=>$fields]:[]);
$first=static fn(string $name)=>$catalog->page($actor,$name,[])['records'][0];
$check=static function(array $result):int {
    checkConsole($result['state']==='success' && isset($result['objectId']),'insert completed and returned an id');
    return (int)$result['objectId'];
};
foreach (['ay_type','ay_label','ay_ad','ay_jin','ay_model','ay_form','ay_form_field'] as $table) {
    checkConsole(!$legacy->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn(),$table.' requires empty fixture');
}
checkConsole(!$legacy->query("SELECT 1 FROM ay_content_sort WHERE acode='$area' OR scode BETWEEN $code AND $code+3")->fetchColumn(),'unused categories');
$legacy->exec('CREATE TEMPORARY TABLE ay_diy_local_test (id INT PRIMARY KEY,create_time DATETIME,kind VARCHAR(200),phone VARCHAR(200))');
try {
    checkConsole(!$cms->tools($actor,'articles') && !$ads->actions($actor),'default closed');
    foreach (['CATALOG_TOOLS','AD_CREATIVE','CMS_TEXT'] as $switch) putenv('ADMIN_V2_'.$switch.'_ENABLED=1');
    foreach ([1,23,24,18] as $n=>$model) {
        fixtureRow($legacy,'ay_model',['type'=>$model===1?'1':'2','mcode'=>(string)$model,'status'=>1,'name'=>'测试模型'.$model]);
        fixtureRow($legacy,'ay_content_sort',['acode'=>$area,'name'=>'测试栏目'.$model,'mcode'=>$model,'status'=>1,'scode'=>$code+$n,'gid'=>'']);
        if ($model===23) continue;
        fixtureRow($legacy,'ay_content',['mcode'=>$model,'acode'=>$area,'scode'=>$code+$n,'title'=>'测试','content'=>'单页正文','status'=>0]);
        if ($model===1) $page=(int)$legacy->lastInsertId();
        else rejected(404,fn()=>$cms->detail($actor,'articles',(int)$legacy->lastInsertId()));
    }
    $setup=$cms->detail($actor,'articles',0);
    checkConsole(count($setup['categories'])===1 && $setup['categories'][0]['mcode']==='23','allowlisted model only');
    $fields=['title'=>'本站公告','body'=>"隔离正文 & 说明\n第二行",'sorting'=>'11','keywords'=>'','description'=>''];
    $new=['category'=>$code+1,'slug'=>'fixture-'.$code,'version'=>$setup['version']];
    rejected(422,fn()=>$cms->submit($actor,'articles',0,$cmd('create',$fields,['category'=>$code+2]+$new)));
    rejected(422,fn()=>$cms->submit($actor,'articles',0,$cmd('create',['body'=>'<b>非纯文本</b>']+$fields,$new)));
    $article=$check($cms->submit($actor,'articles',0,$cmd('create',$fields,$new)));
    rejected(409,fn()=>$cms->submit($actor,'articles',0,$cmd('create',$fields,$new)));
    $draft=$cms->detail($actor,'articles',$article);
    checkConsole($draft['fields']['body']===$fields['body'] && !$draft['status'],'safe draft text round-trip');
    $check($cms->submit($actor,'articles',$article,$cmd('copy',$fields,['slug'=>'second-'.$code,'version'=>$draft['version']])));
    $check($cms->submit($actor,'articles',0,$cmd('batch',$fields,['slug'=>'batch-'.$code]+$new)));
    checkConsole($catalog->page($actor,'articles',[])['total']===3,'copy, batch and authorized scope');
    $publish=$cmd('publish',[],['status'=>1,'version'=>$draft['version']]);
    $cms->submit($actor,'articles',$article,$publish);
    checkConsole($cms->detail($actor,'articles',$article)['status']===1,'publication');
    rejected(409,fn()=>$cms->submit($actor,'articles',$article,$cmd('edit',$fields,['version'=>$draft['version']])));
    $single=$cms->detail($actor,'pages',$page);
    $cms->submit($actor,'pages',$page,$cmd('edit',$fields,['version'=>$single['version']]));
    checkConsole($cms->detail($actor,'pages',$page)['fields']['title']===$fields['title'],'single page');
    $legacy->exec("UPDATE ay_content SET content='<strong>旧排版</strong>' WHERE id=$page");
    rejected(409,fn()=>$cms->detail($actor,'pages',$page));
    $label=['name'=>'fixture_label','description'=>'录入开关','type'=>'6'];
    $key=$check($catalog->submit($actor,'labels',0,$cmd('create',$label)));
    rejected(409,fn()=>$catalog->submit($actor,'labels',0,$cmd('create',$label)));
    $catalog->submit($actor,'labels',$key,$cmd('edit',['value'=>'1'],['version'=>$first('labels')['version']]));
    checkConsole($first('labels')['values']['value']==='1','label toggle');
    fixtureRow($legacy,'ay_type',['id'=>6,'tcode'=>'keep','name'=>'内置项']);
    rejected(409,fn()=>$catalog->submit($actor,'types',6,$cmd('delete',[],['version'=>$first('types')['version']])));
    $def=['name'=>'临时','tcode'=>'test','item'=>'测','value'=>'U','sorting'=>'1'];
    $type=$check($catalog->submit($actor,'types',0,$cmd('create',$def)));
    rejected(409,fn()=>$catalog->submit($actor,'types',0,$cmd('create',$def)));
    $types=array_column($catalog->page($actor,'types',[])['records'],null,'id');
    $catalog->submit($actor,'types',$type,$cmd('delete',[],['version'=>$types[$type]['version']]));
    $word=$check($catalog->submit($actor,'keywords',0,$cmd('create',['key'=>'清晨，早晨'])));
    checkConsole($first('keywords')['values']['key']==='清晨,早晨','normalized word group');
    $catalog->submit($actor,'keywords',$word,$cmd('delete',[],['version'=>$first('keywords')['version']]));
    fixtureRow($legacy,'ay_form',['fcode'=>'test','table_name'=>'ay_diy_local_test','form_name'=>'匿名问卷']);
    $form=$first('forms');
    $catalog->submit($actor,'forms',$form['id'],$cmd('edit',['form_name'=>'问卷'],['version'=>$form['version']]));
    fixtureRow($legacy,'ay_form_field',['fcode'=>'test','name'=>'kind','description'=>'类别']);
    fixtureRow($legacy,'ay_form_field',['fcode'=>'test','name'=>'phone','description'=>'电话']);
    $legacy->exec("INSERT INTO ay_diy_local_test VALUES(1,NOW(),'精选','私密'),(2,NOW(),'user@example.invalid','私密')");
    rejected(403,fn()=>FormRecords::page($legacy,$rbac,$actor,$form['id'],[]));
    putenv('ADMIN_V2_FORM_COLUMNS={"test":{"ay_diy_local_test":["phone"]}}');
    rejected(403,fn()=>FormRecords::page($legacy,$rbac,$actor,$form['id'],[]));
    putenv('ADMIN_V2_FORM_COLUMNS={"test":{"ay_diy_local_test":["kind"]}}');
    $view=FormRecords::page($legacy,$rbac,$actor,$form['id'],[]);
    checkConsole($view['records'][0]['kind']==='（已隐藏）' && !isset($view['records'][1]['phone']) && $view['records'][1]['kind']==='精选','restricted form fields');
    $file=bin2hex(random_bytes(16));
    fixtureRow($db,'ay_v2_media',['file_key'=>$file,'caption'=>'测试','ready'=>1]);
    $asset=['title'=>'隔离素材','surface'=>'2','path'=>'/club/','image'=>"/static/upload/v2-media/$file.webp"];
    rejected(422,fn()=>$ads->save($actor,0,$cmd('add',['path'=>'//other.invalid/']+$asset)));
    $ad=$check($ads->save($actor,0,$cmd('add',$asset)));
    $info=$ads->detail($actor,$ad);
    checkConsole(!$info['active'] && $info['fields']['image']===$asset['image'],'advertisement draft');
    $old=$first('ads');
    $ads->save($actor,$ad,$cmd('edit',['path'=>'/']+$asset,['version'=>$info['version']]));
    rejected(409,fn()=>$catalog->submit($actor,'ads',$ad,$cmd('edit',['adstatus'=>'1'],['version'=>$old['version']])));
    $catalog->submit($actor,'ads',$ad,$cmd('edit',['adstatus'=>'1'],['version'=>$first('ads')['version'] ]));
    rejected(409,fn()=>$ads->save($actor,$ad,$cmd('del',[],['version'=>$ads->detail($actor,$ad)['version']])));
    $catalog->submit($actor,'ads',$ad,$cmd('edit',['adstatus'=>'0'],['version'=>$first('ads')['version']]));
    $ads->save($actor,$ad,$cmd('del',[],['version'=>$ads->detail($actor,$ad)['version']]));
    fixtureRow($legacy,'ay_ad',['adname'=>'非图片素材','adbody'=>'旧版内容']);
    rejected(409,fn()=>$ads->detail($actor,$first('ads')['id']));
    $events=json_encode($db->query('SELECT * FROM ay_v2_audit_events')->fetchAll(),JSON_UNESCAPED_UNICODE);
    checkConsole(!str_contains($events,'隔离素材') && !str_contains($events,'隔离正文'),'no body or ad info in audit');
    echo "PASS single and model scope, publish, draft/copy/batch, dictionary, schema, forms and image ads\n";
} finally {
    $legacy->exec("DELETE FROM ay_content WHERE acode='$area'");
    $legacy->exec("DELETE FROM ay_content_sort WHERE acode='$area'");
    $legacy->exec("DELETE FROM ay_model WHERE name LIKE '测试模型%' AND mcode IN ('1','23','24','18')");
    $legacy->exec("DELETE FROM ay_label WHERE name='fixture_label'");
    $legacy->exec("DELETE FROM ay_type WHERE tcode IN ('keep','test')");
    $legacy->exec("DELETE FROM ay_jin WHERE `key`='清晨,早晨'");
    $legacy->exec("DELETE FROM ay_form WHERE fcode='test'");
    $legacy->exec("DELETE FROM ay_form_field WHERE fcode='test'");
    $legacy->exec("DELETE FROM ay_ad WHERE adname IN ('隔离素材','非图片素材')");
}
