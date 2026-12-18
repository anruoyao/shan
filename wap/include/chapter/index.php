<?php
require_once(dirname(__DIR__).'/catalog.fun.php');
require_once dirname(__DIR__, 3) . '/include/reading-progress.fun.php';
$pbstr='template,scode,name,id,page,title,status,likes,oppose,author,ico,visits,update_time,subtitle,subscode,keywords,description,over,$orderby,zd,zdurl,mcode,tip_';
$pbstr=explode(',',$pbstr);
foreach($pbstr as $v){
	if(!isset($$v)){
		global $$v;
	}
}
$id=$path[2];
$page=$path[3];
$arr=array('&','=','?');
foreach($arr as $v){
	$id=explode($v,$id);
	$id=$id[0];
	$page=explode($v,$page);
	$page=$page[0];
}
if(strstr($id,'x') && is_numeric(substr($id,1))){
	$id=ltrim($id,'x');
	$orderby='desc';
}
if(is_numeric($id)){
	$sql="id=$id";
}else{
	$sql="filename='$id'";
	$id='';
}
$x=$dsql->one("select * from ay_content where $sql limit 1",1);
foreach($pbstr as $v){
	if(!$$v){
		$$v=$x[$v];
	}
}
if(!$scode || !$status){
	require_once(dirname(__FILE__).'/../../404.html');
	exit;
}
if($orderby){
	$zd='正序';
	$zdurl=pbcode('chapter',$id);
}else{
	$zd='倒序';
	$zdurl=pbcode('chapter','x'.$id,'','','','','',1);
}
$x_=checkuid($mcode,$id,'','','wap');
$arr=explode('{697}',$x_);
$tip_=$arr[1];
$title=decode_string($title);
$keywords=decode_string($keywords);
$description=decode_string($description);
$author=sh_public_author_name(decode_string($author));
$ico=ico($ico,1);
if($subtitle==1){
	$over='完结';
}else{
	$over='连载';
}
$x=$dsql->one("select xid from ay_article where status=1 and id=$id order by xid desc limit 1",1);
$lastid=$x['xid'];
$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
$name=$x['name'];

// 起点风格目录需要章节元信息。旧库没有 updated_at 时仍可正常展示，
// 更新时间回退到作品更新时间，避免目录页因迁移未执行而报错。
$sh_wap_chapter_date_fields = array();
$sh_wap_chapter_date_result = $dsql->query(
	"show columns from ay_article where Field in ('updated_at','first_published_at','writing_submitted_at')",
	'slave'
);
while ($sh_wap_chapter_date_result && ($sh_wap_chapter_date_column = $sh_wap_chapter_date_result->fetch_assoc())) {
	$sh_wap_chapter_date_fields[$sh_wap_chapter_date_column['Field']] = true;
}
if ($sh_wap_chapter_date_result) {
	$sh_wap_chapter_date_result->free();
}
$sh_wap_chapter_fields = 'xid as chapter_xid,xtitle as chapter_title,content as chapter_content';
foreach (array(
	'updated_at' => 'chapter_updated_at',
	'first_published_at' => 'chapter_first_published_at',
	'writing_submitted_at' => 'chapter_writing_submitted_at'
) as $sh_wap_chapter_date_column => $sh_wap_chapter_alias) {
	if (isset($sh_wap_chapter_date_fields[$sh_wap_chapter_date_column])) {
		$sh_wap_chapter_fields .= ',' . $sh_wap_chapter_date_column . ' as ' . $sh_wap_chapter_alias;
	}
}
$sh_wap_chapter_rows = array();
$sh_wap_chapter_result = $dsql->query(
	"select $sh_wap_chapter_fields from ay_article where status=1 and id=$id order by xid " . ($orderby ? 'desc' : 'asc'),
	'slave'
);
while ($sh_wap_chapter_result && ($sh_wap_chapter_row = $sh_wap_chapter_result->fetch_assoc())) {
	$sh_wap_chapter_rows[] = $sh_wap_chapter_row;
}
if ($sh_wap_chapter_result) {
	$sh_wap_chapter_result->free();
}
$sh_wap_chapter_free = max(0, intval($GLOBALS['free_chapter'] ?? 0));
$sh_wap_chapter_price = max(0, intval($GLOBALS['chapter_jb'] ?? 0));
$sh_wap_chapter_access = $dsql->one("select jinbi,jifen from ay_content where id=$id limit 1", 1);
$sh_wap_chapter_paid = $sh_wap_chapter_price > 0
	&& intval($sh_wap_chapter_access['jinbi'] ?? 0) > 0
	&& intval($sh_wap_chapter_access['jifen'] ?? 0) <= 0;
$sh_wap_chapter_number = 0;
$sh_wap_chapter_total = count((array) $sh_wap_chapter_rows);
foreach ($sh_wap_chapter_rows as &$sh_wap_chapter_row) {
	if (is_object($sh_wap_chapter_row)) {
		$sh_wap_chapter_row = get_object_vars($sh_wap_chapter_row);
	}
	if (!isset($sh_wap_chapter_row['chapter_xid'])) {
		$sh_wap_chapter_row['chapter_xid'] = $sh_wap_chapter_row['xid'] ?? $sh_wap_chapter_row[0] ?? 0;
	}
	if (!isset($sh_wap_chapter_row['chapter_title'])) {
		$sh_wap_chapter_row['chapter_title'] = $sh_wap_chapter_row['xtitle'] ?? $sh_wap_chapter_row[1] ?? '';
	}
	if (!isset($sh_wap_chapter_row['chapter_content'])) {
		$sh_wap_chapter_row['chapter_content'] = $sh_wap_chapter_row['content'] ?? $sh_wap_chapter_row[2] ?? '';
	}
	if (!isset($sh_wap_chapter_row['chapter_updated_at'])) {
		$sh_wap_chapter_row['chapter_updated_at'] = $sh_wap_chapter_row['updated_at'] ?? $sh_wap_chapter_row[3] ?? '';
	}
	$sh_wap_chapter_number++;
	$sh_wap_chapter_row['number'] = $orderby ? ($sh_wap_chapter_total - $sh_wap_chapter_number + 1) : $sh_wap_chapter_number;
	$sh_wap_chapter_row['title'] = decode_string($sh_wap_chapter_row['chapter_title'] ?? '');
	$sh_wap_chapter_text = html_entity_decode(strip_tags((string) ($sh_wap_chapter_row['chapter_content'] ?? '')), ENT_QUOTES, 'UTF-8');
	$sh_wap_chapter_text = preg_replace('/\s+/u', '', $sh_wap_chapter_text);
	$sh_wap_chapter_row['words'] = function_exists('mb_strlen')
		? mb_strlen($sh_wap_chapter_text, 'UTF-8')
		: strlen($sh_wap_chapter_text);
	$sh_wap_chapter_updated_value = '';
	foreach (array('chapter_updated_at', 'chapter_first_published_at', 'chapter_writing_submitted_at') as $sh_wap_chapter_date_key) {
		if (!empty($sh_wap_chapter_row[$sh_wap_chapter_date_key])) {
			$sh_wap_chapter_updated_value = $sh_wap_chapter_row[$sh_wap_chapter_date_key];
			break;
		}
	}
	if ($sh_wap_chapter_updated_value === '') {
		$sh_wap_chapter_updated_value = $update_time;
	}
	$sh_wap_chapter_row['updated_at'] = strtotime($sh_wap_chapter_updated_value) ? $sh_wap_chapter_updated_value : '';
	$sh_wap_chapter_row['paid'] = $sh_wap_chapter_paid && $sh_wap_chapter_row['number'] > $sh_wap_chapter_free;
	$sh_wap_chapter_row['url'] = pbcode('article', $sh_wap_chapter_row['chapter_xid']);
}
unset($sh_wap_chapter_row);

$sh_wap_chapter_current_xid = 0;
$sh_wap_chapter_uid = intval(session('pboot_ucode'));
if ($sh_wap_chapter_uid) {
	if (sh_reading_progress_ready($dsql)) {
		$sh_wap_chapter_progress = sh_reading_progress_get($dsql, $sh_wap_chapter_uid, intval($id));
		if (!empty($sh_wap_chapter_progress['progress']['chapter_id'])) {
			$sh_wap_chapter_current_xid = intval($sh_wap_chapter_progress['progress']['chapter_id']);
		}
	} else {
		$sh_wap_chapter_legacy = sh_reading_progress_legacy($dsql, $sh_wap_chapter_uid);
		$sh_wap_chapter_current_xid = intval($sh_wap_chapter_legacy[intval($id)] ?? 0);
	}
}
if ($sh_wap_chapter_current_xid) {
	$sh_wap_chapter_progress_check = $dsql->one("select xid from ay_article where status=1 and id=$id and xid=$sh_wap_chapter_current_xid limit 1", 1);
	if (!$sh_wap_chapter_progress_check) {
		$sh_wap_chapter_current_xid = 0;
	}
}
if (!$sh_wap_chapter_current_xid && !empty($_COOKIE['Readed']) && is_string($_COOKIE['Readed'])) {
	if (preg_match('/(?:^|,)' . preg_quote((string) $id, '/') . '-([1-9][0-9]*)/', $_COOKIE['Readed'], $sh_wap_chapter_match)) {
		$sh_wap_chapter_candidate = intval($sh_wap_chapter_match[1]);
		$sh_wap_chapter_check = $dsql->one("select xid from ay_article where status=1 and id=$id and xid=$sh_wap_chapter_candidate limit 1", 1);
		if ($sh_wap_chapter_check) {
			$sh_wap_chapter_current_xid = $sh_wap_chapter_candidate;
		}
	}
}

$template='chapter.html';
require_once(dirname(__FILE__)."/../../template/".$template);
?>
