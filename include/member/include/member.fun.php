<?php
global $uid,$my,$page,$QUERY_STRING_ARR,$is4wap;
require_once dirname(__DIR__,2).'/book-contract-state.fun.php';
require_once dirname(__DIR__,2).'/book-description.fun.php';
require_once __DIR__.'/author-audit.fun.php';
require_once __DIR__.'/member-payment-audit.fun.php';
$x=$_SERVER['QUERY_STRING'] ?? '';
$memberPath=ltrim(defined('P') && P ? P : explode('&',$x,2)[0],'/');
if(strpos($memberPath,'member/')!==0){
	$route=$_GET['p'] ?? ($_SERVER['PATH_INFO'] ?? '');
	$memberPath=is_string($route)?ltrim($route,'/'):'';
}
if(strpos($memberPath,'member/')===0){
	$x=substr($memberPath,strlen('member/'));
}
$QUERY_STRING_ARR=explode('/',$x);
$my=$QUERY_STRING_ARR[0];
$page=$QUERY_STRING_ARR[1] ?? '';
$is4wap=is_mobile();

function author_csrf_token(){
	$uid=session('pboot_ucode');
	$csrf=session('author_csrf_token');
	if(($csrf['uid'] ?? null)!==$uid || !is_string($csrf['token'] ?? null) || $csrf['token']===''){
		$csrf=array('uid'=>$uid,'token'=>bin2hex(random_bytes(32)));
		session('author_csrf_token',$csrf);
	}
	return $csrf['token'];
}

function author_csrf_valid(){
	$csrf=session('author_csrf_token');
	$submitted=$_POST['author_csrf_token'] ?? null;
	return ($_SERVER['REQUEST_METHOD'] ?? '')==='POST'
		&& ($csrf['uid'] ?? null)===session('pboot_ucode')
		&& is_string($csrf['token'] ?? null) && $csrf['token']!=='' && is_string($submitted)
		&& hash_equals($csrf['token'],$submitted);
}

function author_require_csrf(){
	if(!author_csrf_valid()){
		http_response_code(403);
		if(($_SERVER['HTTP_X_SHBOOK_NOTICE'] ?? '')==='1'){
			require_once dirname(__DIR__,2).'/site-notice.fun.php';
			if(sh_site_notice_requested()) sh_site_notice_error('请求验证失败，请刷新页面后重试！');
		}
		error('请求验证失败，请刷新页面后重试！',-1,3);
	}
}

function author_object_id($value){
	if((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)){
		return 0;
	}
	$id=(int)$value;
	return $id>0 && (string)$id===ltrim((string)$value,'0') ? $id : 0;
}

function author_book_url($action,$bookId,$xid=0){
	return pbcode('member',$action.'/'.$bookId.($xid?'/'.$xid:''));
}

function author_require_book($uid,$bookId,$forUpdate=false){
	global $dsql;
	$uid=author_object_id($uid);
	$bookId=author_object_id($bookId);
	$book=null;
	if($uid && $bookId){
		$sql="select * from ay_content where id=$bookId and uid=$uid limit 1".($forUpdate?' for update':'');
		$book=$dsql->query($sql)->fetch_assoc();
	}
	if(!$book){
		if($forUpdate){
			$dsql->query('ROLLBACK');
		}
		http_response_code(404);
		error('作品不存在或无权访问！',pbcode('member','yc'),3);
	}
	return $book;
}

function author_require_chapter($uid,$bookId,$xid,$forUpdate=false){
	global $dsql;
	$xid=author_object_id($xid);
	$chapter=null;
	if($xid){
        $sql="select a.xid,a.xtitle,a.content,a.author_say,a.status,
            (select max(q.update_time) from ay_member_add_update q where q.xid=a.xid) as scheduled_at
            from ay_article a inner join ay_content c on c.id=a.id where a.xid=$xid and a.id=$bookId and c.uid=$uid limit 1".($forUpdate?' for update':'');
		$chapter=$dsql->query($sql)->fetch_assoc();
	}
	if(!$chapter){
		if($forUpdate){
			$dsql->query('ROLLBACK');
		}
		http_response_code(404);
		error('章节不存在或无权访问！',author_book_url('yc_chapter',$bookId),3);
	}
	return $chapter;
}

function author_draft_picker_ready(){
    global $dsql;
    static $ready;
    if($ready!==true){
        $ready=PHP_INT_SIZE>=8 && (bool)$dsql->query("select 1 from information_schema.COLUMNS where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_draft' and COLUMN_NAME='picker_muted' and exists (select 1 from information_schema.TABLES where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft')")->fetch_assoc();
    }
    return $ready;
}

function author_draft_revision_ready(){
    global $dsql;
    static $ready;
    if($ready!==true){
        $ready=(bool)$dsql->query("select 1 from information_schema.COLUMNS where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' and COLUMN_NAME='revision'")->fetch_assoc();
    }
    return $ready;
}

function author_draft_legacy_revision_ready(){
    global $dsql;
    static $ready;
    if($ready!==true){
        $ready=(bool)$dsql->query("select 1 from information_schema.COLUMNS where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_draft' and COLUMN_NAME='revision'")->fetch_assoc();
    }
    return $ready;
}

function author_draft_body_format_ready(){
    global $dsql;
    static $ready;
    if($ready!==true){
        $ready=(bool)$dsql->query("select 1 from information_schema.COLUMNS where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' and COLUMN_NAME='body_format'")->fetch_assoc();
    }
    return $ready;
}

function author_draft_table($draftId){
    if($draftId<4294967296) return 'ay_author_draft';
    return author_draft_picker_ready()?'ay_author_chapter_draft':null;
}

function author_draft_create_key_valid($key){
    return is_string($key) && preg_match('/\A[0-9a-f]{32}\z/D',$key);
}

function author_draft_save($uid,$bookId,$xid,$title,$content,$authorSay='',$draftId=0,$createKey='',$expectedRevision=null){
    global $dsql;
    $uid=author_object_id($uid);
    $bookId=author_object_id($bookId);
    $xid=author_object_id($xid);
    if(($draftId && !author_object_id($draftId)) || !$uid || !$bookId || trim($title)==='' || trim($content)==='') return false;
    $draftId=author_object_id($draftId);
    $now=get_datetime();
    $cleanTitle=mb_substr(trim(strip_tags($title)),0,255,'UTF-8');
    $cleanSay=mb_substr(trim(strip_tags($authorSay)),0,500,'UTF-8');
    $sqlTitle=author_sql_text($cleanTitle);
    $sqlContent=author_sql_text($content);
    $sqlSay=author_sql_text($cleanSay);
    if($draftId){
        $table=author_draft_table($draftId);
        if(!$table || ($table==='ay_author_chapter_draft' && $xid)) return false;
        $scope="id=$draftId and uid=$uid and book_id=$bookId";
        if($table==='ay_author_draft') $scope.=" and xid=$xid";
        $revisionReady=$table==='ay_author_chapter_draft'?author_draft_revision_ready():author_draft_legacy_revision_ready();
        $bodyFormatReady=$table==='ay_author_chapter_draft' && author_draft_body_format_ready();
        if($revisionReady && $expectedRevision===null) return false;
        $optimistic=$revisionReady && $expectedRevision!==null;
        if($optimistic) $scope.=' and revision='.(int)$expectedRevision;
        $revisionSet=$revisionReady?',revision=revision+1':'';
        $bodyFormatSet=$bodyFormatReady?',body_format=0':'';
        $changed=$dsql->amd("update $table set title=$sqlTitle,content=$sqlContent,author_say=$sqlSay,updated_at='$now'$revisionSet$bodyFormatSet where $scope");
        if($optimistic && !$changed) return false;
        // 同一秒内重复保存相同内容时，受影响行数也可能为零。
        return $changed || $dsql->query("select id from $table where $scope")->fetch_assoc() ? $draftId : false;
    }
    if($createKey!==''){
        if($xid || !author_draft_create_key_valid($createKey) || !author_draft_picker_ready()) return false;
        $revisionReady=author_draft_revision_ready();
        if($revisionReady && $expectedRevision===null) return false;
        $sqlKey=author_sql_text($createKey);
        $bodyFormatReady=author_draft_body_format_ready();
        $revisionField=$revisionReady?'revision':'0 as revision';
        $formatField=$bodyFormatReady?'body_format':'0 as body_format';
        $row=$dsql->query("select id,title,content,author_say,picker_muted,$revisionField,$formatField from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$sqlKey limit 1")->fetch_assoc();
        if($row){
            $actualRevision=(int)($row['revision'] ?? 0);
            if($expectedRevision===0 && $actualRevision===1 && (int)($row['body_format'] ?? 0)===0
                && (string)$row['title']===$cleanTitle && (string)$row['content']===$content
                && (string)$row['author_say']===$cleanSay && (int)$row['picker_muted']===0){
                return (int)$row['id'];
            }
            if(!$revisionReady || $expectedRevision!==$actualRevision) return false;
            $bodyFormatSet=$bodyFormatReady?',body_format=0':'';
            $changed=$dsql->amd("update ay_author_chapter_draft set title=$sqlTitle,content=$sqlContent,author_say=$sqlSay,
                updated_at='$now',revision=revision+1$bodyFormatSet where uid=$uid and book_id=$bookId and create_key=$sqlKey and revision=$actualRevision limit 1");
            return $changed?(int)$row['id']:false;
        }
        if($revisionReady && $expectedRevision!==0) return false;
        $bodyFormatColumn=$bodyFormatReady?',body_format':'';
        $bodyFormatValue=$bodyFormatReady?',0':'';
        $dsql->amd("insert into ay_author_chapter_draft (uid,book_id,create_key,title,content,author_say,updated_at,created_at$bodyFormatColumn)
            values ($uid,$bookId,$sqlKey,$sqlTitle,$sqlContent,$sqlSay,'$now','$now'$bodyFormatValue)");
        return (int)$dsql->insertId();
    }else{
        $dsql->amd("insert into ay_author_draft (uid,book_id,xid,title,content,author_say,updated_at,created_at) values ($uid,$bookId,$xid,$sqlTitle,$sqlContent,$sqlSay,'$now','$now') on duplicate key update id=LAST_INSERT_ID(id),title=values(title),content=values(content),author_say=values(author_say),updated_at=values(updated_at)");
    }
    return (int)$dsql->insertId();
}

function author_draft_rows($uid){
    global $dsql;
    $uid=author_object_id($uid);
    if(!$uid) return array();
    $fields='d.id,d.book_id,d.title,d.content,d.updated_at,c.title as book_title';
    $ready=author_draft_picker_ready();
    $muted=$ready?'d.picker_muted':'0 as picker_muted';
    $legacyRevision=author_draft_legacy_revision_ready()?'d.revision':'1 as revision';
    $sql="select $fields,$muted,d.xid,$legacyRevision,0 as body_format from ay_author_draft d left join ay_content c on c.id=d.book_id and c.uid=d.uid where d.uid=$uid";
    if($ready){
        $bodyFormat=author_draft_body_format_ready()?'d.body_format':'0 as body_format';
        $revision=author_draft_revision_ready()?'d.revision':'1 as revision';
        $sql.=" union all select $fields,d.picker_muted,0 as xid,$revision,$bodyFormat from ay_author_chapter_draft d left join ay_content c on c.id=d.book_id and c.uid=d.uid where d.uid=$uid";
    }
    return $dsql->all($sql.' order by updated_at desc,id desc',1);
}

function author_draft_picker_rows($uid,$bookId){
    global $dsql;
    $uid=author_object_id($uid);
    $bookId=author_object_id($bookId);
    if(!$uid || !$bookId || !author_draft_picker_ready()) return array();
    $fields='id,title,left(content,4096) as content,updated_at';
    $bodyFormat=author_draft_body_format_ready()?'d.body_format':'0 as body_format';
    $scope="uid=$uid and book_id=$bookId and picker_muted=0";
    return $dsql->all("select $fields,0 as body_format from ay_author_draft where $scope and xid=0 union all select $fields,$bodyFormat from ay_author_chapter_draft d where $scope order by updated_at desc,id desc",1);
}

function author_draft_plain_text($content,$bodyFormat=0){
    return (int)$bodyFormat===1?(string)$content:author_chapter_editor_text(author_chapter_editor_html($content));
}

function author_draft_editor_content($content,$bodyFormat=0){
    if((int)$bodyFormat!==1) return (string)$content;
    $text=str_replace(array("\r\n","\r"),"\n",(string)$content);
    // 移动端只改标题时会原样保存 HTML，不能同时保留 <br> 和换行符。
    return str_replace("\n",'<br>',htmlspecialchars($text,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'));
}

function author_draft_words($content,$bodyFormat=0){
    $text=author_draft_plain_text($content,$bodyFormat);
    $text=preg_replace('/[\\s\\x{00a0}　]+/u','',$text);
    return mb_strlen($text,'UTF-8');
}

function author_draft_preview($content,$bodyFormat=0){
    $text=trim(preg_replace('/\s+/u',' ',author_draft_plain_text($content,$bodyFormat)));
    return mb_substr($text,0,150,'UTF-8').(mb_strlen($text,'UTF-8')>150?'…':'');
}

function author_draft_find($uid,$draftId){
    global $dsql;
    $uid=author_object_id($uid); $draftId=author_object_id($draftId);
    $table=$draftId?author_draft_table($draftId):null;
    if(!$uid || !$table) return null;
    $fields=$table==='ay_author_chapter_draft'?'*,0 as xid':'*';
    // 保存后立即回填版本，避免从库延迟让下一次自动保存误报冲突。
    return $dsql->query("select $fields from $table where uid=$uid and id=$draftId limit 1")->fetch_assoc();
}

function author_draft_audit_summary($draft){
    if(!is_array($draft) || !$draft) return null;
    $content=(string)($draft['content'] ?? '');
    return array(
        'id'=>(int)($draft['id'] ?? 0),'book_id'=>(int)($draft['book_id'] ?? 0),
        'xid'=>(int)($draft['xid'] ?? 0),'title'=>(string)($draft['title'] ?? ''),
        'revision'=>(int)($draft['revision'] ?? 0),'content_bytes'=>strlen($content),
        'content_sha256'=>hash('sha256',$content)
    );
}

function author_draft_set_muted($uid,$bookId,$draftId,$muted){
    global $dsql;
    $uid=author_object_id($uid); $bookId=author_object_id($bookId); $draftId=author_object_id($draftId);
    if(!$uid || !$bookId || !$draftId || !author_draft_picker_ready()) return false;
    $table=author_draft_table($draftId);
    $scope="id=$draftId and uid=$uid and book_id=$bookId";
    if($table==='ay_author_draft') $scope.=' and xid=0';
    $muted=$muted?1:0;
    $revisionReady=$table==='ay_author_chapter_draft'?author_draft_revision_ready():author_draft_legacy_revision_ready();
    $revisionSet=$revisionReady?',revision=revision+1':'';
    $changed=$dsql->amd("update $table set picker_muted=$muted$revisionSet where $scope");
    return $changed || $dsql->query("select id from $table where $scope")->fetch_assoc();
}

function author_draft_delete($uid,$draftId){
    global $dsql;
    $uid=author_object_id($uid); $draftId=author_object_id($draftId);
    $table=$draftId?author_draft_table($draftId):null;
    if(!$uid || !$table) return false;
    $before=null;
    try{
        $before=author_draft_find($uid,$draftId);
    }catch(Throwable $exception){
        error_log('作者草稿删除前审计快照读取失败：'.$exception->getMessage());
    }
    $deleted=$dsql->amd("delete from $table where uid=$uid and id=$draftId limit 1");
    if($deleted && $before){
        sh_author_audit_append(array(
            'action'=>'author.draft.delete','object_type'=>'draft','object_id'=>(string)$before['id'],
            'object_label'=>(string)$before['title'],'book_id'=>(string)$before['book_id'],
            'description'=>'作者删除写作草稿。','before'=>author_draft_audit_summary($before),'after'=>null
        ));
    }
    return $deleted;
}

function author_draft_submitted_snapshot($uid,$bookId,$draftId,$createKey=''){
    global $dsql;
    $uid=author_object_id($uid); $bookId=author_object_id($bookId); $draftId=author_object_id($draftId);
    if(!$uid || !$bookId) return null;
    try{
        if($draftId) return author_draft_find($uid,$draftId);
        if(!author_draft_create_key_valid($createKey) || !author_draft_picker_ready()) return null;
        $sqlKey=author_sql_text($createKey);
        return $dsql->one("select id,book_id,0 as xid,title,content,author_say,revision,picker_muted from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$sqlKey limit 1",1);
    }catch(Throwable $exception){
        error_log('作者草稿提交前审计快照读取失败：'.$exception->getMessage());
        return null;
    }
}

function author_draft_delete_for_chapter($uid,$bookId,$xid){
    global $dsql;
    $uid=author_object_id($uid); $bookId=author_object_id($bookId); $xid=author_object_id($xid);
    if(!$uid || !$bookId) return false;
    return $dsql->amd("delete from ay_author_draft where uid=$uid and book_id=$bookId and xid=".($xid?$xid:0));
}

function author_draft_delete_submitted($uid,$bookId,$draftId,$createKey='',$expectedRevision=null){
    global $dsql;
    $uid=author_object_id($uid); $bookId=author_object_id($bookId); $draftId=author_object_id($draftId);
    if(!$uid || !$bookId) return false;
    if(!$draftId){
        if(!author_draft_create_key_valid($createKey) || !author_draft_picker_ready()) return false;
        $sqlKey=author_sql_text($createKey);
        if($expectedRevision!==null){
            if((int)$expectedRevision===0) return true;
            $deleted=$dsql->amd("delete from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$sqlKey and revision=".(int)$expectedRevision." limit 1");
            if($deleted) return true;
            $legacyKey="md5(concat('legacy-author-draft:',$uid,':',book_id,':',id))";
            return $dsql->amd("delete from ay_author_draft where uid=$uid and book_id=$bookId and xid=0 and revision=".(int)$expectedRevision." and $legacyKey=$sqlKey limit 1");
        }
        return $dsql->amd("delete from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$sqlKey limit 1");
    }
    $table=author_draft_table($draftId);
    if(!$table) return false;
    $scope=$table==='ay_author_draft'?' and xid=0':'';
    return $dsql->amd("delete from $table where uid=$uid and book_id=$bookId and id=$draftId$scope limit 1");
}

// 用 MySQL 十六进制字面量保留编辑器提交的原始文本。
function author_sql_text($value){
	return "CONVERT(X'".bin2hex((string)$value)."' USING utf8mb4)";
}

function author_post_text($name){
	$value=$_POST[$name] ?? '';
	return is_string($value)?$value:'';
}

function author_novel_description(string $submitted, ?string $previous = null): string
{
    // Old tabs without the format field still submit CKEditor HTML.
    $plain = author_post_text('ycdescription_format') === 'text'
        ? trim(str_replace(["\r\n", "\r"], "\n", $submitted))
        : sh_book_description_text($submitted, true);
    if ($plain === '' || !mb_check_encoding($plain, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $plain)) {
        global $dsql;
        $dsql->query('ROLLBACK');
        sh_site_notice_error('小说简介不能为空或包含无效字符。', -1, 3);
    }
    return $previous !== null && sh_book_description_text($previous, true) === $plain
        ? $previous : sh_book_description_store($plain);
}

// 编辑时兼容历史 HTML 和按行保存的章节正文。
function author_chapter_editor_html($content){
	$html=str_replace(array("\r\n","\r"),"\n",(string)$content);
	$html=preg_replace('~<br\s*/\s*>[ \t]*\n~i','<br>',$html);
	$html=preg_replace('~<br\s*/?\s*>|&lt;br\s*/?\s*&gt;~i','<br>',$html);
	$block='</?(?:p|div|li|blockquote|h[1-6])\b[^<>]*>';
	$html=preg_replace('~('.$block.')[ \t]*\n[ \t\n]*~i','$1',$html);
	$html=preg_replace('~(?<![ \t\n])[ \t]*\n[ \t\n]*(?='.$block.')~i','',$html);
	$html=preg_replace('~&(?:amp;)?(?:nbsp|#0*160|#x0*a0)(?:;|(?![a-z0-9]))~i','&nbsp;',$html);
	// 收起旧编辑器叠加的长串换行标记，不压缩纯文本的实际换行。
	return preg_replace('~(?:<br>){4,}~','<br><br>',$html);
}

// 普通文本框使用真实换行，不直接显示 HTML 排版标记。
function author_chapter_editor_text($html){
	$text=preg_replace('~<br>|</(?:p|div|li|blockquote|h[1-6])\s*>~i',"\n",$html);
	// 只去掉 HTML 标签，保留正文里的比较符号和普通尖括号。
	$text=preg_replace('~<!--[\s\S]*?-->|</?[a-z][a-z0-9:-]*(?=\s|/?>)(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>~i','',$text);
	$text=html_entity_decode($text,ENT_QUOTES | ENT_HTML5,'UTF-8');
	return str_replace("\xc2\xa0",' ',$text);
}

function author_chapter_length($content){
	// 纯文本的换行和空白会在下面统一去掉，无需走旧编辑器的 HTML 解析。
	$text=(string)$content;
	if(strpos($text,'<')!==false || strpos($text,'&')!==false){
		$text=author_chapter_editor_text(author_chapter_editor_html($text));
	}
	$text=preg_replace('/[\\s\\x{00a0}　]+/u','',$text);
	return mb_strlen($text,'UTF-8');
}

// 只读取本地正文或旧缓存，不在作者页触发采集，也不把缓存路径算作正文。
function author_stored_chapter_length($content){
	global $CHAPTER_HTMLTXT;
	$content=(string)$content;
	$reference=trim($content);
	if(preg_match('~\A(?:https?:)?//\S+\z~i',$reference)) return null;
	$path=null;
	if(preg_match('~\A[0-9]{4}(?:/[0-9]{1,2}){1,3}/[a-f0-9]{32}\z~i',$reference)){
		$path='/dynamic/htmltxt/'.$reference.'.txt';
	}else if(preg_match('/\A\{697\}([0-9]+),([0-9]+)\z/',$reference,$ids)){
		$path='/files/article/txt/'.intdiv((int)$ids[1],1000).'/'.$ids[1].'/'.$ids[2].'.txt';
	}
	if($path!==null){
		$root=$CHAPTER_HTMLTXT ?? (defined('ROOT_PATH')?ROOT_PATH:dirname(__DIR__,3));
		$file=rtrim($root,'/').$path;
		if(!is_file($file)) return null;
		$content=@file_get_contents($file);
		if($content===false) return null;
		if(!mb_check_encoding($content,'UTF-8')){
			$encoding=mb_detect_encoding($content,array('GB18030','GBK','GB2312'),true);
			if(!$encoding) return null;
			$content=mb_convert_encoding($content,'UTF-8',$encoding);
		}
	}
	return author_chapter_length($content);
}

// 调用方已持有作品行锁；不能重算的旧作品仅应用可确认的增量。
function author_locked_book_word_count($uid,$bookId,$fallback){
	global $dsql;
	$rows=$dsql->query("select a.content from ay_article a inner join ay_content c on c.id=a.id where a.id=$bookId and c.uid=$uid and a.status in(0,1,2,3)");
	$total=0;
	while($row=$rows->fetch_assoc()){
		$length=author_stored_chapter_length($row['content']);
		if($length===null){
			$total=$fallback;
			break;
		}
		$total+=$length;
	}
	$rows->free();
	return max(0,$total);
}

// 作者端工作台图标（内联 SVG，避免额外图片与 CDN 依赖）
function aw_icon($name=''){
	$icons=array(
		'home'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5"/><path d="M5.5 9.5V21h13V9.5"/><path d="M9.5 21v-6h5v6"/></svg>',
		'book'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4.5h6a2 2 0 0 1 2 2V21a3 3 0 0 0-3-3H4z"/><path d="M20 4.5h-6a2 2 0 0 0-2 2V21a3 3 0 0 1 3-3h5z"/></svg>',
		'plus'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
		'chart'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7"/><path d="M2 20h20"/></svg>',
		'wallet'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 9h18"/><circle cx="17" cy="14" r="1.2"/></svg>',
		'user'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>',
		'clock'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
		'heart'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 5.6a5.4 5.4 0 0 0-7.6 0L12 6.8l-1.2-1.2a5.4 5.4 0 0 0-7.6 7.6L12 21l8.8-7.8a5.4 5.4 0 0 0 0-7.6z"/></svg>',
		'star'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z"/></svg>',
		'thumbup'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10v11H4V10z"/><path d="M7 11l4-7a2 2 0 0 1 2 2v4h5a2 2 0 0 1 2 2.3l-1.2 6A2 2 0 0 1 16.8 20H7"/></svg>',
		'thumbdown'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 14V3h3v11z"/><path d="M17 13l-4 7a2 2 0 0 1-2-2v-4H6a2 2 0 0 1-2-2.3l1.2-6A2 2 0 0 1 7.2 4H17"/></svg>',
		'comment'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a8 8 0 0 1-8 8H7l-4 2 1.2-4.4A8 8 0 1 1 21 12z"/></svg>',
		'bell'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 1 0-12 0c0 6-2 7-2 7h16s-2-1-2-7"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>',
		'logout'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>',
		'edit'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>',
		'trash'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M6 6l1 15h10l1-15"/><path d="M10 11v6M14 11v6"/></svg>',
		'lock'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>',
		'arrow'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
		'check'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 12 5 5L20 6"/></svg>',
		'calendar'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/></svg>',
		'coin'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9 9h6M9 12h6M12 9v7"/></svg>',
		'spark'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M18.4 5.6l-2.8 2.8M8.4 15.6l-2.8 2.8"/></svg>',
		'menu'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>',
		'warning'=>'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.5 20h19z"/><path d="M12 9v5M12 17.5v.2"/></svg>'
	);
	return isset($icons[$name])?$icons[$name]:'';
}

// 作者端顶栏
function author_topbar($mode='author'){
	global $dsql,$pcbase;
	$isMember=$mode=='member';
	$uid=session('pboot_ucode');
	$nickname='';
	$headpic='';
	$sign=0;
	$gname='';
	if($uid){
		$x=$dsql->one("select username,nickname,headpic,sign,gid from ay_member where ucode=$uid limit 1",1);
		$nickname=$x['nickname']?:$x['username'];
		$nickname=htmlspecialchars($nickname,ENT_QUOTES,'UTF-8');
		$headpic=$x['headpic'];
		$sign=$x['sign'];
		if($isMember && $x['gid']){
			$g=$dsql->one("select gname from ay_member_group where gcode=".(int)$x['gid']." limit 1",1);
			$gname=htmlspecialchars($g['gname'],ENT_QUOTES,'UTF-8');
		}
	}
	$headpic=ico($headpic);
	$signname='读者';
	if($sign==1){
		$signname='待审作者';
	}else if($sign==2){
		$signname='普通作者';
	}else if($sign==3){
		$signname='签约作者';
	}else if($sign==4){
		$signname='签约审核中';
	}
	$base=$pcbase ? $pcbase : '/';
	$brand=$isMember?'个人中心':'作家专区';
	$chipRole=$isMember?($gname?:'书友'):$signname;
	$xxx='<header class="aw-topbar"><div class="aw-topbar__inner">';
	$xxx.='<a class="aw-brand" href="'.$base.'" title="返回书城首页">';
	$xxx.='<span class="aw-brand__mark">山</span>';
	$xxx.='<span class="aw-brand__text"><strong>'.$brand.'</strong><em>山海书盟</em></span></a>';
	$xxx.='<nav class="aw-topnav" aria-label="站点导航">';
	$xxx.='<a href="'.$base.'">首页</a>';
	if($isMember){
		$xxx.='<a href="'.pbcode('member','ucenter').'">作者中心</a>';
		$xxx.='<a href="'.pbcode('member','contracts').'">我的合同</a>';
		$xxx.='<a href="'.$base.'jieshao.html">作家福利</a>';
		$xxx.='<a href="'.$base.'connect.html">联系编辑</a>';
	}else{
		$xxx.='<a href="'.$base.'jieshao.html">作家福利</a>';
		$xxx.='<a href="'.pbcode('member','yc').'">作品管理</a>';
		$xxx.='<a href="'.pbcode('member','sign').'">作品签约</a>';
		$xxx.='<a href="'.$base.'connect.html">联系编辑</a>';
	}
	$xxx.='</nav>';
	$xxx.='<div class="aw-topbar__right">';
	if($uid){
		if($isMember){
			$xxx.='<a class="aw-topbar__cta" href="'.pbcode('member','money').'">'.aw_icon('wallet').'充值中心</a>';
		}else{
			$xxx.='<a class="aw-topbar__cta" href="'.pbcode('member','yc_add').'">'.aw_icon('plus').'发布作品</a>';
			require_once __DIR__.'/author-inbox.fun.php';
			$xxx.='<a class="aw-inbox-shortcut" href="'.pbcode('member','tg').'" aria-label="通知中心">'.aw_icon('bell').sh_inbox_badge($dsql,(int)$uid).'</a>';
		}
		$xxx.='<a class="aw-userchip" href="'.pbcode('member',$isMember?'index':'ucenter').'" title="'.($isMember?'个人中心':'作者中心').'">';
		$xxx.='<img crs="'.$headpic.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;" alt="'.$nickname.'">';
		$xxx.='<span><strong>'.$nickname.'</strong><em>'.$chipRole.'</em></span></a>';
		$xxx.='<a class="aw-btn aw-btn--sm aw-btn--ghost" href="'.pbcode('member','logout').'" onclick="return tipx();" title="安全退出">退出</a>';
	}else{
		$xxx.='<div class="aw-topbar__login"><a href="'.pbcode('member','login').'">登录</a><a href="'.pbcode('member','register').'">注册</a></div>';
	}
	$xxx.='<button class="aw-menu-toggle" id="awMenuToggle" type="button" aria-label="展开侧栏" aria-expanded="false">'.aw_icon('menu').'</button>';
	$xxx.='</div></div></header>';
	return $xxx;
}

// 个人中心首页数据：昵称、头像、会员等级、金币与积分
function member_home_data(){
	global $dsql;
	$data=array(
		'nickname'=>'游客',
		'headpic'=>ico(),
		'gname'=>'',
		'jinbi'=>0,
		'score'=>0
	);
	$uid=session('pboot_ucode');
	if(!$uid){
		return $data;
	}
	$m=$dsql->one("select username,nickname,headpic,gid,jinbi,score from ay_member where ucode=$uid limit 1",1);
	if(!$m){
		return $data;
	}
	$data['nickname']=htmlspecialchars($m['nickname']?:$m['username'],ENT_QUOTES,'UTF-8');
	$data['headpic']=ico($m['headpic']);
	$data['jinbi']=intval($m['jinbi']);
	$data['score']=intval($m['score']);
	if($m['gid']){
		$g=$dsql->one("select gname from ay_member_group where gcode=".(int)$m['gid']." limit 1",1);
		if($g){
			$data['gname']=htmlspecialchars($g['gname'],ENT_QUOTES,'UTF-8');
		}
	}
	return $data;
}

// 按章节主键小批量读取当前正文。writing_words 只记录首次提交，改稿后可能不同。
function author_add_chapter_words(int $uid, array $chapterIds, array &$totals): void {
	global $dsql;
	$ids=implode(',',array_map('intval',array_keys($chapterIds)));
	$rows=$dsql->query("select a.id,a.xid,a.content from ay_article a inner join ay_content c on c.id=a.id
		where a.xid in ($ids) and a.status in(0,1,2,3) and c.uid=$uid and c.gtype=4 and c.status in(0,1,2)");
	try{
		while($row=$rows->fetch_assoc()){
			$id=(int)$row['id'];
			if($chapterIds[(int)$row['xid']]!==$id || !$totals[$id]['countable'] || $row['content']===null) continue;
			$length=author_stored_chapter_length($row['content']);
			if($length===null){
				$totals[$id]['countable']=false;
				$totals[$id]['words']=$totals[$id]['stored'];
			}else{
				$totals[$id]['words']+=$length;
			}
		}
	}finally{
		$rows->free();
	}
}

function author_book_word_totals($uid){
	static $cache=array();
	global $dsql;
	$uid=author_object_id($uid);
	if(!$uid) return array();
	if(isset($cache[$uid])) return $cache[$uid];
	$rows=$dsql->query("select id,subscode from ay_content where uid=$uid and gtype=4 and status in(0,1,2)");
	$totals=array();
	while($row=$rows->fetch_assoc()){
		$totals[(int)$row['id']]=array('words'=>0,'stored'=>(int)$row['subscode'],'countable'=>true);
	}
	$rows->free();
	// 先用旧库的 (status,id,xid) 覆盖索引找章节，避免每本书都扫描整个章节表。
	foreach(array_chunk(array_keys($totals),100) as $books){
		$ids=implode(',',$books);
		$chapters=$dsql->query("select id,xid from ay_article where status in(0,1,2,3) and id in ($ids)");
		$batch=array();
		try{
			while($chapter=$chapters->fetch_assoc()){
				$id=(int)$chapter['id'];
				if(!$totals[$id]['countable']) continue;
				$batch[(int)$chapter['xid']]=$id;
				if(count($batch)===32){
					author_add_chapter_words($uid,$batch,$totals);
					$batch=array();
				}
			}
		}finally{
			$chapters->free();
		}
		if($batch) author_add_chapter_words($uid,$batch,$totals);
	}
	$cache[$uid]=$totals;
	return $totals;
}

require_once dirname(__DIR__, 2).'/author-points.fun.php';

// 历史库未完成稿费归属迁移时，只停用相关展示，不按当前作品归属临时估算。
function author_fee_points_available(): bool
{
    return author_fee_points_schema_available();
}

// 作者端首页数据：创作天数、累计字数、作品粉丝等
function author_home_data(){
	global $dsql;
	$data=array(
		'nickname'=>'游客',
		'headpic'=>ico(),
		'sign'=>0,
		'sign_label'=>'读者',
		'sign_class'=>'is-plain',
		'gname'=>'',
		'days'=>0,
		'words'=>0,
		'fans'=>0,
		'works'=>0,
		'jinbi'=>0,
		'author_points'=>null,
		'author_title'=>'',
		'author_honor'=>'',
		'author_bio'=>'',
		'idcard'=>''
	);
	$uid=session('pboot_ucode');
	if(!$uid){
		return $data;
	}
	$m=$dsql->one("select username,nickname,headpic,sign,gid,register_time,jinbi,author_title,author_honor,author_bio,idcard from ay_member where ucode=$uid limit 1",1);
	if(!$m){
		return $data;
	}
	$data['nickname']=htmlspecialchars($m['nickname']?:$m['username'],ENT_QUOTES,'UTF-8');
	$data['headpic']=ico($m['headpic']);
	$data['sign']=(int)$m['sign'];
	$data['jinbi']=(int)$m['jinbi'];
	if (author_fee_points_available()) {
		$feePoints=author_fee_points_data($uid);
		$data['author_points']=$feePoints['total'];
	}
	$data['author_title']=htmlspecialchars($m['author_title'],ENT_QUOTES,'UTF-8');
	$data['author_honor']=htmlspecialchars($m['author_honor'],ENT_QUOTES,'UTF-8');
	$data['author_bio']=htmlspecialchars($m['author_bio'],ENT_QUOTES,'UTF-8');
	$data['idcard']=htmlspecialchars($m['idcard'],ENT_QUOTES,'UTF-8');
	if($m['gid']){
		$g=$dsql->one("select gname from ay_member_group where gcode=".(int)$m['gid']." limit 1",1);
		if($g){
			$data['gname']=htmlspecialchars($g['gname'],ENT_QUOTES,'UTF-8');
		}
	}
	if($data['sign']==1){
		$data['sign_label']='待审作者';
		$data['sign_class']='is-pending';
	}else if($data['sign']==2){
		$data['sign_label']='普通作者';
		$data['sign_class']='is-plain';
	}else if($data['sign']==3){
		$data['sign_label']='签约作者';
		$data['sign_class']='is-ok';
	}else if($data['sign']==4){
		$data['sign_label']='签约审核中';
		$data['sign_class']='is-pending';
	}
	$x=$dsql->one("select count(*) c,sum(case when coalesce(gtype,0)<>4 then cast(subscode as unsigned) else 0 end) w,sum(score) f,min(create_time) first_time from ay_content where uid=$uid and status in(0,1,2)",1);
	$data['works']=intval($x['c']);
	$bookWordTotals=author_book_word_totals($uid);
	$wordTotal=0;
	foreach($bookWordTotals as $bookWordTotal){
		$wordTotal+=$bookWordTotal['words'];
	}
	$data['words']=$wordTotal+intval($x['w']);
	$data['fans']=intval($x['f']);
	$first=$x['first_time'];
	if(!$first || strpos($first,'0000')===0){
		$first=$m['register_time'];
	}
	$ts=strtotime($first);
	$data['days']=$ts?max(1,floor((time()-$ts)/86400)+1):0;
	return $data;
}

// 作者等级：0级未签约，1级签约作者，2-5级按积分自动升级
function author_level_data($score=0,$sign=0,$title='',$honor=''){
	$score=intval($score);
	$sign=intval($sign);
	$levels=array(
		1=>array('name'=>'Lv1 签约作者','min'=>0,'next'=>5000),
		2=>array('name'=>'Lv2 作家','min'=>5000,'next'=>10000),
		3=>array('name'=>'Lv3 作家','min'=>10000,'next'=>30000),
		4=>array('name'=>'Lv4 作家','min'=>30000,'next'=>50000),
		5=>array('name'=>'Lv5 作家','min'=>50000,'next'=>0)
	);
	if($sign!=3){
		$level=0;
		$label='Lv0 未签约';
		$min=0;
		$next=5000;
		$progress=0;
		$need=5000;
	}else{
		$level=author_fee_level($score,$sign);
		$label=$levels[$level]['name'];
		$min=$levels[$level]['min'];
		$next=$levels[$level]['next'];
		if($next){
			$progress=min(100,max(0,round(($score-$min)/($next-$min)*100)));
			$need=max(0,$next-$score);
		}else{
			$progress=100;
			$need=0;
		}
	}
	$honors=array();
	if($honor){
		foreach(explode(',',$honor) as $h){
			$h=trim($h);
			if($h){
				$honors[]=htmlspecialchars($h,ENT_QUOTES,'UTF-8');
			}
		}
	}
	return array(
		'level'=>$level,
		'label'=>$label,
		'score'=>$score,
		'next'=>$next,
		'need'=>$need,
		'progress'=>$progress,
		'title'=>htmlspecialchars($title,ENT_QUOTES,'UTF-8'),
		'honors'=>$honors,
		'levels'=>$levels
	);
}

// 稿费汇总数据与展示
function author_gf_data($uid=0,$bookId=0){
	global $dsql;
	$uid=intval($uid);
	$bookId=intval($bookId);
	$data=array(
		'rows'=>array(),
		'total'=>0,
		'settled'=>0,
		'this_month'=>0,
		'last_month'=>0,
		'auto_this_month'=>0,
		'auto_last_month'=>0,
		'tips'=>array(),
		'available'=>false,
		'unavailable_reason'=>'稿费归属升级未完成，稿费数据暂不可用。'
	);
	if(!$uid){
		return $data;
	}
	if (!author_fee_points_schema_available()) {
		return $data;
	}
	$data['available']=true;
	require_once dirname(__DIR__, 2).'/gf/tips.php';
	$data['tips']=gf_tips_author_data($dsql,$uid,$bookId);
	$where="g.author_uid=$uid";
	if($bookId){
		$where.=" and g.id=$bookId";
	}
	$dd=$dsql->all("select g.*,c.title from ay_gf g left join ay_content c on g.id=c.id where $where order by g.idx desc",1);
	$curYm=date('Y-n');
	$lastYm=date('Y-n',strtotime('first day of last month'));
	
	// 读取本站订阅自动统计（本月和上月）；单本页只统计该作品
	$curPeriod=date('Y-m');
	$lastPeriod=date('Y-m',strtotime('first day of last month'));
	$autoWhere="author_uid=$uid";
	if($bookId){
		$autoWhere.=" and book_id=$bookId";
	}
	$autoStats = author_fee_monthly_schema_available()
		? $dsql->all("select period,SUM(dy_fen) dy_fen_sum from ay_gf_monthly_stat where $autoWhere and period IN ('$curPeriod','$lastPeriod') group by period",1)
		: array();
	foreach($autoStats as $stat){
		$autoAmount=floatval($stat['dy_fen_sum'])/100;
		if($stat['period']==$curPeriod){
			$data['auto_this_month']=$autoAmount;
		}else if($stat['period']==$lastPeriod){
			$data['auto_last_month']=$autoAmount;
		}
	}
	foreach($dd as $xx){
		$yf=$xx['yf'];
		$jeNum=floatval(str_replace(',','',$xx['je']));
		$dyNum=floatval(str_replace(',','',$xx['dy']));
		$qdNum=floatval(str_replace(',','',$xx['qd']));
		$ptNum=floatval(str_replace(',','',$xx['pt']));
		$partTotal=$dyNum+$qdNum+$ptNum;
		$ym='';
		if(preg_match('/(\d{4})年(\d{1,2})月/',$yf,$m)){
			$ym=$m[1].'-'.intval($m[2]);
		}else if(preg_match('/(\d{4})-(\d{1,2})/',$yf,$m)){
			$ym=$m[1].'-'.intval($m[2]);
		}
		$isPending=($ym==$curYm);
		$isSettled=($ym && $ym!=$curYm);
		$row=array(
			'yf'=>$yf,
			'book'=>htmlspecialchars($xx['title'] ?? ('已删除作品 #'.(int)$xx['id']),ENT_QUOTES,'UTF-8'),
			'je'=>$xx['je'],
			'dy'=>$xx['dy'],
			'qd'=>$xx['qd'],
			'pt'=>$xx['pt'],
			'update_time'=>$xx['update_time'],
			'pending'=>$isPending,
			'settled'=>$isSettled,
			'dy_pct'=>$partTotal>0?round($dyNum/$partTotal*100,1):0,
			'qd_pct'=>$partTotal>0?round($qdNum/$partTotal*100,1):0,
			'pt_pct'=>$partTotal>0?round($ptNum/$partTotal*100,1):0,
			'data_total'=>$partTotal>0?100:0
		);
		$data['rows'][]=$row;
		$data['total']+=$jeNum;
		if($isSettled){
			$data['settled']+=$jeNum;
		}
		if($ym==$curYm){
			$data['this_month']+=$jeNum;
		}
		if($ym==$lastYm){
			$data['last_month']+=$jeNum;
		}
	}
	return $data;
}

function author_gf_summary_html($data){
	if (array_key_exists('available',$data) && empty($data['available'])) {
		$message=htmlspecialchars($data['unavailable_reason'] ?? '稿费数据暂不可用。',ENT_QUOTES,'UTF-8');
		return '<section class="aw-card aw-section" role="status"><div class="aw-card__head"><h2 class="aw-card__title">稿费数据</h2></div><p class="aw-help">'.$message.'</p></section>';
	}
	$xxx='<div class="aw-gf-summary aw-section">';
	$xxx.='<div class="aw-gf-summary__item"><span>总稿费</span><strong>¥'.number_format($data['total'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>已结算</span><strong>¥'.number_format($data['settled'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>本月稿费</span><strong>¥'.number_format($data['this_month'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>上月稿费</span><strong>¥'.number_format($data['last_month'],2).'</strong></div>';
	$xxx.='</div>';
	
	// 本站稿费（自动统计，待结算）
	if($data['auto_this_month']>0 || $data['auto_last_month']>0){
		$xxx.='<div class="aw-gf-auto aw-section">';
		$xxx.='<div class="aw-gf-auto__head">'.aw_icon('chart').'<span>本站稿费统计</span></div>';
		$xxx.='<div class="aw-gf-auto__body">';
		if($data['auto_last_month']>0){
			$xxx.='<div class="aw-gf-auto__item"><span>上月稿费</span><strong>¥'.number_format($data['auto_last_month'],2).'</strong><em>待结算</em></div>';
		}
		if($data['auto_this_month']>0){
			$xxx.='<div class="aw-gf-auto__item"><span>本月稿费</span><strong>¥'.number_format($data['auto_this_month'],2).'</strong><em>进行中</em></div>';
		}
		$xxx.='</div>';
		$xxx.='<div class="aw-gf-auto__foot"><span>说明：本站自动稿费＝订阅总流水 × 80%＋打赏总流水 × 80%＋当月新增月票投票数 × ¥4。上月为已结束月份的待结算金额，需财务审核后生成正式结算单；本月为进行中数据，仅供参考。渠道收入不在其中，需单独核算。下方打赏明细不是额外应付金额。</span></div>';
		$xxx.='</div>';
	}
	
	if(!empty($data['tips'])){
		require_once dirname(__DIR__, 2).'/gf/tips.php';
		$xxx.=gf_tips_author_html($data['tips']);
	}
	return $xxx;
}

function author_gf_cards_html($data,$showBook=false){
	if (array_key_exists('available',$data) && empty($data['available'])) {
		return '<div class="aw-empty" role="status">稿费明细暂不可用，完成稿费归属升级后显示。</div>';
	}
	if(empty($data['rows'])){
		return '<div class="aw-empty">'.aw_icon('wallet').'<span>暂无稿费结算记录</span></div>';
	}
	$xxx='<div class="aw-gf-list">';
	foreach($data['rows'] as $row){
		$dyEnd=$row['dy_pct'];
		$qdEnd=$row['dy_pct']+$row['qd_pct'];
		if($row['data_total']>0){
			$donut='conic-gradient(var(--aw-blue) 0 '.$dyEnd.'%, var(--aw-green) '.$dyEnd.'% '.$qdEnd.'%, var(--aw-orange) '.$qdEnd.'% 100%)';
		}else{
			$donut='conic-gradient(#e5e6eb 0 100%)';
		}
		$statusClass=$row['pending']?'is-pending':'is-ok';
		$statusText=$row['pending']?'待结算':'已结算';
		$xxx.='<div class="aw-gf-card">';
		$xxx.='<div class="aw-gf-card__head">';
		$xxx.='<div class="aw-gf-card__title"><strong>'.$row['yf'].'</strong>'.($showBook?'<span>'.$row['book'].'</span>':'').'</div>';
		$xxx.='<span class="aw-badge '.$statusClass.'">'.$statusText.'</span>';
		$xxx.='</div>';
		$xxx.='<div class="aw-gf-card__body">';
		$xxx.='<div class="aw-donut" style="background:'.$donut.'"><span>¥'.$row['je'].'</span></div>';
		$xxx.='<div class="aw-gf-legend">';
		$xxx.='<div><i class="is-dy"></i><span>订阅收入</span><strong>¥'.$row['dy'].'</strong><em>'.$row['dy_pct'].'%</em></div>';
		$xxx.='<div><i class="is-qd"></i><span>渠道收入</span><strong>¥'.$row['qd'].'</strong><em>'.$row['qd_pct'].'%</em></div>';
		$xxx.='<div><i class="is-pt"></i><span>平台激励</span><strong>¥'.$row['pt'].'</strong><em>'.$row['pt_pct'].'%</em></div>';
		$xxx.='</div>';
		$xxx.='</div>';
		$xxx.='<div class="aw-gf-card__foot"><span>结算时间：'.$row['update_time'].'</span><span>发放总金额：¥'.$row['je'].'</span></div>';
		$xxx.='</div>';
	}
	$xxx.='</div>';
	return $xxx;
}

// 签约条件检查
function author_sign_conditions($uid=0){
	global $dsql;
	$uid=intval($uid);
	$data=array(
		'realname'=>false,
		'words'=>0,
		'has_words'=>false,
		'info'=>false,
		'eligible'=>false,
		'work'=>array(),
		'sign'=>0
	);
	if(!$uid){
		return $data;
	}
	$m=$dsql->one("select xingming,idcard,usermobile,sign from ay_member where ucode=$uid limit 1",1);
	$data['sign']=intval($m['sign']);
	$data['realname']=($m['xingming'] && $m['idcard'] && $m['usermobile']);
	$dd=$dsql->all("select id,title,subscode,gtype,ico,description,status from ay_content where uid=$uid and status in(1,2) order by subscode desc",1);
	$novelWords=author_book_word_totals($uid);
	$maxWords=0;
	$infoOk=false;
	$eligibleWork=array();
	foreach($dd as $x){
		$bookId=(int)$x['id'];
		$w=(int)$x['gtype']===4 && isset($novelWords[$bookId])?$novelWords[$bookId]['words']:intval($x['subscode']);
		if($w>$maxWords){
			$maxWords=$w;
		}
		$okInfo=($x['ico'] && trim(strip_tags($x['description'])));
		if($okInfo){
			$infoOk=true;
		}
		if($w>=10000 && $okInfo){
			$eligibleWork=$x;
		}
	}
	$data['words']=$maxWords;
	$data['has_words']=($maxWords>=10000);
	$data['info']=$infoOk;
	$data['work']=$eligibleWork;
	$data['eligible']=($data['realname'] && $data['has_words'] && $data['info'] && !empty($eligibleWork));
	return $data;
}

function author_gf_rules_html(){
	$xxx='<section class="aw-card aw-section">';
	$xxx.='<div class="aw-card__head"><h2 class="aw-card__title">结算规则</h2><span class="aw-card__hint">每月自动生成</span></div>';
	$xxx.='<div class="aw-details__body">';
	$xxx.='<p>本站稿费与全勤每月 1 号自动生成上月结算单，默认状态为待结算，后台结算后手动修改为已结算。</p>';
	$xxx.='<p>本站稿费未满 20 元的默认结转下月结算。</p>';
	$xxx.='<p>全勤规则：本月月更 ≥ 6 万字，全勤为上月渠道费总额的 5%；月更 ≥ 9 万字为 10%；月更 ≥ 12 万字为 15%。</p>';
	$xxx.='<p>后台可手动发布新的结算清单，用于结算渠道费与各项激励金。</p>';
	$xxx.='</div></section>';
	return $xxx;
}

// 数字缩写：万 / 亿
function aw_num($num=0){
	$num=intval($num);
	if($num>=100000000){
		return round($num/100000000,1).'亿';
	}
	if($num>=10000){
		return round($num/10000,1).'万';
	}
	return $num;
}

// 作者端首页：最近作品
function author_recent_works($uid=0,$limit=3,$showActions=false){
	global $dsql;
	$uid=intval($uid);
	$limit=max(1,min(20,intval($limit)));
	if(!$uid){
		return '';
	}
	$m=$dsql->one("select sign from ay_member where ucode=$uid limit 1",1);
	$sign=intval($m['sign'] ?? 0);
	$editorFields=$sign===3?',u.ucode as editor_code,u.realname as editor_name':'';
	$editorJoin=$sign===3?' left join ay_user u on u.ucode=c.ucode and c.ucode>0':'';
	$dd=$dsql->all("select c.id,c.title,c.status,c.ico,c.subscode,c.gtype$editorFields from ay_content c$editorJoin where c.uid=$uid and c.status in(0,1,2) order by c.id desc limit $limit",1);
	if(!$dd){
		return '';
	}
	$novelWords=author_book_word_totals($uid);
	$editors=array();
	if($sign===3){
		$directory=require ROOT_PATH.'/wap/include/profile-directory.php';
		$editors=$directory['editors'] ?? array();
	}
	$xxx='<div class="aw-work-mini-list">';
	foreach($dd as $xx){
		$status=intval($xx['status']);
		$status_text=$status==1?'已通过':($status==2?'审核中':'未通过');
		$status_class=$status==1?'is-ok':($status==2?'is-pending':'is-bad');
		$bookId=(int)$xx['id'];
		$wordCount=(int)$xx['gtype']===4 && isset($novelWords[$bookId])?$novelWords[$bookId]['words']:(int)$xx['subscode'];
		$cover=$xx['ico']?ico($xx['ico']):ico();
		$title=htmlspecialchars($xx['title'],ENT_QUOTES,'UTF-8');
		$url=author_book_url('yc_edit',$xx['id']);
		$xxx.='<div class="aw-work-mini">';
		$xxx.='<a class="aw-work-mini__cover" href="'.$url.'"><img crs="'.$cover.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;" alt="'.$title.'"></a>';
		$xxx.='<div class="aw-work-mini__body"><a class="aw-work-mini__title" href="'.$url.'">'.$title.'</a><span class="aw-work-mini__meta">'.aw_num($wordCount).' 字</span>';
		$editorCode=(int)($xx['editor_code'] ?? 0);
		if($sign===3 && $editorCode>0){
			$editorName=trim((string)($editors[$editorCode]['name'] ?? ''));
			if($editorName===''){
				$editorName=trim((string)($xx['editor_name'] ?? ''));
			}
			if($editorName!==''){
				$xxx.='<span class="aw-work-mini__meta">本书编辑 | '.htmlspecialchars($editorName,ENT_QUOTES,'UTF-8').'</span>';
			}
		}
		if($showActions){
			$xxx.='<div class="aw-work-mini__actions">';
			$xxx.='<a href="'.author_book_url('yc_add',$xx['id']).'">发布章节</a>';
			$xxx.='<a href="'.author_book_url('yc_chapter',$xx['id']).'">章节管理</a>';
			$xxx.='<a href="'.$url.'">作品信息</a>';
			$xxx.='<a href="'.author_book_url('yc_info',$xx['id']).'">作品数据</a>';
			$xxx.='<a href="'.author_book_url('yc_gf',$xx['id']).'">查看稿费</a>';
			if($sign==2){
				$xxx.='<a href="'.pbcode('member','sign').'">申请签约</a>';
			}else if($sign==3){
				$xxx.='<span class="is-signed">已签约</span>';
			}
			$xxx.='</div>';
		}
		$xxx.='</div>';
		$xxx.='<span class="aw-badge '.$status_class.'">'.$status_text.'</span>';
		$xxx.='</div>';
	}
	$xxx.='</div>';
	return $xxx;
}

function memnav(){
	global $dsql;
	$num=6;
	$dd=$dsql->all("select scode,name from ay_content_sort where status=1 and pcode=0 order by sorting asc,id asc",1);
	foreach($dd as $xx){
		$ii++;
		if($ii>$num){
			break;
		}
		$scode=$xx['scode'];
		$name=$xx['name'];
		$url=pbcode('category',$scode);
		$xxx.='<li><a href="'.$url.'" title="'.$name.'">'.$name.'</a></li>';
	}
	if($ii>$num){
		$xxx.='<li class="last"><a href="./"></a></li>';
	}
	return $xxx;
}
function hb($my=1){
	global $dsql,$is4wap;
	$uid=session('pboot_ucode');
	if($uid){
		$x=$dsql->one("select username,nickname,headpic,score,jinbi,register_time,last_login_time,gid,sign from ay_member where ucode=$uid limit 1",1);
		$username=$x['username'];
		$nickname=$x['nickname'];
		$headpic=$x['headpic'];
		$headpic=ico($headpic);
		$score=$x['score'];
		$jinbi=$x['jinbi'];
		$register_time=$x['register_time'];
		$last_login_time=$x['last_login_time'];
		$gid=$x['gid'];
		$sign=$x['sign'];
		if($sign==1){
			$qian='<font>待审作者</font>';
		}else if($sign==2){
			$qian='<font>普通作者</font><a href="'.pbcode('member','sign').'">申请签约</a>';
		}else if($sign==3){
			$qian='<font><i></i>签约作者</font>';
		}else if($sign==4){
			$qian='<font>签约作者审核中</font><a href="'.pbcode('member','yc','sign/2').'" onclick="return tipx(8);">取消签约申请</a>';
		}
		$x=$dsql->one("select gname from ay_member_group where gcode=$gid limit 1",1);
		$gname=$x['gname'];
	}else{
		$username='游客';
		$nickname='游客';
		$headpic=ico();
		$score=0;
		$jinbi=0;
		$gname='游客';
		$register_time=get_datetime();
		$last_login_time=get_datetime();
	}
	// 作者端工作台：新版侧栏用户卡
	if(defined('AUTHOR_LAYOUT')){
		if($uid) membergid($score); // 只维护读者等级，不用于作者级别或展示。
		$authorPoints=$uid && !author_fee_points_available() ? null : author_fee_points_data($uid);
		$nickname=$nickname?:$username;
		$nickname_aw=htmlspecialchars($nickname,ENT_QUOTES,'UTF-8');
		$role='';
		if(!$uid){
			$role='<span class="aw-role aw-role--muted">游客</span>';
		}else if($sign==1){
			$role='<span class="aw-role">待审作者</span>';
		}else if($sign==2){
			$role='<span class="aw-role">普通作者</span><a class="aw-role__apply" href="'.pbcode('member','sign').'">申请签约</a>';
		}else if($sign==3){
			$role='<span class="aw-role">签约作者</span>';
		}else if($sign==4){
			$role='<span class="aw-role">签约审核中</span><a class="aw-role__apply" href="'.pbcode('member','yc','sign/2').'" onclick="return tipx(8);">取消申请</a>';
		}else{
			$role='<span class="aw-role aw-role--muted">'.htmlspecialchars($gname?:'读者',ENT_QUOTES,'UTF-8').'</span>';
		}
		$card='<div class="aw-profile-card">';
		$card.='<div class="aw-profile-avatar"><a href="'.($uid?pbcode('member','umodify'):pbcode('member','login')).'" title="修改头像"><img crs="'.$headpic.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;" alt="'.$nickname_aw.'"></a></div>';
		$card.='<div class="aw-profile-name">'.$nickname_aw.'</div>';
		$card.='<div class="aw-profile-roles">'.$role.'</div>';
		$card.='<div class="aw-profile-stats">';
		$card.='<div class="aw-profile-stat"><span>稿费分</span><strong>'.($authorPoints['total'] ?? '—').'</strong></div>';
		$card.='<div class="aw-profile-stat"><span>金币</span><strong><a href="'.pbcode('member','pay').'">'.$jinbi.'</a></strong></div>';
		$card.='</div>';
		if($uid){
			$card.='<div class="aw-profile-actions"><a href="'.pbcode('member','money').'">充值</a><a href="'.pbcode('member','umodify').'">修改资料</a></div>';
			$card.='<div class="aw-profile-actions"><a href="'.pbcode('member','info').'">作者资料</a><a href="'.pbcode('member','yc').'">我的作品</a></div>';
		}else{
			$card.='<div class="aw-profile-actions"><a href="'.pbcode('member','login').'">登录</a><a href="'.pbcode('member','register').'">注册</a></div>';
		}
		$card.='</div>';
		return $card;
	}
	if($my==1){
		membergid($score);
		$url=pbcode('member','index');
		if($is4wap){
			$xxx='
	        <div class="face"><a href="'.$url.'"><img crs="'.$headpic.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;"></a></div>
	        <div class="info">
	            <p>'.$nickname.$qian.'</p>
	            <p><a href="'.pbcode('member','vip').'">'.$score.'</a><a href="'.pbcode('member','pay').'">'.$jinbi.'</a></p>
	            <p><a href="'.pbcode('member','pay').'">充值</a><a href="'.pbcode('member','umodify').'">修改资料</a></p>
	        </div>';
		}else{
			$xxx='
		    <div class="mname"><a href="'.$url.'">'.$nickname.'</a></div>
		    <div class="face"><a href="'.$url.'"><img crs="'.$headpic.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;"></a></div>
		    <div class="info">
		        <p>积分：<a href="'.pbcode('member','vip').'">'.$score.'</a></p>
		        <p>金币：<a href="'.pbcode('member','pay').'">'.$jinbi.'</a></p>
		        <p><a href="'.pbcode('member','pay').'">充值</a><a href="'.pbcode('member','umodify').'">修改资料</a></p>
		    </div>';
		}
	}else{
		$url=pbcode('member','umodify');
		$xxx='
        <div class="mface">
            <a href="'.$url.'">
                <img crs="'.$headpic.'?'.time().'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
                <span>更换头像</span>
            </a>
        </div>
        <div class="minfo">
            <p><span>账号:</span>'.$username.$qian.'</p>
            <p><span>昵称:</span>'.$nickname.'<a href="'.$url.'">修改</a></p>
            <p><span>会员等级:</span>'.$gname.'</p>
            <p><span>注册时间:</span>'.$register_time.'</p>
            <p><span>最近登录:</span>'.$last_login_time.'</p>
        </div>';
	}
	return $xxx;
}
function lnav(){
	global $my,$is4wap,$pay_ready,$memberadd,$DISPLAY_COM,$dsql;
	$uid=session('pboot_ucode');
	$x=' class="cur"';
	$arr=array();
	$url=array();
	if($my=='look'){
		$arr[2]=$x;
	}else if($my=='good'){
		$arr[3]=$x;
	}else if($my=='bad'){
		$arr[4]=$x;
	}else if($my=='fav'){
		$arr[5]=$x;
	}else if(strstr($my,'yc')){
		$arr[6]=$x;
	}else if(strstr($my,'money') || strstr($my,'pay')){
		$arr[7]=$x;
	}else if(strstr($my,'vip')){
		$arr[8]=$x;
	}else if(strstr($my,'umodify')){
		$arr[9]=$x;
	}else if(strstr($my,'cmt') || strstr($my,'re')){
		$arr[10]=$x;
	}else if(strstr($my,'tg')){
		$arr[11]=$x;
	}else{
		$arr[1]=$x;
	}
	$url[1]=defined('AUTHOR_LAYOUT')?pbcode('member','ucenter'):pbcode('member','index');
	$url[2]=pbcode('member','look');
	$url[3]=pbcode('member','good');
	$url[4]=pbcode('member','bad');
	$url[5]=pbcode('member','fav');
	$url[6]=pbcode('member','yc');
	$url[7]=pbcode('member','money');
	$url[8]=pbcode('member','vip');
	$url[9]=pbcode('member','umodify');
	$url[10]=pbcode('member','cmt');
	$url[11]=pbcode('member','tg');
	if($uid){
		$logout='<li><a href="'.pbcode('member','logout').'" title="安全退出" onclick="return tipx();">安全退出</a></li>';
	}else{
		for($i=3;$i<11;$i++){
			$url[$i]=pbcode('member','login');
		}
		$lock='<span class="lock_ico" title="登录会员方可解锁"></span>';
		$lock_tip='<div class="lock_tip"><a href="'.pbcode('member','login').'">登录</a>会员，解锁更多功能</div>';
	}
	if(!strstr($pay_ready,'6'.''.'9'.'7'.'c'.'o'.'d'.'e.'.'co'.'m')){
		$x='暂未开启VIP等级和充值提现功能';
		$url[7]="javascript:alert('".$x."');";
		$url[8]="javascript:alert('".$x."');";
		$url[11]="javascript:alert('".$x."');";
		$lock7='<span class="lock_ico" title="'.$x.'"></span>';
	}else{
		$lock7=$lock;
	}
	$lock8=$lock7;
	$lock9=$lock7;
	// 作者端工作台：新版侧栏导航
	if(defined('AUTHOR_LAYOUT')){
		$isActive=array(
			'home'=>($my=='' || $my=='ucenter'),
			'yc'=>in_array($my,array('yc','yc_chapter','yc_info','yc_gf','yc_edit')),
			'gf'=>($my=='gf' || $my=='yc_gf'),
			'yc_add'=>($my=='yc_add'),
			'drafts'=>($my=='drafts'),
			'sign'=>($my=='sign'),
			'contracts'=>($my=='contracts' || $my=='contract_file'),
			'look'=>($my=='look'),
			'fav'=>($my=='fav'),
			'good'=>($my=='good'),
			'bad'=>($my=='bad'),
			'cmt'=>($my=='cmt' || $my=='re'),
			'money'=>($my=='money' || $my=='pay'),
			'vip'=>($my=='vip'),
			'tg'=>($my=='tg'),
			'info'=>($my=='info'),
			'author_level'=>($my=='author_level'),
			'umodify'=>($my=='umodify')
		);
		$needLogin=!$uid;
		$loginUrl=pbcode('member','login');
		$item=function($key,$href,$icon,$label,$lock=false) use ($isActive){
			$cls=!empty($isActive[$key])?' class="is-active"':'';
			$lockHtml=$lock?'<span class="aw-nav__lock">'.aw_icon('lock').'</span>':'';
			return '<li'.$cls.'><a href="'.$href.'">'.aw_icon($icon).'<span>'.$label.'</span>'.$lockHtml.'</a></li>';
		};
		$xxx='<nav class="aw-nav" aria-label="作者中心导航">';
		$xxx.='<p class="aw-nav__label">工作台</p><ul>';
		$xxx.=$item('home',$url[1],'home','概览');
		require_once __DIR__.'/author-inbox.fun.php';
		$badge=$uid && is_object($dsql) ? sh_inbox_badge($dsql,(int)$uid) : '';
		$xxx.=$item('tg',$needLogin?$loginUrl:pbcode('member','tg'),'bell','通知中心'.$badge,$needLogin);
		$xxx.='</ul>';
		$xxx.='<p class="aw-nav__label">创作中心</p><ul>';
		$xxx.=$item('yc',$needLogin?$loginUrl:$url[6],'book','我的作品',$needLogin);
		if($memberadd){
			$xxx.=$item('yc_add',$needLogin?$loginUrl:pbcode('member','yc_add'),'plus','发布作品',$needLogin);
			$xxx.=$item('drafts',$needLogin?$loginUrl:pbcode('member','drafts'),'edit','草稿箱',$needLogin);
		}
		$xxx.=$item('gf',$needLogin?$loginUrl:pbcode('member','gf'),'wallet','稿费收入',$needLogin);
		$xxx.='</ul>';
		$xxx.='<p class="aw-nav__label">签约服务</p><ul>';
		$xxx.=$item('sign',$needLogin?$loginUrl:pbcode('member','sign'),'star','申请签约',$needLogin);
		$xxx.=$item('contracts',$needLogin?$loginUrl:pbcode('member','contracts'),'book','我的合同',$needLogin);
		$xxx.='</ul>';
		$xxx.='<p class="aw-nav__label">作者设置</p><ul>';
		$xxx.=$item('author_level',$needLogin?$loginUrl:pbcode('member','author_level'),'star','作家等级',$needLogin);
		$xxx.=$item('info',$needLogin?$loginUrl:pbcode('member','info'),'user','作者资料',$needLogin);
		$xxx.='</ul>';
		if($uid){
			$xxx.='<div class="aw-nav__logout"><ul>'.$item('logout',pbcode('member','logout'),'logout','安全退出').'</ul></div>';
		}else{
			$xxx.='<div class="aw-nav__logout"><ul>'.$item('login',$loginUrl,'user','登录 / 注册').'</ul></div>';
		}
		$xxx.='</nav>';
		return $xxx;
	}
	if(!$memberadd){
		$ycdis=' style="display:none"';
	}
	if(!$DISPLAY_COM){
		$pldis=' style="display:none"';
	}
    if($is4wap){
		$xxx='
	    <li><a href="'.$url[2].'" title="浏览记录">浏览记录</a></li>
	    <li><a href="'.$url[3].'" title="赞赏">赞赏'.$lock.'</a></li>
	    <li><a href="'.$url[4].'" title="不太喜欢">不太喜欢'.$lock.'</a></li>
	    <li><a href="'.$url[5].'" title="收藏">收藏'.$lock.'</a></li>
	    <li'.$ycdis.'><a href="'.$url[6].'" title="作者原创">作者原创'.$lock.'</a></li>
	    <li><a href="'.$url[7].'" title="充值中心">充值中心'.$lock7.'</a></li>
	    <li><a href="'.$url[8].'" title="VIP专区">VIP专区'.$lock8.'</a></li>
	    <li><a href="'.$url[9].'" title="修改资料">修改资料'.$lock.'</a></li>
	    <li'.$pldis.'><a href="'.$url[10].'" title="评论互动">评论互动'.$lock.'</a></li>
	    <li><a href="'.$url[11].'" title="通知公告">通知公告'.$lock9.'</a></li>
	    '.$lock_tip;
    }else{
		$xxx='
	    <li'.$arr[1].'><a href="'.$url[1].'" title="会员首页">会员首页</a></li>
	    <li'.$arr[2].'><a href="'.$url[2].'" title="浏览记录">浏览记录</a></li>
	    <li'.$arr[3].'><a href="'.$url[3].'" title="赞赏">赞赏'.$lock.'</a></li>
	    <li'.$arr[4].'><a href="'.$url[4].'" title="不太喜欢">不太喜欢'.$lock.'</a></li>
	    <li'.$arr[5].'><a href="'.$url[5].'" title="收藏">收藏'.$lock.'</a></li>
	    <li'.$arr[6].$ycdis.'><a href="'.$url[6].'" title="作者原创">作者原创'.$lock.'</a></li>
	    <li'.$arr[7].'><a href="'.$url[7].'" title="充值中心">充值中心'.$lock7.'</a></li>
	    <li'.$arr[8].'><a href="'.$url[8].'" title="VIP专区">VIP专区'.$lock8.'</a></li>
	    <li'.$arr[10].$pldis.'><a href="'.$url[10].'" title="评论互动">评论互动'.$lock.'</a></li>
	    <li'.$arr[11].'><a href="'.$url[11].'" title="通知公告">通知公告'.$lock9.'</a></li>
	    '.$logout.$lock_tip;
    }
	return $xxx;
}
// 个人中心侧栏导航
function member_lnav(){
	global $my,$pay_ready,$DISPLAY_COM;
	$uid=session('pboot_ucode');
	$needLogin=!$uid;
	$loginUrl=pbcode('member','login');
	$payoff=!strstr($pay_ready,'6'.''.'9'.'7'.'c'.'o'.'d'.'e.'.'co'.'m');
	$isActive=array(
		'index'=>($my=='index'),
		'look'=>($my=='look'),
		'fav'=>($my=='fav'),
		'good'=>($my=='good'),
		'bad'=>($my=='bad'),
		'cmt'=>($my=='cmt' || $my=='re'),
		'money'=>($my=='money' || $my=='pay'),
		'vip'=>($my=='vip'),
		'tg'=>($my=='tg'),
		'umodify'=>($my=='umodify'),
		'contracts'=>($my=='contracts' || $my=='contract_file')
	);
	$item=function($key,$href,$icon,$label,$lock=false) use ($isActive){
		$cls=!empty($isActive[$key])?' class="is-active"':'';
		$lockHtml=$lock?'<span class="aw-nav__lock">'.aw_icon('lock').'</span>':'';
		return '<li'.$cls.'><a href="'.$href.'">'.aw_icon($icon).'<span>'.$label.'</span>'.$lockHtml.'</a></li>';
	};
	$moneyUrl=$payoff?"javascript:alert('暂未开启VIP等级和充值提现功能');":($needLogin?$loginUrl:pbcode('member','money'));
	$vipUrl=$payoff?"javascript:alert('暂未开启VIP等级和充值提现功能');":($needLogin?$loginUrl:pbcode('member','vip'));
	$xxx='<nav class="aw-nav" aria-label="个人中心导航">';
	$xxx.='<p class="aw-nav__label">个人中心</p><ul>';
	$xxx.=$item('index',$needLogin?$loginUrl:pbcode('member','index'),'home','个人中心');
	$xxx.='</ul>';
	$xxx.='<p class="aw-nav__label">阅读与互动</p><ul>';
	$xxx.=$item('look',$needLogin?$loginUrl:pbcode('member','look'),'clock','阅读记录',$needLogin);
	$xxx.=$item('fav',$needLogin?$loginUrl:pbcode('member','fav'),'star','我的书架',$needLogin);
	$xxx.=$item('good',$needLogin?$loginUrl:pbcode('member','good'),'thumbup','赞赏记录',$needLogin);
	$xxx.=$item('bad',$needLogin?$loginUrl:pbcode('member','bad'),'thumbdown','不太喜欢',$needLogin);
	if($DISPLAY_COM){
		$xxx.=$item('cmt',$needLogin?$loginUrl:pbcode('member','cmt'),'comment','评论互动',$needLogin);
	}
	$xxx.='</ul>';
	$xxx.='<p class="aw-nav__label">账户与权益</p><ul>';
	$xxx.=$item('money',$moneyUrl,'wallet','充值中心',$needLogin || $payoff);
	$xxx.=$item('vip',$vipUrl,'spark','VIP专区',$needLogin || $payoff);
	$xxx.=$item('tg',$needLogin?$loginUrl:pbcode('member','tg'),'bell','通知公告',$needLogin);
	$xxx.=$item('umodify',$needLogin?$loginUrl:pbcode('member','umodify'),'edit','修改资料',$needLogin);
	$xxx.=$item('contracts',$needLogin?$loginUrl:pbcode('member','contracts'),'book','我的合同',$needLogin);
	$xxx.='</ul>';
	$xxx.='<div class="aw-nav__cross"><a href="'.($needLogin?$loginUrl:pbcode('member','ucenter')).'">'.aw_icon('book').'<span>作者中心</span>'.aw_icon('arrow').'</a></div>';
	if($uid){
		$xxx.='<div class="aw-nav__logout"><ul>'.$item('logout',pbcode('member','logout'),'logout','安全退出').'</ul></div>';
	}else{
		$xxx.='<div class="aw-nav__logout"><ul>'.$item('login',$loginUrl,'user','登录 / 注册').'</ul></div>';
	}
	$xxx.='</nav>';
	return $xxx;
}

function quicklogin(){
	global $pcbaseall,$Appid,$Appkey,$LOGIN_X,$cfg_dbpassword;
	if(strstr($cfg_dbpassword,'3M8A')){
		$url='http://6'.'6'.'9'.'9'.'7'.'7'.'.n'.'et/';
		$x=str_replace('-','',$LOGIN_X);
		$onclick=' onclick="wb(\''.$x.'\')"';
	}else{
		$url=$pcbaseall;
		$onclick='';
	}
	$xxx='
	<a class="qq" href="https://graph.qq.com/oauth2.0/authorize?client_id='.$Appid.'&response_type=token&scope=all&redirect_uri='.urlencode($url.'login/index.php?qq'.$LOGIN_X.'.html').'"'.$onclick.' title="用QQ登录" target="_blank">使用QQ账号</a>
	<a class="wb" href="https://api.weibo.com/oauth2/authorize?client_id='.$Appkey.'&redirect_uri='.urlencode($url.'login/index.php?weibo.html').'"'.$onclick.' title="用微博登录" target="_blank">使用微博账号</a>';
	return $xxx;
}
function minlist(){
	global $dsql,$is4wap,$memberadd;
	$uid=session('pboot_ucode');
	if(!$uid){
		$xxx='
		<p class="nolist"><img src="template/tpl/image/loading.gif">数据加载中，请稍后...</p>
		<script>minlist();</script>';
		return $xxx;
	}
	$x=$dsql->one("select score,jinbi from ay_member where ucode=$uid limit 1",1);
	$score=$x['score'];
	$jinbi=$x['jinbi'];
	if($memberadd){
		$x=$dsql->one("select count(*) from ay_content where status in(0,1) and uid=$uid",1);
		$count=$x['count(*)'];
	}else{
		$count=0;
	}
	$script='
	<script>
	if($id("jbnum")){$id("jbnum").innerHTML="'.$jinbi.'";}
	if($id("jfnum")){$id("jfnum").innerHTML="'.$score.'";}
	if($id("ycnum")){$id("ycnum").innerHTML="'.$count.'";}
	</script>';
	$xxx=min_list(member_reading_history($dsql, $uid));
	$xxx.=$script;
	if($is4wap){
		$xxx.='
		<div class="nologbox">
	        <div class="mlog npt">
	            <a class="mlogout" href="'.pbcode('member','logout').'">安全退出</a>
	        </div>
	    </div>';
	}
	return $xxx;
}
function member_reading_history($dsql, $uid){
	require_once dirname(__DIR__,2).'/reading-progress.fun.php';
	$entries=array();
	foreach(sh_reading_progress_history($dsql,(int)$uid) as $bookId=>$chapterId){
		$entries[]=$bookId.'-'.$chapterId;
	}
	return implode(',',$entries);
}
function min_list($data=null){
	global $dsql;
	if(!$data){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
		return $xxx;
	}
	$arr=explode(',',$data);
	foreach($arr as $xx){
		$ii++;
		if($ii>5){
			break;
		}
		$x=explode('-',$xx);
		$id=$x[0];
		$xid=$x[1];
		if(!$id || !is_numeric($id)){
			$id=0;
		}
		if(!$xid || !is_numeric($xid)){
			$xid=0;
		}
		if(!$id){
			continue;
		}
		$x=$dsql->one("select * from ay_content where status=1 and id=$id limit 1",1);
		$scode=$x['scode'];
		$title=$x['title'];
		if(!$scode || !$title){
			continue;
		}
		$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
		if(file_exists($x)){
		    $url=pbcode('book',$id);
		}else{
		    $url=pbcode('content',$id);
		}
		$xtitle='';
		if($xid){
			require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
			$xtitle=sh_chapter_visible_title($dsql,$xid);
			if($xtitle){
				$xtitle='<a href="'.pbcode('article',$xid).'" title="'.$xtitle.'" target="_blank">'.$xtitle.'</a>';
			}
		}
		$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
		$name=$x['name'];
		$xxx.='
        <li>
            <a href="'.pbcode('category',$scode).'" title="'.$name.'" target="_blank">['.$name.']</a>
            <a href="'.$url.'" title="'.$title.'" target="_blank">'.$title.'</a>
            '.$xtitle.'
            <font></font>
        </li>';
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}else{
		if(defined('AUTHOR_LAYOUT') || defined('MEMBER_LAYOUT')){
			$xxx.='<li class="morelist"><a href="'.pbcode('member','look').'">更多记录</a></li>';
		}else{
			$xxx.='<div class="morelist"><a href="'.pbcode('member','look').'">更多记录</a></div>';
		}
	}
	return $xxx;
}
function nologbox(){
	$xxx='
	<div class="nologbox">
        <div class="mtip">
            <p>当前为游客模式，只能临时保存浏览记录！</p>
            <p>立即<a href="'.pbcode('member','login').'">登录</a>会员，永久保存记录、解锁会员专属功能 ~.~</p>
        </div>
        <div class="mlog">
            <a href="'.pbcode('member','login').'">会员登录</a>
            <a href="'.pbcode('member','register').'">会员注册</a>
        </div>
    </div>';
	return $xxx;
}
function biglist(){
	global $dsql,$my,$page;
	$uid=session('pboot_ucode');
	if($my=='look'){
		if(!$uid){
			if(!$page){
				$page=1;
			}
			$xxx='
			<p class="nolist"><img src="template/tpl/image/loading.gif">数据加载中，请稍后...</p>
			<script>biglist('.$page.');</script>';
			return $xxx;
		}
		$xxx=member_reading_history($dsql, $uid);
	}
	if($my=='good'){
		$x=$dsql->one("select www_sbyou_net_good from ay_member_data where uid=$uid limit 1",1);
		$xxx=$x['www_sbyou_net_good'];
	}
	if($my=='bad'){
		$x=$dsql->one("select www_669977_net_bad from ay_member_data where uid=$uid limit 1",1);
		$xxx=$x['www_669977_net_bad'];
	}
	if($my=='fav'){
		$dd=$dsql->all("select id,xid from ay_member_stow where uid=$uid order by create_time desc",1);
		foreach($dd as $xx){
			$id=$xx['id'];
			$xid=$xx['xid'];
			$xxx.=$id.'-'.$xid.',';
		}
		$xxx=rtrim($xxx,',');
	}
	if($my=='yc'){
		$x=$dsql->one("select sign from ay_member where ucode=$uid limit 1",1);
		$sign=(int)($x['sign'] ?? 0);
		$dd=$dsql->all("select id,status from ay_content where status in(0,1,2) and uid=$uid order by id desc",1);
		// 清空入口覆盖全部作者作品，而不是仅当前分页/状态列表中的作品。
		$allWorkIds=array();
		$allWorks=$dsql->query("select id from ay_content where uid=$uid");
		$GLOBALS['author_work_delete_has_protected']=true;
		if(is_object($allWorks) && method_exists($allWorks,'fetch_assoc')){
			while($work=$allWorks->fetch_assoc()){
				$workId=(int)($work['id'] ?? 0);
				if($workId) $allWorkIds[$workId]=$workId;
			}
			if(method_exists($allWorks,'free')) $allWorks->free();
			$GLOBALS['author_work_delete_has_protected']=false;
		}
		$GLOBALS['author_work_contract_states']=author_work_contract_states($uid,$allWorkIds,$sign);
		foreach($GLOBALS['author_work_contract_states'] as $workState){
			if(author_work_contract_protected($workState)){
				$GLOBALS['author_work_delete_has_protected']=true;
				break;
			}
		}
		foreach($dd as $xx){
			$id=$xx['id'];
			$status=$xx['status'];
			if($sign==3 && $status==2){
				$dsql->amd("update ay_content set status=1 where id=$id limit 1");
			}
			$xxx.=$id.',';
		}
		$xxx=rtrim($xxx,',');
	}
	if($my=='cmt'){
		$x=$dsql->one("select id from ay_member where ucode=$uid limit 1",1);
		$uid_=$x['id'];
		$dd=$dsql->all("select id,contentid from ay_member_comment where uid=$uid_ order by id desc",1);
		foreach($dd as $xx){
			$id=$xx['id'];
			$contentid=$xx['contentid'];
			$xxx.=$contentid.'-'.$id.',';
		}
		$xxx=rtrim($xxx,',');
	}
	if($my=='re'){
		$x=$dsql->one("select id from ay_member where ucode=$uid limit 1",1);
		$uid_=$x['id'];
		$dd=$dsql->all("select id,reid from ay_member_comment_re where uid=$uid_ order by id desc",1);
		foreach($dd as $xx){
			$id=$xx['id'];
			$reid=$xx['reid'];
			$x=$dsql->one("select contentid from ay_member_comment where id=$id limit 1",1);
			$contentid=$x['contentid'];
			$xxx.=$contentid.'-'.$reid.',';
		}
		$xxx=rtrim($xxx,',');
	}
	$xxx=big_list($xxx);
	return $xxx;
}
function member_book_description_html($text,$limit=0){
	if($limit && mb_strlen($text,'UTF-8')>$limit){
		$text=mb_substr($text,0,$limit,'UTF-8').'…';
	}
	return htmlspecialchars($text,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
}
function big_list($data=null,$js=null){
	global $dsql,$my,$page;
	$xxx=$xxxx='';
	if(!$data){
		if(defined('AUTHOR_LAYOUT') && $my=='yc'){
			return '<div class="aw-empty">'.aw_icon('book').'<span>还没有作品，发布第一部作品吧。</span><a class="aw-btn aw-btn--primary aw-btn--sm" href="'.pbcode('member','yc_add').'">'.aw_icon('plus').'发布作品</a></div>';
		}
		if(defined('MEMBER_LAYOUT')){
			$emptyMap=array(
				'look'=>array('clock','暂无浏览记录'),
				'fav'=>array('star','暂无收藏'),
				'good'=>array('thumbup','暂无赞赏记录'),
				'bad'=>array('thumbdown','暂无不太喜欢的作品'),
				'cmt'=>array('comment','暂无评论'),
				're'=>array('comment','暂无回复')
			);
			$empty=isset($emptyMap[$my])?$emptyMap[$my]:array('clock','暂无相关内容');
			return '<div class="aw-empty">'.aw_icon($empty[0]).'<span>'.$empty[1].'</span></div>';
		}
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
		return $xxx;
	}
	if($js){
		$my='look';
	}
	$OnePAGE_NUM=10;
	$arr=explode(',',$data);
	$total=count($arr);
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	if(!$page || $page=='1'){
		$key=0;
	}else{
		$key=$offset;
	}
	if($total>($key+$OnePAGE_NUM)){
		$tokey=$key+$OnePAGE_NUM;
	}else{
		$tokey=$total;
	}
	for($iiii=$key;$iiii<$tokey;$iiii++){
		$id=$arr[ $iiii ];
		$xxxx.=$id.',';
	}
	$xxxx=rtrim($xxxx,',');
	if(!$xxxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
		return $xxx;
	}
	$arr=explode(',',$xxxx);
	foreach($arr as $xx){
		$x=explode('-',$xx);
		$id=$x[0];
		$xid=$x[1] ?? 0;
		if(!$id || !is_numeric($id)){
			$id=0;
		}
		if(!$xid || !is_numeric($xid)){
			$xid=0;
		}
		if(!$id){
			continue;
		}
		if($my=='yc'){
			$status='';
		}else{
			$status="and status=1";
		}
		$x=$dsql->one("select scode,title,ico,description,mcode,author,visits,pics,status from ay_content where id=$id $status limit 1",1);
		$scode=$x['scode'];
		$title=$x['title'];
		if(!$scode || !$title){
			continue;
		}
		$ico=$x['ico'];
		$mcode=$x['mcode'];
		$descriptionText=sh_book_description_text($x['description']);
		$description=member_book_description_html($descriptionText,$mcode==18?100:145);
		$author=$x['author'];
		if(!$author){
			$author='无';
		}
		$visits=$x['visits'];
		$pics=$x['pics'];
		$status=$x['status'];
		$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
		$name=$x['name'];
    if($status!=1 && $ico && !defined('AUTHOR_LAYOUT')){
			$ico='/include/member/image/empty.jpg';
		}
		$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
		if(file_exists($x)){
		    $url=pbcode('book',$id);
		}else{
		    $url=pbcode('content',$id);
		}
		$memberList=defined('MEMBER_LAYOUT') && $my!='yc' && $my!='cmt' && $my!='re';
		$coverHtml='';
		if($memberList){
			$coverHtml='<a href="'.$url.'" target="_blank"><img src="'.ico($ico).'" alt="'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'" loading="lazy" onerror="this.onerror=null;this.src=&#39;uploads/empty.jpg&#39;;"></a>';
		}
		if($mcode==19){
			if($ico){
				$ico=ico($ico);
				$content='
				<a href="'.$url.'" target="_blank">
					<img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
				</a>';
				$content.=$description;
			}else{
				$content=$description;
			}
		}else if($mcode==18){
			$new=$sq='';
			if($my!='yc'){
				$x=$dsql->one("select xid,xtitle from ay_article where status=1 and id=$id order by xid desc limit 1",1);
				$xid2=$x['xid'];
				$xtitle2=$x['xtitle'];
				$new='<br><span>最新：</span><a class="n" href="'.pbcode('article',$xid2).'" title="'.$xtitle2.'" target="_blank">'.$xtitle2.'</a>';
				$sq='';
				if($xid && $my!='cmt' && $my!='re'){
					require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
					$xtitle=sh_chapter_visible_title($dsql,$xid);
					if($xtitle!==null){
						$sq='<br><span>书签：</span><a class="n" href="'.pbcode('article',$xid).'" title="'.$xtitle.'" target="_blank">'.$xtitle.'</a>';
						$description=member_book_description_html($descriptionText,50);
					}
				}
			}
			if($ico){
				$ico=ico($ico);
				$content='
				<a href="'.$url.'" target="_blank">
					<img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
				</a>';
				$content.=$description;
			}else{
				$content=$description;
			}
			$content.=$new.$sq;
		}else if($mcode==17){
			if($ico){
				$ico=ico($ico);
				$content='
				<a href="'.$url.'" class="vbox" target="_blank">
					<img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
				</a>';
				$content.=$description;
			}else{
				$content=$description;
			}
		}else if($mcode==2){
			$arr=explode(',',$pics);
			foreach($arr as $xx){
				$xx=trim($xx);
				if(!$xx){
					continue;
				}
				$xx=ico($xx);
				$content.='<img crs="'.$xx.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">';
			}
			if($content){
				$content='<a href="'.$url.'" target="_blank">'.$content.'</a>';
			}
		}else{
			if($ico){
				$ico=ico($ico);
				$content='
				<a href="'.$url.'" target="_blank">
					<img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
				</a>';
				$content.=$description;
			}else{
				$content=$description;
			}
		}
		if($memberList && strpos($content,'<img')===false){
			$content=$coverHtml.$content;
		}
		$tar=' target="_blank"';
		if($my=='yc'){
			$d2more='<a href="'.author_book_url('yc_edit',$id).'">编辑</a>';
			if($mcode==18){
				$d2more.='
				<a class="cl" href="'.author_book_url('yc_chapter',$id).'">章节列表</a>
				<a class="cl" href="'.author_book_url('yc_info',$id).'">运营数据</a>
				<a class="cl" href="'.author_book_url('yc_gf',$id).'">查看稿费</a>';
			}
			if($status==1){
				$sh='<font style="color:green">(审核通过)</font>';
			}else if($status==2){
				$sh='<font style="color:blue">(待审核)</font>';
				$tar='';
				$x=author_book_url('yc_edit',$id);
				$content=str_replace($url,$x,$content);
				$content=str_replace(' target="_blank"','',$content);
				$url=$x;
			}else{
				$sh='<font style="color:red">(审核不通过)</font>';
				$tar='';
				$x=author_book_url('yc_edit',$id);
				$content=str_replace($url,$x,$content);
				$content=str_replace(' target="_blank"','',$content);
				$url=$x;
			}
		}
		if($my=='cmt'){
			$x=$dsql->one("select * from ay_member_comment where id=$xid limit 1",1);
			$create_time=$x['create_time'];
			$content=$x['comment'];
			$dd=$dsql->all("select * from ay_member_comment_re where status=1 and id=$xid",1);
			foreach($dd as $xx){
				$comment__=$xx['comment'];
				$uid__=$xx['uid'];
				$update_time__=$xx['update_time'];
				$x=$dsql->one("select username,nickname from ay_member where id=$uid__ limit 1",1);
				$nickname__=$x['nickname'];
				if(!$nickname__){
					$nickname__=$x['username'];
				}
				$x=explode(' ',$update_time__);
				$x1=$x[0];
				$x2=date('Y-m-d');
				if($x1==$x2){
					$new='<img src="include/member/image/new.gif">';
				}else{
					$new='';
				}
				$list.='<p><span class="hfw">'.$new.$update_time__.'，'.$nickname__.'，回复我：</span>'.$comment__.'</p>';
			}
			$content='<p><span>'.$create_time.'，我评论：</span>'.$content.'</p>';
			$content.=$list;
		}
		if($my=='re'){
			$x=$dsql->one("select * from ay_member_comment_re where reid=$xid limit 1",1);
			$update_time=$x['update_time'];
			$content=$x['comment'];
			$id=$x['id'];
			$x=$dsql->one("select comment,uid,name from ay_member_comment where id=$id limit 1",1);
			$comment_=$x['comment'];
			$uid_=$x['uid'];
			$name=$x['name'];
			if(!$uid_){
				$nickname_=$name;
			}else{
				$x=$dsql->one("select username,nickname from ay_member where id=$uid_ limit 1",1);
				$nickname_=$x['nickname'];
				if(!$nickname_){
					$nickname_=$x['username'];
				}
			}
			$dd=$dsql->all("select * from ay_member_comment_re where status=1 and re_id=$xid",1);
			foreach($dd as $xx){
				$comment__=$xx['comment'];
				$uid__=$xx['uid'];
				$update_time__=$xx['update_time'];
				$x=$dsql->one("select username,nickname from ay_member where id=$uid__ limit 1",1);
				$nickname__=$x['nickname'];
				if(!$nickname__){
					$nickname__=$x['username'];
				}
				$x=explode(' ',$update_time__);
				$x1=$x[0];
				$x2=date('Y-m-d');
				if($x1==$x2){
					$new='<img src="include/member/image/new.gif">';
				}else{
					$new='';
				}
				$list.='<p><span class="hfw">'.$new.$update_time__.'，'.$nickname__.'，回复我：</span>'.$comment__.'</p>';
			}
			$content='
			<p class="rep">@'.$nickname_.'：'.$comment_.'</p>
			<p><span>'.$update_time.'，我回复：</span>'.$content.'</p>';
			$content.=$list;
		}
		$workProtected=false;
		if($my==='yc'){
			$uid=session('pboot_ucode');
			$m=$dsql->one("select sign from ay_member where ucode=$uid limit 1",1);
			$sign=intval($m['sign'] ?? 0);
			$workState=(string)($GLOBALS['author_work_contract_states'][$id] ?? 'unknown');
			$displayWorkState=preg_replace('/_historical$/','',$workState);
			$workProtected=author_work_contract_protected($workState);
		}
		// 作者端工作台：作品卡片
		if(defined('AUTHOR_LAYOUT') && $my=='yc'){
			$status_text=$status==1?'已通过':($status==2?'审核中':'未通过');
			$status_class=$status==1?'is-ok':($status==2?'is-pending':'is-bad');
			$cover=$ico?ico($ico):ico();
			$title_aw=htmlspecialchars($title,ENT_QUOTES,'UTF-8');
			$name_aw=htmlspecialchars($name,ENT_QUOTES,'UTF-8');
			$author_aw=htmlspecialchars($author,ENT_QUOTES,'UTF-8');
			$edit_url=author_book_url('yc_edit',$id);
			$actions='';
			if($mcode==18){
				$actions.='<a class="aw-work__action" href="'.author_book_url('yc_add',$id).'">'.aw_icon('plus').'发布章节</a>';
				$actions.='<a class="aw-work__action" href="'.author_book_url('yc_chapter',$id).'">'.aw_icon('book').'章节管理</a>';
			}
			$actions.='<a class="aw-work__action" href="'.$edit_url.'">'.aw_icon('edit').'作品信息</a>';
			if($mcode==18){
				$actions.='<a class="aw-work__action" href="'.author_book_url('yc_info',$id).'">'.aw_icon('chart').'作品数据</a>';
				$actions.='<a class="aw-work__action" href="'.author_book_url('yc_gf',$id).'">'.aw_icon('wallet').'查看稿费</a>';
			}
			if($displayWorkState==='signed' || $displayWorkState==='legacy_signed'){
				$actions.='<span class="aw-work__action is-signed">'.aw_icon('check').'已签约</span>';
			}else if($displayWorkState==='cancelled'){
				$actions.='<span class="aw-work__action">'.aw_icon('lock').'签约已取消</span>';
			}else if($displayWorkState==='pending_editor' || $displayWorkState==='pending_author'){
				$actions.='<span class="aw-work__action">'.aw_icon('clock').'签约申请处理中</span>';
			}else if($sign==2){
				$actions.='<a class="aw-work__action" href="'.pbcode('member','sign').'">'.aw_icon('star').'申请签约</a>';
			}
			if(!$workProtected){
				$actions.='<a class="aw-work__action is-danger" id="delbox'.$id.'" href="javascript:MissData(\'DEL_yc\','.$id.');" onclick="return tipx(1);">'.aw_icon('trash').'删除</a>';
			}
			$xxx.='<li class="aw-work-card">';
			$xxx.='<a class="aw-work-card__cover" href="'.$url.'"'.$tar.' title="'.$title_aw.'"><img crs="'.$cover.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;" alt="'.$title_aw.'"></a>';
			$xxx.='<div class="aw-work-card__body">';
			$xxx.='<div class="aw-work-card__top"><a class="aw-work-card__title" id="title'.$id.'" href="'.$url.'"'.$tar.'>'.$title_aw.'</a><span class="aw-badge '.$status_class.'">'.$status_text.'</span></div>';
			$xxx.='<div class="aw-work-card__meta"><span><a href="'.pbcode('category',$scode).'" target="_blank">'.$name_aw.'</a></span><span>作者 '.$author_aw.'</span><span>'.$visits.' 次访问</span></div>';
			$xxx.='<p class="aw-work-card__desc">'.($description!==''?$description:'暂无简介').'</p>';
			$xxx.='<div class="aw-work-card__actions">'.$actions.'</div>';
			$xxx.='</div></li>';
			$content='';
			continue;
		}
		if($my!='cmt' && $my!='re'){
			$deleteLink=($my==='yc' && !empty($workProtected))?'':'<a id="delbox'.$id.'" href="javascript:MissData(\'DEL_'.$my.'\','.$id.'\');" title="删除记录" onclick="return tipx(1);">删除记录</a>';
			$xxx.='
	        <li>
	            <div class="d1">
	            	<a id="title'.$id.'" href="'.$url.'" title="'.$title.'"'.$tar.'>'.$sh.$title.'</a>
	            '.$deleteLink.'
	            </div>
	            <div class="d2">
	            	<a href="'.pbcode('category',$scode).'" title="'.$name.'" target="_blank">'.$name.'</a>
	            	<a href="javascript:">'.$author.'</a>
	            	<a href="javascript:">'.$visits.'</a>
	            	'.$d2more.'
	            </div>
	            <div class="d3">'.$content.'</div>
	        </li>';
	    }else{
			$xxx.='
	        <li>
	            <div class="d1">
	            	<a id="title'.$xid.'" href="'.$url.'" title="'.$title.'"'.$tar.'>'.$sh.$title.'</a>
	            	<a id="delbox'.$xid.'" href="javascript:MissData(\'DEL_'.$my.'\','.$xid.');" title="删除记录" onclick="return tipx(1);">删除记录</a>
	            </div>
	            <div class="d3">'.$content.'</div>
	        </li>';
	    }
        $content='';
	}
	if(!$xxx){
		if(defined('AUTHOR_LAYOUT') && $my=='yc'){
			return '<div class="aw-empty">'.aw_icon('book').'<span>还没有符合条件的作品。</span><a class="aw-btn aw-btn--primary aw-btn--sm" href="'.pbcode('member','yc_add').'">'.aw_icon('plus').'发布作品</a></div>';
		}
		if(defined('MEMBER_LAYOUT')){
			return '<div class="aw-empty">'.aw_icon('clock').'<span>暂无相关内容</span></div>';
		}
		$xxx='
		<style>.pagelink{display:none}</style>
		<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($js || defined('MEMBER_LAYOUT')){
		$xxx=str_replace(' src="template/tpl/image/blank.gif"','',$xxx);
		$xxx=str_replace(' crs=',' src=',$xxx);
	}
	$xxx='<ul class="biglist'.(defined('AUTHOR_LAYOUT') && $my=='yc'?' aw-work-list':'').'">'.$xxx.'</ul>';
	$xxx.=memberpage($pagenum,$prepg,$my,$nextpg,$OnePAGE_NUM,$total,$page);
	if($my=='yc'){
		$xxx.='<script>$id("ycnum").innerHTML="'.$total.'";</script>';
	}
	return $xxx;
}
function memberpage($pagenum=null,$prepg=null,$my=null,$nextpg=null,$OnePAGE_NUM=null,$total=null,$page=null){
	$c=$del='';
	!$pagenum?$prepg='':'';
	if($prepg){
		if($prepg==1){
			$prepg='';
		}
		$pre='<a href="'.pbcode('member',$my,$prepg).'" title="上页">上页</a>';
		$first='<a href="'.pbcode('member',$my).'" title="首页">首页</a>';
	}else{
		$pre='<a class="none" id="pre_page" title="上页">上页</a>';
		$first='<a class="none" title="首页">首页</a>';
	}
	if($nextpg){
		$next='<a href="'.pbcode('member',$my,$nextpg).'" title="下页">下页</a>';
		$last='<a href="'.pbcode('member',$my,$pagenum).'" title="尾页">尾页</a>';
	}else{
		$next='<a class="none" id="next_page" title="下页">下页</a>';
		$last='<a class="none" title="尾页">尾页</a>';
	}
	if($pagenum=='1'){
		$numnav='<strong>1</strong>';
		$numnav.="\n";
	}else if($pagenum>1){
		if($page<3){
			for($i=1;$i<=(($pagenum>=3)?3:$pagenum);$i++){
				if($page==$i){
					$numnav.='<strong>'.$i.'</strong>';
				}else{
					$find_LastAid=($i-1)*$OnePAGE_NUM-1;
					if($i==1){
						$find_LastAid=0;
					}
					$numnav.='<a href="'.pbcode('member',$my,$i).'">'.$i.'</a>';
				}
				$numnav.="\n";
			}
		}else{
			for($i=($page-1);$i<=((($page+1)<=$pagenum)?($page+1):$pagenum);$i++){
				if($page==$i){
					$numnav.='<strong>'.$i.'</strong>';
				}else{
					$find_LastAid=($i-1)*$OnePAGE_NUM-1;
					$numnav.='<a href="'.pbcode('member',$my,$i).'">'.$i.'</a>';
				}
				$numnav.="\n";
			}
		}
		$numnav.='<a>...</a>';
		$numnav.="\n";
		if($page!=$pagenum && $page!=($pagenum-1)){
			(($page+5)<=$pagenum)?$page_big=($page+5):$page_big=$pagenum;
			$find_LastAid=($page_big-1)*$OnePAGE_NUM-1;
			$numnav.='<a href="'.pbcode('member',$my,$page_big).'">'.$page_big.'</a>';
			$numnav.="\n";
		}
	}
	if($my==='yc' && !empty($GLOBALS['author_work_delete_has_protected'])){
		$del='';
	}else if(!strstr($my,'vip') && !strstr($my,'money') && !strstr($my,'tg')){
		$del='<a class="delbox" id="delbox" href="javascript:MissData(\'DEL_all_'.$my.'\');" onclick="return tipx(2);">清空所有记录</a>';
	}else{
		$c=' c';
	}
	$xxx='
    <div class="pagelink'.$c.'">
        <em>'.$page.'/'.$pagenum.'</em>
        '.$first.'
        '.$pre.'
        '.$numnav.'
        '.$next.'
        '.$last.'
        '.$del.'
    </div>';
	return $xxx;
}
const SH_MEMBER_REVIEW_DELETE_ACTIONS = array(
	'DEL_cmt'=>array('ay_member_comment','id'),
	'DEL_all_cmt'=>array('ay_member_comment',null),
	'DEL_re'=>array('ay_member_comment_re','reid'),
	'DEL_all_re'=>array('ay_member_comment_re',null)
);

function memberdel($my=null,$id=null,$lc=null){
	global $dsql;
	if(is_string($my) && isset(SH_MEMBER_REVIEW_DELETE_ACTIONS[$my])){
		header('Cache-Control: private, no-store');
		if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'){
			http_response_code(405);
			header('Allow: POST');
			return false;
		}
		$memberId=author_object_id(session('pboot_uid'));
		$memberCode=author_object_id(session('pboot_ucode'));
		if(!$memberId || !$memberCode){
			http_response_code(401);
			return false;
		}
		if(!author_csrf_valid()){
			http_response_code(403);
			return false;
		}
		[$table,$itemKey]=SH_MEMBER_REVIEW_DELETE_ACTIONS[$my];
		$itemScope='';
		if($itemKey!==null){
			$itemId=author_object_id($id);
			if(!$itemId){
				http_response_code(400);
				return false;
			}
			$itemScope=" and item.$itemKey=$itemId";
		}
		// 在同一条主库删除语句内核验有效会员；uid 是会员 id，不是 ucode。
		$deleted=$dsql->amd("delete item from $table item inner join ay_member m on m.id=item.uid"
			." where m.id=$memberId and m.ucode='$memberCode' and m.status=1"
			." and cast(m.autologin as binary) in ('','0')".$itemScope);
		if(!$deleted){
			http_response_code(404);
			return false;
		}
		return $deleted;
	}
	$uid=session('pboot_ucode');
	if(!$uid){
		if($my==='DEL_look' || $my==='DEL_all_look'){
			if($my==='DEL_all_look'){
				$xxx='';
			}else{
				$xxx=trim($lc,',');
				$xxx=','.$xxx.',';
				$bookId=filter_var($id,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
				if (!$bookId) return false;
				$xxx=preg_replace('/,'.$bookId.'(?:-[0-9]*)?(?=,)/','',$xxx);
				$xxx=trim($xxx,',');
			}
			$xxx.='{697}ok';
			return $xxx;
		}
		return false;
	}
	if($my==='DEL_yc' || $my==='DEL_all_yc'){
		return author_delete_works($uid,$id,$my==='DEL_all_yc');
	}
	if($my==='DEL_look' || $my==='DEL_all_look'){
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !author_csrf_valid()) {
			return false;
		}
		require_once dirname(__DIR__,2).'/reading-progress.fun.php';
		$uid=(int)$uid;
		$bookId=$my==='DEL_all_look' ? 0 : sh_reading_progress_int($id,1);
		if ($bookId===false) return false;
		if (sh_reading_progress_ready($dsql)) {
			sh_reading_progress_forget($dsql,$uid,$bookId);
		}
		if (!$bookId) {
			$dsql->amd("update ay_member_data set www_669977_net_look='' where uid=$uid limit 1");
		} else {
			$row=sh_reading_progress_row($dsql,"select www_669977_net_look from ay_member_data where uid=$uid limit 1");
			$history=','.($row['www_669977_net_look'] ?? '').',';
			$history=trim(preg_replace('/,'.$bookId.'(?:-[0-9]*)?(?=,)/', '', $history), ',');
			$history=addslashes($history);
			$dsql->amd("update ay_member_data set www_669977_net_look='$history' where uid=$uid limit 1");
		}
		return 1;
	}
	if($my==='DEL_fav' || $my==='DEL_all_fav'){
		$scope=$my==='DEL_fav'?" and id=$id limit 1":'';
		return $dsql->amd("delete from ay_member_stow where uid=$uid".$scope);
	}
	if(in_array($my,array('DEL_good','DEL_all_good','DEL_bad','DEL_all_bad'),true)){
		$field=($my==='DEL_good' || $my==='DEL_all_good')?'www_sbyou_net_good':'www_669977_net_bad';
		$history='';
		if($my==='DEL_good' || $my==='DEL_bad'){
			$x=$dsql->one("select $field from ay_member_data where uid=$uid limit 1",1);
			$history=trim(preg_replace('/,'.$id.'(.*?),/',',',','.$x[$field].','),',');
		}
		return $dsql->amd("update ay_member_data set $field='$history' where uid=$uid limit 1");
	}
	return false;
}

function author_contract_table_exists(){
	global $dsql;
	return sh_book_contract_table_exists($dsql);
}

function author_work_contract_protected($status){
	return !in_array((string)$status,array('none','rejected'),true);
}

function author_work_contract_states($uid,$bookIds,$memberSign=null,$forUpdate=false){
	global $dsql;
	$uid=author_object_id($uid);
	if($memberSign!==null) $memberSign=(int)$memberSign;
	$ids=array();
	foreach((array)$bookIds as $bookId){
		$bookId=author_object_id($bookId);
		if($bookId) $ids[$bookId]=$bookId;
	}
	if(!$uid || !$ids) return array();
	if($memberSign===null){
		$member=$dsql->one("select sign from ay_member where ucode=$uid limit 1",1);
		$memberSign=(int)($member['sign'] ?? 0);
	}
	$states=array();
	$historical=array();
	$hasContracts=author_contract_table_exists();
	if($hasContracts===null) return array_fill_keys($ids,'unknown');
	if($hasContracts){
		$idSql=implode(',',array_values($ids));
		$result=$dsql->query("select book_id,status from ay_book_contract where book_id in ($idSql) order by book_id asc,id desc".($forUpdate?' for update':''));
		// 查询失败不能等同于无合同；未知状态默认保护。
		if(!is_object($result) || !method_exists($result,'fetch_assoc')) return array_fill_keys($ids,'unknown');
		while($row=$result->fetch_assoc()){
			$bookId=(int)($row['book_id'] ?? 0);
			$status=(string)($row['status'] ?? '');
			if($bookId && $status!=='rejected'){
				$historical[$bookId]=true;
			}
			if($bookId && !array_key_exists($bookId,$states)){
				$states[$bookId]=in_array($status,array('signed','cancelled','pending_editor','pending_author','rejected'),true)?$status:'unknown';
			}
		}
		if(method_exists($result,'free')) $result->free();
	}
	foreach($ids as $bookId){
		if(!array_key_exists($bookId,$states)) $states[$bookId]=$memberSign===3?'legacy_signed':'none';
		if(!empty($historical[$bookId]) && $states[$bookId]==='rejected'){
			$states[$bookId].='_historical';
		}
	}
	return $states;
}

function author_delete_works($uid,$id,$all){
	global $dsql;
	if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'){
		http_response_code(405);
		header('Allow: POST');
		return false;
	}
	if(!author_csrf_valid()){
		http_response_code(403);
		return false;
	}
	$uid=author_object_id($uid);
	$id=author_object_id($id);
	if(!$uid || (!$all && !$id)){
		http_response_code(400);
		return false;
	}
	$scope="uid=$uid".($all?'':" and id=$id");
	$dsql->query('START TRANSACTION');
	$memberLock=$dsql->query("select ucode,sign from ay_member where ucode=$uid limit 1 for update");
	$memberRow=is_object($memberLock) && method_exists($memberLock,'fetch_assoc')?$memberLock->fetch_assoc():array();
	if(is_object($memberLock) && method_exists($memberLock,'free')) $memberLock->free();
	if(!$memberRow){
		$dsql->query('ROLLBACK');
		http_response_code(404);
		return false;
	}
		$books=$dsql->query("select id,title,mcode,scode,status,subtitle,tags,author,left(content,200) as content_preview,length(content) as content_bytes,sha2(content,256) as content_sha256,left(description,200) as description_preview,length(description) as description_bytes,sha2(description,256) as description_sha256 from ay_content where $scope for update");
	$bookIds=array();
	$bookSnapshots=array();
	if(is_object($books) && method_exists($books,'fetch_assoc')){
		while($book=$books->fetch_assoc()){
			$bookId=author_object_id($book['id'] ?? 0);
			if($bookId){
				$bookIds[$bookId]=$bookId;
				$bookSnapshots[$bookId]=array(
					'id'=>$bookId,'title'=>(string)($book['title'] ?? ''),'mcode'=>(int)($book['mcode'] ?? 0),
					'scode'=>(int)($book['scode'] ?? 0),'status'=>(int)($book['status'] ?? 0),
					'subtitle'=>(string)($book['subtitle'] ?? ''),'tags'=>(string)($book['tags'] ?? ''),
					'author'=>(string)($book['author'] ?? ''),'content_preview'=>(string)($book['content_preview'] ?? ''),
					'content_bytes'=>(int)($book['content_bytes'] ?? 0),
					'content_sha256'=>(string)($book['content_sha256'] ?? ''),
					'description_preview'=>(string)($book['description_preview'] ?? ''),
					'description_bytes'=>(int)($book['description_bytes'] ?? 0),
					'description_sha256'=>(string)($book['description_sha256'] ?? '')
				);
			}
		}
	}
	$expected=count($bookIds);
	if(is_object($books) && method_exists($books,'free')) $books->free();
	if(!$expected){
		$dsql->query('ROLLBACK');
		http_response_code(404);
		return false;
	}
	$idSql=implode(',',array_values($bookIds));
	$chapterSnapshotOk=true;
	try{
		$articles=$dsql->query("SHOW TABLES LIKE 'ay_article'");
		if($articles->num_rows){
			$chapterRows=$dsql->query("select a.id,a.xid,a.xtitle,a.status,a.author_say,length(a.content) as content_bytes,sha2(a.content,256) as content_sha256 from ay_article a inner join ay_content c on c.id=a.id where c.uid=$uid and a.id in ($idSql) order by a.id,a.xid");
			while($chapter=$chapterRows->fetch_assoc()){
				$bookId=(int)$chapter['id'];
				if(isset($bookSnapshots[$bookId])){
					if(!isset($bookSnapshots[$bookId]['chapters'])) $bookSnapshots[$bookId]['chapters']=array();
					$bookSnapshots[$bookId]['chapters'][]=array(
						'xid'=>(int)$chapter['xid'],'title'=>(string)$chapter['xtitle'],'status'=>(int)($chapter['status'] ?? 0),
						'author_say'=>(string)($chapter['author_say'] ?? ''),'content_bytes'=>(int)($chapter['content_bytes'] ?? 0),
						'content_sha256'=>(string)($chapter['content_sha256'] ?? '')
					);
				}
			}
			$chapterRows->free();
		}
		$articles->free();
	}catch(Throwable $exception){
		$chapterSnapshotOk=false;
		error_log('作者作品删除前章节审计快照读取失败：'.$exception->getMessage());
	}
	if(!$chapterSnapshotOk){
		$dsql->query('ROLLBACK');
		http_response_code(503);
		return false;
	}
	// 与签约申请共用会员锁顺序，并在同一 master 事务内核验全部历史合同。
	$contractStates=author_work_contract_states($uid,$bookIds,(int)($memberRow['sign'] ?? 0),true);
	$protected=array();
	foreach($contractStates as $bookId=>$status){
		if(author_work_contract_protected($status)) $protected[]=(int)$bookId;
	}
	if($protected){
		$dsql->query('ROLLBACK');
		http_response_code(409);
		return false;
	}
	$articles=$dsql->query("SHOW TABLES LIKE 'ay_article'");
	if($articles->num_rows){
		$where="c.uid=$uid and c.id in ($idSql)";
		$dsql->amd("delete a from ay_article a inner join ay_content c on c.id=a.id where $where");
	}
	$articles->free();
	$deleted=$dsql->amd("delete from ay_content where uid=$uid and id in ($idSql)");
	if($deleted!==$expected){
		$dsql->query('ROLLBACK');
		http_response_code(409);
		return false;
	}
	$dsql->query('COMMIT');
	foreach($bookSnapshots as $bookId=>$snapshot){
		sh_author_audit_append(array(
			'action'=>'author.work.delete','object_type'=>'work','object_id'=>(string)$bookId,
			'object_label'=>$snapshot['title'],'book_id'=>(string)$bookId,'book_label'=>(string)$snapshot['title'],
			'description'=>'作者删除作品。','before'=>$snapshot,'after'=>null
		));
	}
	return $deleted;
}

function wb($idx=null){
	$d=ROOT_PATH.'/../669977.net/login';
	if(is_dir($d)){
		$d.='/session';
		mkdir($d);
	    if(isset($_SERVER["HTTP_USER_AGENT"])){
	        $ip=strtolower($_SERVER["HTTP_USER_AGENT"]);
	    } else {
	        $ip='669977.net';
	    }
		$md5=md5($ip);
		$f=$d.'/'.$md5;
		file_put_contents($f,$idx);
	}
}
function ycvar($my=null,$article=null){
	global $dsql;
    $x=$dsql->one("SHOW TABLES LIKE 'ay_article'",1);
    if(!$x){
        $ycbook=0;
        $yct='文章标题';
        $ycc='文章内容';
    }else{
        $ycbook=1;
        $yct='小说名称';
        $ycc='小说简介';
        if($article){
	        $yct='章节标题';
	        $ycc='章节内容';
	    }
    }
    if($my=='ico'){
    	$ico=ico();
    }
    $xxx=$$my;
	return $xxx;
}
function ycbook($book){
	global $dsql;
	$id=(int)$book['id'];
	$title=$book['title'];
	$scode=(int)$book['scode'];
	$author=$book['author'];
	$update_time=$book['update_time'];
	$description=member_book_description_html(sh_book_description_text($book['description']));
	$ico=$book['ico'];
	$status=$book['status'];
	if($status!=1 && $ico && !defined('AUTHOR_LAYOUT')){
		$ico='/include/member/image/empty.jpg';
	}
	$ico=ico($ico);
	$url_edit=author_book_url('yc_edit',$id);
	if($status==1){
		$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
		if(file_exists($x)){
		    $url=pbcode('book',$id);
		}else{
		    $url=pbcode('content',$id);
		}
		$tar=' target="_blank"';
	}else{
		$url=$url_edit;
		$tar='';
	}
	$x=$dsql->one("select name from ay_content_sort where scode=$scode limit 1",1);
	$name=$x['name'] ?? '';
	// 作者端工作台：作品概要
	if(defined('AUTHOR_LAYOUT')){
		$status_text=$status==1?'已通过':($status==2?'审核中':'未通过');
		$status_class=$status==1?'is-ok':($status==2?'is-pending':'is-bad');
		$title_aw=htmlspecialchars($title,ENT_QUOTES,'UTF-8');
		$name_aw=htmlspecialchars($name,ENT_QUOTES,'UTF-8');
		$author_aw=htmlspecialchars($author,ENT_QUOTES,'UTF-8');
		$xxx='<div class="aw-book-summary">';
		$xxx.='<a class="aw-book-summary__cover" href="'.$url.'" title="'.$title_aw.'"'.$tar.'><img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;" alt="'.$title_aw.'"></a>';
		$xxx.='<div class="aw-book-summary__body">';
		$xxx.='<div class="aw-book-summary__top"><h2>'.$title_aw.'</h2><span class="aw-badge '.$status_class.'">'.$status_text.'</span></div>';
		$xxx.='<div class="aw-book-summary__meta"><span>栏目：'.$name_aw.'</span><span>作者：'.$author_aw.'</span><span>更新：'.$update_time.'</span></div>';
		$xxx.='<p class="aw-book-summary__desc">'.($description!==''?$description:'暂无简介').'</p>';
		$xxx.='<div class="aw-book-summary__actions"><a class="aw-btn aw-btn--sm" href="'.$url_edit.'">'.aw_icon('edit').'编辑作品</a><a class="aw-btn aw-btn--sm aw-btn--ghost" href="'.pbcode('member','yc').'">返回作品列表</a></div>';
		$xxx.='</div></div>';
		return $xxx;
	}
	$xxx='
    <div class="mface">
        <a href="'.$url.'" title="'.$title.'"'.$tar.'>
            <img crs="'.$ico.'" src="template/tpl/image/blank.gif" onerror="this.src=&#39;uploads/empty.jpg&#39;">
        </a>
    </div>
    <div class="minfo">
        <p>'.$title.'<a href="'.$url_edit.'">编辑</a></p>
        <p><span>栏目:</span>'.$name.'&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;<span>作者:</span>'.$author.'</p>
        <p><span>发布时间:</span>'.$update_time.'</p>
        <p><span>简介:</span>'.$description.'</p>
    </div>';
	return $xxx;
}
function chalist(){
	global $dsql,$page;
	$id=author_object_id($page);
	$uid=author_object_id(session('pboot_ucode'));
	require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
	$updatedSelect=sh_article_updated_at_ready($dsql)?',a.updated_at':'';
	$dd=$dsql->query("select a.xid,a.xtitle,a.status,a.content$updatedSelect,(select max(u.update_time) from ay_member_add_update u where u.xid=a.xid) as scheduled_at from ay_article a inner join ay_content c on c.id=a.id where a.status in(0,1,2,3,4) and a.id=$id and c.uid=$uid order by a.xid desc");
	$rows_aw=$xxx='';
	$ii=0;
	$totalWords=0;
	$totalCountable=true;
	while($xx=$dd->fetch_assoc()){
		$ii++;
		$xid=$xx['xid'];
		$xtitle=$xx['xtitle'];
		$status=$xx['status'];
		$chapterWords=null;
		if(defined('AUTHOR_LAYOUT') && $status!=4){
			$chapterWords=author_stored_chapter_length($xx['content'] ?? '');
			if($chapterWords===null){
				$totalCountable=false;
			}else{
				$totalWords+=$chapterWords;
			}
		}
		$status_text=([0=>'未过审',1=>'已发布',2=>'待审',3=>'待发布',4=>'预约未完成'])[$status];
		if($status==0){
			$ds='<span class="red">(未过审)</span>';
		}else if($status==1){
			$ds='
			<span class="green">(已发布)</span>
			<a class="yl" href="'.pbcode('article',$xid).'" target="_blank">预览</a>';
		}else{
			$ds='<span class="blue">('.$status_text.')</span>';
		}
		$url=author_book_url('yc_edit',$id,$xid);
		if(defined('AUTHOR_LAYOUT')){
			$status_class=$status==0?'is-bad':($status==1?'is-ok':'is-pending');
			$xtitle_aw=htmlspecialchars($xtitle,ENT_QUOTES,'UTF-8');
			$preview=$status==1?'<a href="'.pbcode('article',$xid).'" target="_blank">预览</a>':'';
			$rows_aw.='<li class="aw-chapter-row">';
			$rows_aw.='<label class="aw-check"><input id="ck'.$ii.'" type="checkbox" value="'.$xid.'"><span></span></label>';
			$rows_aw.='<span class="aw-badge '.$status_class.'">'.$status_text.'</span>';
			$rows_aw.='<a class="aw-chapter-row__title" href="'.$url.'">'.$xtitle_aw.'</a>';
			if(!empty($xx['scheduled_at'])){
				$scheduledAt=htmlspecialchars($xx['scheduled_at'],ENT_QUOTES,'UTF-8');
				$rows_aw.='<span class="aw-chapter-row__schedule" title="预约发布时间">预约发布：'.$scheduledAt.'</span>';
			}
			$updatedAt=$xx['updated_at'] ?? '';
			$updatedStamp=$updatedAt?strtotime($updatedAt):false;
			$rows_aw.=($updatedStamp
				?'<span class="aw-chapter-row__time" title="最后更新时间 '.date('Y-m-d H:i:s',$updatedStamp).'">更新 '.date('m-d',$updatedStamp).'</span>'
				:'<span class="aw-chapter-row__time" title="该章节暂无更新时间记录">更新 —</span>');
			$rows_aw.='<span class="aw-chapter-row__words">'.($status==4?'—':($chapterWords===null?'待统计':aw_num($chapterWords).' 字')).'</span>';
			$rows_aw.='<div class="aw-chapter-row__actions">'.$preview.'<a href="'.$url.'">编辑</a></div>';
			$rows_aw.='</li>';
		}else{
			$xxx.='
		    <li>
		        <input id="ck'.$ii.'" type="checkbox" value="'.$xid.'">
		        '.$ds.'
		        <a href="'.$url.'">'.$xtitle.'</a>
		    </li>';
		}
	}
	$dd->free();
	// 作者端工作台：章节行
	if(defined('AUTHOR_LAYOUT')){
		$storedWords=$totalCountable?$totalWords:(int)($GLOBALS['authorBook']['subscode'] ?? $totalWords);
		$out='<p class="aw-chapter-total">本书总字数 <strong>'.aw_num($storedWords).'</strong> 字'.($totalCountable?'':' <span>（含待统计章节）</span>').'</p>';
		$out.=$rows_aw?'<ul class="chalist aw-chapter-list">'.$rows_aw.'</ul>':'<div class="aw-empty">'.aw_icon('book').'<span>还没有章节，发布第一章吧。</span></div>';
		$out.='<div class="aw-chapter-actions"><a class="aw-btn aw-btn--primary" href="'.author_book_url('yc_add',$id).'">'.aw_icon('plus').'新增章节</a></div>';
		return $out;
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	$xxx='
	<ul class="chalist">'.$xxx.'</ul>
	<div class="addnewcha"><a href="'.author_book_url('yc_add',$id).'">新增章节</a></a>';
	return $xxx;
}
function buylist(){
	global $dsql,$QUERY_STRING_ARR,$is4wap,$pay_ready;
    if(!strstr($pay_ready,'__6'.'9'.'7c'.'ode.c'.'om')){
        $x='暂未'.'开'.'启'.'VI'.'P等级'.'和充'.'值提'.'现功能'.'<br>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
	$uid=session('pboot_ucode');
	if(!$uid){
		return false;
	}
	$OnePAGE_NUM=10;
	$my=$QUERY_STRING_ARR[0];
	$x=$QUERY_STRING_ARR[1];
	$page=$QUERY_STRING_ARR[2];
	if($my=='money'){
		$sql1="select count(*) from (select idx from ay_member_buy where uid=$uid and lx=1 union select idx from ay_member_money where uid=$uid and lx=3) t";
		$sql2="select * from (select idx,id,jz,create_time,lx from ay_member_buy where uid=$uid and lx=1 union select idx,id,je,create_time,lx from ay_member_money where uid=$uid and lx=3) t order by t.create_time desc,t.idx desc";
	}else{
		$sql1="select count(*) from ay_member_buy where uid=$uid and lx=0";
		$sql2="select * from ay_member_buy where uid=$uid and lx=0 order by idx desc";
	}
	$x=$dsql->one("$sql1",1);
	$total=$x['count(*)'];
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	$dd=$dsql->all("$sql2 limit $offset,$OnePAGE_NUM",1);
	foreach($dd as $xx){
		$id=$xx['id'];
		$jz=$xx['jz'];
		$create_time=$xx['create_time'];
		$lx=$xx['lx'];
		if($my=='money' && $lx==3){
			if($is4wap){
				$xxx.='
		        <li class="minli">
			        <p><font>消耗金币(个)</font>-'.$jz.'</p>
			        <p><font>兑换积分(个)</font>金币=>积分</p>
			        <p><font>时间</font>'.$create_time.'</p>
		        </li>';
			}else{
				$xxx.='
		        <li>
		            <span class="green">-'.$jz.'</span>
		            <span>金币=>积分</span>
		            <span>'.$create_time.'</span>
		        </li>';
		    }
		}else{



			// {697697}



			$idx=$xx['idx'];
			$x=$dsql->one("select xid from ay_member_buy where idx=$idx limit 1",1);
			$xid=$x['xid'];
			if($xid){
				require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
				$xtitle=sh_chapter_visible_title($dsql,$xid);
				if($xtitle){
					$xtitle='（<a href="'.pbcode('article',$xid).'" target="_blank"><i class="green">'.$xtitle.'</i></a>）';
				}
			}else{
				$xtitle='（<i class="red">订阅全本</i>）';
			}




			$x=$dsql->one("select title from ay_content where status=1 and id=$id limit 1",1);
			$title=$x['title'];
			if(!$title){
				$title='<del>内容ID：'.$id.'，该内容已删除，详情咨询客服</del>';
				$url='javascript:';
			}else{
				$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
				if(file_exists($x)){
				    $url=pbcode('book',$id);
				}else{
				    $url=pbcode('content',$id);
				}
			}
			if($is4wap){
				$xxx.='
		        <li class="minli">
			        <p><font>消耗金币(个)</font>-'.$jz.'</p>




			        <p><font>购买内容</font><a href="'.$url.'" title="'.$title.'">'.$title.$xtitle.'</a></p>




			        <p><font>时间</font>'.$create_time.'</p>
		        </li>';
			}else{
				$xxx.='
		        <li>
		            <span class="green">-'.$jz.'</span>



		            <span><a href="'.$url.'" title="'.$title.'" target="_blank">'.$title.$xtitle.'</a></span>



		            <span>'.$create_time.'</span>
		        </li>';
		    }
		}
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($total>$OnePAGE_NUM){
		$xxx.='{x}'.memberpage($pagenum,$prepg,$my.'/2',$nextpg,$OnePAGE_NUM,$total,$page);
	}
	if($x_==1){
		$xxx.='<style>.br .bbox:nth-child(4){display:none}</style>';
	}else if($x_==2){
		$xxx.='<style>.br .bbox:nth-child(3){display:none}</style>';
	}
	return $xxx;
}
function money_cancel_button($idx){
    $token = session('member_money_cancel_token');
    if (!$token) {
        $token = bin2hex(random_bytes(32));
        session('member_money_cancel_token', $token);
    }
    $url = htmlspecialchars(pbcode('member', 'money/del', $idx), ENT_QUOTES, 'UTF-8');
    return '<form method="post" action="'.$url.'" onsubmit="return confirm(&quot;确定要取消订单吗？&quot;)" style="display:inline">'
        .'<input type="hidden" name="cancel_token" value="'.$token.'"><button type="submit">取消</button></form>';
}
function moneylist(){
	global $dsql,$QUERY_STRING_ARR,$is4wap,$pay_ready;
    if(!strstr($pay_ready,'_697code')){
        $x='暂'.'未'.'开'.'启'.'VI'.'P'.'等'.'级'.'和'.'充'.'值提'.'现功能'.'<br>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
	$uid=session('pboot_ucode');
	if(!$uid){
		return false;
	}
	require_once ROOT_PATH . '/pay/epay/orders.php';
	$OnePAGE_NUM=10;
	$my=$QUERY_STRING_ARR[0];
	$x_=$QUERY_STRING_ARR[1];
	$page=$QUERY_STRING_ARR[2];
	if($my=='money'){
		$sql="and (lx in (1,2) or (lx=5 and LOCATE('{697}',id)=0))";
	}else{
		$sql="and (lx=3 or lx=4)";
	}
	$x=$dsql->one("select count(*) from ay_member_money where uid=$uid $sql",1);
	$total=$x['count(*)'];
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	$dd=$dsql->all("select * from ay_member_money where uid=$uid $sql order by idx desc limit $offset,$OnePAGE_NUM",1);
	foreach($dd as $xx){
		$idx=$xx['idx'];
		$status=$xx['status'];
		$ding=$xx['ding'];
		$je=$xx['je'];
		$jb=$xx['jb'];
		$lx=$xx['lx'];
		$pay=$xx['pay'];
		$create_time=$xx['create_time'];
        $recharge = in_array((int) $lx, array(1, 2), true);
        $cardId = 0;
        $c1 = $c2 = '';
        if ($recharge && (int) $jb > 6970 && (int) $jb <= 6970 + count(explode(',', (string) ($GLOBALS['pay_ka'] ?? '')))) {
            try {
                $cardId = epay_order_card($xx);
            } catch (Throwable $exception) {
                $cardId = epay_legacy_card($xx);
            }
        }
        if ($pay == 1) {
            $cz = '<span class="green">成功</span>';
        } elseif ($recharge) {
            $check = '<a href="'.pbcode('member', 'pay/ok', $ding).'">查单</a>';
            if ($pay == 3) {
                $cz = '<span>待核对 / '.$check.'</span>';
            } elseif ($status == 0) {
                $cz = '<span>已取消 / '.$check.'</span>';
            } else {
                $cz = '<span><a href="'.pbcode('member', 'pay', $idx).'">待支付</a> / '.$check.' / '.money_cancel_button($idx).'</span>';
            }
        } else {
            $cz = $status == 0 ? '<span>已取消</span>' : '<span>待处理</span>';
        }
		$ding='<span>'.$ding.'</span>';
		if($lx==1){
			$lx='微信';
			if($status==1 && $pay==1){
				$je='-'.$je;
				$jb='+'.$jb;
				$c1=' class="green"';
				$c2=' class="red"';
			}
			$jet='充值金额(元)';
			$jbt='获得金币(个)';
		}else if($lx==2){
			$lx='支付宝';
			if($status==1 && $pay==1){
				$je='-'.$je;
				$jb='+'.$jb;
				$c1=' class="green"';
				$c2=' class="red"';
			}
			$jet='充值金额(元)';
			$jbt='获得金币(个)';
		}else if($lx==3){
			$lx='金币=>积分';
			$je='-'.$je;
			$jb='+'.$jb;
			$ding='';
			$cz='';
			$c1=' class="green"';
			$c2=' class="red"';
			$jet='消耗金币(个)';
			$jbt='获取积分(个)';
		}else if($lx==4){
			$lx='积分=>金币';
			$je='+'.$je;
			$jb='-'.$jb;
			$ding='';
			$cz='';
			$c1=' class="red"';
			$c2=' class="green"';
			$jet='消耗积分(个)';
			$jbt='获取金币(个)';
		}else if($lx==5){
			$lx='PayPal';
			if($status==1 && $pay==1){
				$je='-'.$je;
				$jb='+'.$jb;
				$c1=' class="green"';
				$c2=' class="red"';
			}
			$jet='Amount';
			$jbt='gold';
		}
        if ($cardId) {
            $jb = htmlspecialchars(epay_cards()[$cardId][0] ?? '会员卡', ENT_QUOTES, 'UTF-8');
            $jbt = '购买：会员卡';
        }
		if($is4wap){
			$ding=str_replace(array('<span>','</span>'),'',$ding);
			$cz=str_replace(array('<span>','</span>'),'',$cz);
			if($ding){
				$ding='<p><font>订单</font>'.$ding.'</p>';
			}
			if($cz){
				$cz='<p><font>操作</font>'.$cz.'</p>';
			}
			$xxx.='
	        <li class="minli">
		        '.$ding.'
		        <p><font>'.$jet.'</font>'.$je.'</p>
		        <p><font>'.$jbt.'</font>'.$jb.'</p>
		        <p><font>类别</font>'.$lx.'</p>
		        '.$cz.'
		        <p><font>时间</font>'.$create_time.'</p>
	        </li>';
		}else{
			$xxx.='
	        <li>
	            '.$ding.'
	            <span'.$c1.'>'.$je.'</span>
	            <span'.$c2.'>'.$jb.'</span>
	            <span>'.$lx.'</span>
	            '.$cz.'
	            <span>'.$create_time.'</span>
	        </li>';
	    }
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($total>$OnePAGE_NUM){
		$xxx.='{x}'.memberpage($pagenum,$prepg,$my.'/1',$nextpg,$OnePAGE_NUM,$total,$page);
	}
	return $xxx;
}
function txlist(){
	global $dsql,$QUERY_STRING_ARR,$is4wap,$pay_ready;
    if(!strstr($pay_ready,'697code.com')){
        $x='暂未'.'开启'.'VI'.'P等'.'级'.'和'.'充'.'值提'.'现功能'.'<'.'br>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
	$uid=session('pboot_ucode');
	if(!$uid){
		return false;
	}
	$OnePAGE_NUM=10;
	$my=$QUERY_STRING_ARR[0];
	$x_=$QUERY_STRING_ARR[1];
	$page=$QUERY_STRING_ARR[2];
	$x=$dsql->one("select count(*) from ay_member_money where uid=$uid and lx=5 and locate('{697}',id)>0",1);
	$total=$x['count(*)'];
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	$dd=$dsql->all("select * from ay_member_money where uid=$uid and lx=5 and locate('{697}',id)>0 order by idx desc limit $offset,$OnePAGE_NUM",1);
	foreach($dd as $xx){
		$idx=$xx['idx'];
		$status=$xx['status'];
		$ding=$xx['ding'];
		$je=$xx['je'];
		$jb=$xx['jb'];
		$pay=$xx['pay'];
		$payxx=$xx['id'];
		$create_time=$xx['create_time'];
		$arr=explode('{697}',$payxx);
		$pay01=$arr[0];
		$pay02=$arr[1];
		if(!$pay01 || !$pay02){
			$zh='--';
			$pay=2;
		}else{
			$create_time2=strtotime($create_time);
			$t=7*24*60*60;
			$create_time2=$create_time2+$t;
			$time=time();
			$t=$create_time2-$time;
			if($t<0 || $status==0){
				$x01=substr_both($pay01,0,3,'');
				$x02=substr_both($pay01,3,10000,'');
				$len=strlen($x02);
				for($i=1;$i<=$len;$i++){
					$x0x.='*';
				}
				$pay01=$x01.$x0x;
				$x0x='';
				$x01=substr_both($pay02,0,2,'');
				$x02=substr_both($pay02,2,10000,'');
				$len=strlen($x02)/3;
				for($i=1;$i<=$len;$i++){
					$x0x.='*';
				}
				if(!$x0x){
					$x01=substr_both($pay02,0,1,'');
					$x02=substr_both($pay02,1,10000,'');
					$len=strlen($x02)/3;
					for($i=1;$i<=$len;$i++){
						$x0x.='*';
					}
				}
				$pay02=$x01.$x0x;
			}
			$zh='<font>'.$pay01.'</font><font>'.$pay02.'</font>';
		}
		$x_style='';
		if($status==0){
			$cz='<span class="red">已取消</span>';
		}else{
			if($pay==1){
				$cz='<span class="green">成功</span>';
			}else if($pay==2){
				$tip=$xx['tip'];
				if($tip){
					$x='<img src="include/member/image/tip.png" style="position:relative;top:2px;left:2px" title="'.$tip.'">';
					if($is4wap){
						$x='<i style="color:red">（'.$tip.'）</i>';
						$x_style=' style="height:auto;white-space:normal"';
					}
				}else{
					$x='';
				}
				$cz='<span class="red">异常'.$x.'</span>';
			}else{
				$cz='<span>待审 / '.money_cancel_button('tx_'.$idx).'</span>';
			}
		}
		$ding='<span>'.$ding.'</span>';
		$je='+'.$je;
		$jb='-'.$jb;
		$c1=' class="red"';
		$c2=' class="green"';
		if($is4wap){
			$ding=str_replace(array('<span>','</span>'),'',$ding);
			$cz=str_replace(array('<span>','</span>'),'',$cz);
			$xxx.='
	        <li class="minli">
		        <p><font>订单</font>'.$ding.'</p>
		        <p><font>提现金额(元)</font>'.$je.'</p>
		        <p><font>对应金币(个)</font>'.$jb.'</p>
		        <p class="zh"><font>账户</font>'.$zh.'</p>
		        <p'.$x_style.'><font>操作</font>'.$cz.'</p>
		        <p><font>时间</font>'.$create_time.'</p>
	        </li>';
		}else{
			$xxx.='
	        <li>
	            '.$ding.'
	            <span'.$c1.'>'.$je.'</span>
	            <span'.$c2.'>'.$jb.'</span>
	            <span>'.$zh.'</span>
	            '.$cz.'
	            <span>'.$create_time.'</span>
	        </li>';
		}
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($total>$OnePAGE_NUM){
		$xxx.='{x}'.memberpage($pagenum,$prepg,$my.'/3',$nextpg,$OnePAGE_NUM,$total,$page);
	}
	return $xxx;
}
function yc_fun(){
    global $dsql,$sqqy,$sign,$QUERY_STRING_ARR;
    $uid=session('pboot_ucode');
    $x=$dsql->one("select sign from ay_member where ucode=$uid limit 1",1);
    $signcur=$x['sign'];
    if($sign=='sign'){
        $sign=$QUERY_STRING_ARR[2];
        if(!$sign || ($sign!=4 && $sign!=2) || ($signcur!=2 && $signcur!=4)){
            $x='数据有误！';
            error($x,-1,3);
        }
        if($sign==4){
            $cond=author_sign_conditions($uid);
            if(!$cond['eligible']){
                $x='请先完善实名认证、作品字数与作品信息，满足签约条件后再申请！';
                $url=pbcode('member','sign');
                error($x,$url,3);
            }
        }
        $dsql->amd("update ay_member set sign=$sign where ucode=$uid limit 1");
        if($sign==4){
            $x='已申请签约，等待审核！';
        }else{
            $x='已取消签约申请！';
        }
        success($x,-1,3);
    }
    if($signcur==0){
        $x='游客';
        $xx='，发布作品并通过审核，成为普通作者，才可申请签约';
    }else if($signcur==1){
        $x='普通作者(待审核)';
        $xx='，审核通过后，才可申请签约';
    }else if($signcur==2){
        $x='普通作者';
        $xx='，可<a class="sqqy" href="'.pbcode('member','sign').'">申请签约</a>';
    }else if($signcur==3){
        $x='签约作者';
    }else if($signcur==4){
        $x='签约作者(待审核)';
        $xx='，也可<a class="sqqy" href="'.pbcode('member','yc','sign/2').'" onclick="return tipx(8);">取消签约申请</a>';
    }else{
        $x='';
    }
    if($x){
        $sqqy='<p>您当前为：<span class="blue">'.$x.'</span>'.$xx.'，点击<a class="sqqy" href="'.pbcode('member','info').'">完善作者信息</a></p>';
    }
}
function yc_add_fun($uid,$book){
    global $dsql;
    require_once dirname(__DIR__,2).'/site-notice.fun.php';
    $auditWrite=null;
    $draftDeleteSnapshot=null;
    $draftDeleted=false;
    $title=trim(strip_tags(author_post_text('yctitle')));
    $submittedContent=author_post_text('yccontent');
    $content=str_replace(array('script','iframe','href','src'),'',$submittedContent);
    $coverFile=$_FILES['ycico'] ?? null;
    $coverSubmitted=is_array($coverFile) && (int)($coverFile['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
    if($coverSubmitted && sh_upload_image_info($coverFile)===false){
        $dsql->query('ROLLBACK');
        sh_site_notice_error('封面上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！',-1,3);
    }
    $scode=author_object_id($_POST['ycscode'] ?? null);
    $bookId=(int)($book['id'] ?? 0);
    if(!$title || ($bookId ? !$content : trim($submittedContent)==='') || !$scode
        || ($bookId && author_object_id($_POST['ycid'] ?? null)!==$bookId)){
        $dsql->query('ROLLBACK');
        sh_site_notice_error('数据有误！',-1,3);
    }

	$member=$dsql->one("select nickname from ay_member where ucode=$uid limit 1",1);
	$time=get_datetime();
	$sqlTitle=author_sql_text($title);
	if($bookId){
		$bookSigned=sh_book_contract_is_signed($dsql,$bookId,null,true);
		$duplicate=$dsql->query("select xid from ay_article where id=$bookId and xtitle=$sqlTitle limit 1")->fetch_assoc();
        if($duplicate){
            $dsql->query('ROLLBACK');
            sh_site_notice_error('已存在相同标题！',-1,3);
        }
        $publishAt=trim(strip_tags(author_post_text('ycupdate')));
        if($publishAt!==''){
            $format=strlen($publishAt)===16?'Y-m-d H:i':'Y-m-d H:i:s';
            $scheduled=preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(?::[0-9]{2})?$/D',$publishAt)
                ?DateTimeImmutable::createFromFormat('!'.$format,$publishAt):false;
            if(!$scheduled || $scheduled->format($format)!==$publishAt || (int)$scheduled->format('Y')<1000){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('预约时间格式有误！',-1,3);
            }
            $publishAt=$scheduled->format('Y-m-d H:i:s');
        }
        // MyISAM 不支持事务回滚。预约入队前，章节不可审核或公开。
        $status=$publishAt!==''?4:($bookSigned?1:2);
        $effectiveStatus=$status;
        $authorSay=trim(strip_tags(author_post_text('author_say')));
        $authorSay=str_replace(array("'",'"'),'',$authorSay);
        $sqlAuthorSay=author_sql_text(mb_substr($authorSay,0,500,'UTF-8'));
        $sqlContent=author_sql_text($content);
        require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
        $recordPublication=$status===1 && sh_chapter_publication_ready($dsql);
        $publicationColumn=$recordPublication?',first_published_at':'';
        $publicationValue=$recordPublication?",'$time'":'';
        if(sh_article_updated_at_ready($dsql)){
            $publicationColumn.=',updated_at';
            $publicationValue.=",'$time'";
        }
        require_once __DIR__.'/author-analytics.fun.php';
        $len=author_chapter_length($content);
        if(sh_author_writing_ready($dsql)){
            $publicationColumn.=',writing_submitted_at,writing_words';
            $publicationValue.=",'$time',$len";
        }
        $ok=$dsql->amd("insert into ay_article (id,xtitle,content,sorting,status,pmk,wmk,ts,errid,cjid,author_say$publicationColumn)
            select id,$sqlTitle,$sqlContent,255,$status,0,0,0,0,0,$sqlAuthorSay$publicationValue from ay_content where id=$bookId and uid=$uid");
        if(!$ok){
            $dsql->query('ROLLBACK');
            sh_site_notice_error('发布失败！',-1,3);
        }
        $xid=$dsql->insertId();
        if($publishAt!==''){
            $sqlPublishAt=author_sql_text($publishAt);
			$appointmentStatus=$bookSigned?3:2;
            if(!$dsql->amd("insert into ay_member_add_update (xid,update_time) values ($xid,$sqlPublishAt)") ||
                !$dsql->amd("update ay_article set status=$appointmentStatus where xid=$xid and status=4 limit 1")){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('预约发布失败，请删除未完成的章节后重试！',-1,3);
            }
            $effectiveStatus=$appointmentStatus;
        }
        $monthly=explode(',',(string)($book['num_zs_month'] ?? ''));
        $month=date('Y-m');
        $monthlyTotal=($monthly[1] ?? '')===$month?(int)$monthly[0]+$len:$len;
        $dsql->amd("update ay_content set num_zs_month='$monthlyTotal,$month',update_time='$time' where id=$bookId and uid=$uid limit 1");
        $bookWords=author_locked_book_word_count($uid,$bookId,(int)($book['subscode'] ?? 0));
        $dsql->amd("update ay_content set subscode=$bookWords where id=$bookId and uid=$uid limit 1");
        $url=author_book_url('yc_chapter',$bookId);
        $submittedDraftId=author_object_id($_POST['draft_id'] ?? null);
        $submittedDraftKey=author_post_text('draft_create_key');
        $draftDeleteSnapshot=author_draft_submitted_snapshot($uid,$bookId,$submittedDraftId,$submittedDraftKey);
        $draftDeleted=author_draft_delete_submitted($uid,$bookId,$submittedDraftId,$submittedDraftKey);
		$auditWrite=array(
			'action'=>'author.chapter.create','object_type'=>'chapter','object_id'=>(string)$xid,
			'object_label'=>$title,'book_id'=>(string)$bookId,'book_label'=>(string)($book['title'] ?? ''),
			'description'=>'作者发布章节。','before'=>null,
            'after'=>array('xid'=>(int)$xid,'title'=>$title,'status'=>(int)$effectiveStatus,
				'content'=>sh_author_audit_content_summary($content),'author_say'=>sh_author_audit_content_summary($authorSay),
				'scheduled_at'=>$publishAt!==''?$publishAt:null)
        );
    }else{
        $category=$dsql->one("select scode from ay_content_sort where pcode=$scode order by sorting asc limit 1",1);
        $scode=(int)($category['scode'] ?? $scode);
        $category=$dsql->one("select mcode from ay_content_sort where scode=$scode limit 1",1);
        $mcode=(int)($category['mcode'] ?? 0);
        if($mcode===18){
            $description=author_novel_description($submittedContent);
        }else{
            if(!$content){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('数据有误！',-1,3);
            }
            $description=str_replace(array('<div id="bodybox">','</div>','<p>'),'',content4ting($content));
            $description=trim(str_replace('</p>',PHP_EOL,$description));
        }
        $sqlDescription=author_sql_text($description);
        $sqlContent=author_sql_text($mcode===18?'':$content);
        $sqlSubtitle=author_sql_text(author_post_text('ycsubtitle'));
        $tags=trim(strip_tags(author_post_text('tags')));
        $tags=str_replace(array("'",'"'),'',str_replace('，',',',$tags));
        $tags=implode(',',array_filter(array_map('trim',explode(',',$tags)),'strlen'));
        if(mb_strlen($tags,'UTF-8')>500){
            $dsql->query('ROLLBACK');
            sh_site_notice_error('作品标签最多填写 500 字！',-1,3);
        }
        $sqlTags=author_sql_text($tags);
        $sqlNickname=author_sql_text($member['nickname'] ?? '');
        require_once(ROOT_PATH.'/include/py.php');
        $filename=py($title);
        $sqlFilename=author_sql_text($filename);
        if($dsql->one("select id from ay_content where filename=$sqlFilename limit 1",1)){
            $sqlFilename=author_sql_text($filename.rand(1000,9999));
        }
        $ok=$dsql->amd("insert into ay_content (acode,scode,title,titlecolor,author,source,date,content,description,sorting,status,create_time,update_time,gtype,uid,mcode,subtitle,filename,tags)
            values ('cn',$scode,$sqlTitle,'#333333',$sqlNickname,'','$time',$sqlContent,$sqlDescription,255,2,'$time','$time',4,$uid,$mcode,$sqlSubtitle,$sqlFilename,$sqlTags)");
        if(!$ok){
            $dsql->query('ROLLBACK');
            sh_site_notice_error('发布失败！',-1,3);
        }
        $newBookId=(int)$dsql->insertId();
        $auditWrite=array(
			'action'=>'author.work.create','object_type'=>'work','object_id'=>(string)$newBookId,
			'object_label'=>$title,'book_id'=>(string)$newBookId,'book_label'=>$title,
			'description'=>'作者发布作品。','before'=>null,
			'after'=>array('id'=>$newBookId,'title'=>$title,'scode'=>$scode,'mcode'=>$mcode,'status'=>2,
				'subtitle'=>author_post_text('ycsubtitle'),'tags'=>$tags,
				'content'=>sh_author_audit_content_summary($mcode===18?'':$content),
				'description'=>sh_author_audit_content_summary($description))
        );
        if($mcode===18 && isset($_POST['character_editor'])){
            require_once ROOT_PATH.'/include/book-characters.fun.php';
            try {
                if(!sh_book_characters_ready($dsql)){
                    throw new ShBookCharacterEditException('角色卡暂不可用，请刷新页面后重试。');
                }
                sh_book_characters_save_new($dsql,$newBookId,$uid,$_POST,$_FILES['character_avatar'] ?? array());
            } catch (Throwable $exception) {
                $dsql->query('ROLLBACK');
                // 兼容不能回滚 INSERT 的旧版作品表，只清理本次新增的待审核作品。
                $dsql->amd("delete from ay_content where id=$newBookId and uid=$uid and status=2 limit 1");
                sh_site_notice_error($exception instanceof ShBookCharacterEditException ? $exception->getMessage() : '角色卡保存失败，请稍后重试。',-1,3);
            }
        }
        if($coverSubmitted && uf($coverFile,$scode,$newBookId)===false){
            $dsql->query('ROLLBACK');
            $dsql->amd("delete from ay_content where id=$newBookId and uid=$uid and status=2 limit 1");
            sh_site_notice_error('封面上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！',-1,3);
        }
        $url=pbcode('member','yc');
    }
    $dsql->amd("update ay_member set sign=1 where ucode=$uid and sign=0 limit 1");
    $dsql->query('COMMIT');
    if($auditWrite) sh_author_audit_append($auditWrite);
    if($draftDeleted && $draftDeleteSnapshot){
        sh_author_audit_append(array(
            'action'=>'author.draft.consume','object_type'=>'draft','object_id'=>(string)$draftDeleteSnapshot['id'],
            'object_label'=>(string)$draftDeleteSnapshot['title'],'book_id'=>(string)$draftDeleteSnapshot['book_id'],
            'book_label'=>(string)($book['title'] ?? ''),'description'=>'发布章节后删除已提交草稿。',
            'before'=>author_draft_audit_summary($draftDeleteSnapshot),'after'=>null
        ));
    }
    if(isset($newBookId) && isset($mcode) && $mcode===18 && isset($_POST['character_editor'])){
        try{
            $characterRow=$dsql->one("select cards from ay_book_characters where book_id=$newBookId limit 1",1);
            $characters=sh_book_characters_decode($characterRow['cards'] ?? '',$newBookId);
            if($characters){
                sh_author_audit_append(array(
                    'action'=>'author.character_cards.create','object_type'=>'character_cards','object_id'=>(string)$newBookId,
                    'object_label'=>$title,'book_id'=>(string)$newBookId,'book_label'=>$title,
                    'description'=>'随新作品创建角色卡。','before'=>null,'after'=>$characters
                ));
            }
        }catch(Throwable $exception){
            error_log('作者新作品角色卡审计快照读取失败：'.$exception->getMessage());
        }
    }
    sh_site_notice_success('发布成功！',$url,3);
}

function yc_edit_fun($uid,$book,$chapter){
    global $dsql;
    require_once dirname(__DIR__,2).'/site-notice.fun.php';
    $auditEvent=null;
    $bookId=(int)$book['id'];
    $title=trim(strip_tags(author_post_text('yctitle')));
    $submittedContent=author_post_text('yccontent');
    $content=str_replace(array('script','iframe','href','src'),'',$submittedContent);
    $novelDescription=!$chapter && (int)$book['mcode']===18;
    $scode=author_object_id($_POST['ycscode'] ?? null);
    $coverFile=$_FILES['ycico'] ?? null;
    $coverSubmitted=is_array($coverFile) && (int)($coverFile['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
    if(!$chapter && $coverSubmitted && sh_upload_image_info($coverFile)===false){
        $dsql->query('ROLLBACK');
        sh_site_notice_error('封面上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！',-1,3);
    }
    if(!$title || ($novelDescription ? trim($submittedContent)==='' : !$content) || !$scode){
        $dsql->query('ROLLBACK');
        sh_site_notice_error('数据有误！',-1,3);
    }
    $sqlTitle=author_sql_text($title);
    if($chapter){
        $xid=(int)$chapter['xid'];
		$previous=$chapter['content'] ?? '';
		$previousLength=author_stored_chapter_length($previous);
		$bookSigned=sh_book_contract_is_signed($dsql,$bookId,null,true);
		require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
        $guard=sh_chapter_status_change_guard_sql('a');
        $now=get_datetime();
        $scheduleSubmitted=array_key_exists('ycupdate',$_POST);
        $newSchedule=false;
        $scheduleRow=array();
        if($scheduleSubmitted){
            $newSchedule=sh_chapter_parse_appointment_time(author_post_text('ycupdate'));
            if($newSchedule===false || $newSchedule<=$now){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('预约时间必须是有效的未来时间！',-1,3);
            }
            $validTime=sh_chapter_valid_appointment_time_sql();
            $scheduleRows=$dsql->all("select q.idx,q.update_time from ay_member_add_update q inner join ay_article a on a.xid=q.xid
                inner join ay_content c on c.id=a.id where q.xid=$xid and a.id=$bookId and c.uid=$uid and a.status in(2,3)
                order by q.update_time desc,q.idx desc",1);
            $scheduleRow=(is_array($scheduleRows) && count($scheduleRows)===1)?$scheduleRows[0]:array();
            if(empty($scheduleRow) || !sh_chapter_appointment_editable((int)($chapter['status'] ?? 0),(string)($scheduleRow['update_time'] ?? ''),$now)){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('当前章节没有唯一可修改的未来预约，请刷新后重试！',-1,3);
            }
        }
        // 未完成的预约保持不可发布；签约作者改稿免审，未来预约继续等待到点发布。
        $status="case when a.status=4 then 4 else 2 end";
        if($scheduleSubmitted){
            // 多表 UPDATE 已把 q 列纳入目标表，不能在 SET 中再次子查询 q；前置校验已确认是活动预约。
			$status=$bookSigned?'3':'2';
		}elseif($bookSigned){
            $validTime=sh_chapter_valid_appointment_time_sql();
            $status="case when a.status=4 then 4 when exists (
                select 1 from ay_member_add_update q where q.xid=a.xid and q.update_time>'$now' and ($validTime)=1
            ) then 3 else 1 end";
        }
        $authorSay=trim(strip_tags(author_post_text('author_say')));
        $authorSay=str_replace(array("'",'"'),'',$authorSay);
        $sqlAuthorSay=author_sql_text(mb_substr($authorSay,0,500,'UTF-8'));
        $sqlContent=author_sql_text($content);
        $target="a.xid=$xid and a.id=$bookId and c.uid=$uid and (a.status=4 or $guard)";
        $updateFrom='ay_article a inner join ay_content c on c.id=a.id';
        $scheduleSet='';
        if($scheduleSubmitted && $newSchedule!==$scheduleRow['update_time']){
            $scheduleIdx=(int)($scheduleRow['idx'] ?? 0);
            $oldSchedule=author_sql_text((string)$scheduleRow['update_time']);
            $newScheduleSql=author_sql_text($newSchedule);
            $validTime=sh_chapter_valid_appointment_time_sql();
            $updateFrom.=' inner join ay_member_add_update q on q.xid=a.xid';
            $scheduleSet=",q.update_time=$newScheduleSql";
            $target="a.xid=$xid and a.id=$bookId and c.uid=$uid and a.status in(2,3) and q.idx=$scheduleIdx and q.update_time=$oldSchedule and q.update_time>'$now' and ($validTime)=1";
        }elseif($scheduleSubmitted){
            // 同一时间再次保存时仍验证了活动预约，但无需制造无意义的 UPDATE。
            $target="a.xid=$xid and a.id=$bookId and c.uid=$uid and a.status in(2,3) and exists (select 1 from ay_member_add_update q where q.xid=a.xid and q.update_time=".author_sql_text((string)$scheduleRow['update_time']).")";
        }
        $publication='';
		if($bookSigned && sh_chapter_publication_ready($dsql)){
            $publication="a.first_published_at=case when a.status<>1 and ($status)=1 then coalesce(a.first_published_at,'$now') else a.first_published_at end,";
        }
        $updated=sh_article_updated_at_ready($dsql)?"a.updated_at='$now',":'';
        $ok=sh_chapter_write_after_appointment_cleanup($dsql,$xid,"update $updateFrom
            set a.xtitle=$sqlTitle,a.content=$sqlContent,a.author_say=$sqlAuthorSay,{$publication}{$updated}a.status=$status,a.pmk=0,a.wmk=0,a.ts=0,a.errid=0,a.cjid=0$scheduleSet
            where $target");
        $writeVerified=(bool)$ok;
        if(!$ok){
            if(!$dsql->query("select a.xid from $updateFrom where $target")->fetch_assoc()){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('章节不能修改，请检查预约发布状态！',-1,3);
            }
            try{
                $writeVerified=(bool)$dsql->query("select a.xid from ay_article a inner join ay_content c on c.id=a.id
                    where a.xid=$xid and a.id=$bookId and c.uid=$uid and a.xtitle=$sqlTitle and a.content=$sqlContent and a.author_say=$sqlAuthorSay limit 1")->fetch_assoc();
            }catch(Throwable $exception){
                error_log('作者章节保存成功性审计核验失败：'.$exception->getMessage());
            }
        }
        $bookWords=author_locked_book_word_count($uid,$bookId,(int)($book['subscode'] ?? 0));
        $dsql->amd("update ay_content set subscode=$bookWords where id=$bookId and uid=$uid limit 1");
        $chapterAfter=null;
        try{
            $chapterAfter=$dsql->one("select xid,xtitle,status from ay_article where xid=$xid and id=$bookId limit 1",1);
        }catch(Throwable $exception){
            error_log('作者章节保存后审计快照读取失败：'.$exception->getMessage());
        }
        if($writeVerified){
            $auditEvent=array(
                'action'=>'author.chapter.update','object_type'=>'chapter','object_id'=>(string)$xid,
                'object_label'=>$title,'book_id'=>(string)$bookId,'book_label'=>(string)($book['title'] ?? ''),
                'description'=>'作者修改章节。',
				'before'=>array('xid'=>(int)$chapter['xid'],'title'=>(string)$chapter['xtitle'],'status'=>(int)$chapter['status'],
					'content'=>sh_author_audit_content_summary($chapter['content'] ?? ''),
					'author_say'=>sh_author_audit_content_summary($chapter['author_say'] ?? ''),
					'scheduled_at'=>(string)($chapter['scheduled_at'] ?? '')),
				'after'=>array('xid'=>(int)($chapterAfter['xid'] ?? $xid),'title'=>(string)($chapterAfter['xtitle'] ?? $title),
					'status'=>isset($chapterAfter['status'])?(int)$chapterAfter['status']:null,
					'content'=>sh_author_audit_content_summary($content),
					'author_say'=>sh_author_audit_content_summary($authorSay),
                    'scheduled_at'=>$scheduleSubmitted?(string)$newSchedule:(string)($chapter['scheduled_at'] ?? ''))
            );
        }
        $url=author_book_url('yc_chapter',$bookId);
    }else{
        $category=$dsql->one("select scode from ay_content_sort where pcode=$scode order by sorting asc limit 1",1);
        $scode=(int)($category['scode'] ?? $scode);
        if($novelDescription){
            $description=author_novel_description($submittedContent,(string)($book['description'] ?? ''));
        }else{
            $description=str_replace(array('<div id="bodybox">','</div>','<p>'),'',content4ting($content));
            $description=trim(str_replace('</p>',PHP_EOL,$description));
        }
        $sqlDescription=author_sql_text($description);
        $sqlContent=author_sql_text($book['mcode']==18?'':$content);
        $sqlSubtitle=author_sql_text(author_post_text('ycsubtitle'));
        $tags=trim(strip_tags(author_post_text('tags')));
        $tags=str_replace(array("'",'"'),'',$tags);
        $sqlTags=author_sql_text(mb_substr($tags,0,500,'UTF-8'));
        $time=get_datetime();
        if($coverSubmitted){
            if(uf($coverFile,$scode,$bookId)===false){
                $dsql->query('ROLLBACK');
                sh_site_notice_error('封面上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！',-1,3);
            }
        }
        $ok=$dsql->amd("update ay_content set scode=$scode,title=$sqlTitle,content=$sqlContent,status=2,subtitle=$sqlSubtitle,description=$sqlDescription,tags=$sqlTags,update_time='$time'
            where id=$bookId and uid=$uid limit 1");
        $writeVerified=(bool)$ok;
        if(!$ok){
            try{
                $writeVerified=(bool)$dsql->query("select id from ay_content where id=$bookId and uid=$uid and scode=$scode and title=$sqlTitle and content=$sqlContent
                    and subtitle=$sqlSubtitle and description=$sqlDescription and tags=$sqlTags and status=2 limit 1")->fetch_assoc();
            }catch(Throwable $exception){
                error_log('作者作品保存成功性审计核验失败：'.$exception->getMessage());
            }
        }
        $bookAfter=null;
        try{
			$bookAfter=$dsql->one("select id,title,scode,status,subtitle,tags,content,description from ay_content where id=$bookId and uid=$uid limit 1",1);
        }catch(Throwable $exception){
            error_log('作者作品保存后审计快照读取失败：'.$exception->getMessage());
        }
        if($writeVerified){
            $auditEvent=array(
				'action'=>'author.work.update','object_type'=>'work','object_id'=>(string)$bookId,
				'object_label'=>(string)($bookAfter['title'] ?? $title),'book_id'=>(string)$bookId,
				'book_label'=>(string)($bookAfter['title'] ?? $title),
                'description'=>'作者修改作品信息。',
				'before'=>array('id'=>$bookId,'title'=>(string)$book['title'],'scode'=>(int)$book['scode'],'status'=>(int)$book['status'],
					'subtitle'=>(string)($book['subtitle'] ?? ''),'tags'=>(string)($book['tags'] ?? ''),
					'content'=>sh_author_audit_content_summary($book['content'] ?? ''),
					'description'=>sh_author_audit_content_summary($book['description'] ?? '')),
				'after'=>array('id'=>(int)($bookAfter['id'] ?? $bookId),'title'=>(string)($bookAfter['title'] ?? $title),
					'scode'=>(int)($bookAfter['scode'] ?? $scode),'status'=>isset($bookAfter['status'])?(int)$bookAfter['status']:2,
					'subtitle'=>(string)($bookAfter['subtitle'] ?? author_post_text('ycsubtitle')),'tags'=>(string)($bookAfter['tags'] ?? $tags),
					'content'=>sh_author_audit_content_summary($bookAfter['content'] ?? $content),
					'description'=>sh_author_audit_content_summary($bookAfter['description'] ?? $description))
            );
        }
        $url=pbcode('member','yc');
    }
    $dsql->query('COMMIT');
    if($auditEvent) sh_author_audit_append($auditEvent);
    sh_site_notice_success('修改成功！',$url,3);
}
function vip_fun(){
    global $dsql,$score,$scoreall,$pay_,$pay_ready;
    if($pay_==='jb2jf'){
        $url=pbcode('member','ucenter');
        success('金币兑换积分功能已关闭。',$url,3);
    }
    if(!strstr($pay_ready,'__697code.com')){
        $x='暂未'.'开'.'启'.'VI'.'P等'.'级'.'和'.'充'.'值提'.'现功能'.'<br>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
    $uid=session('pboot_ucode');
    $x=$dsql->one("select score from ay_member where ucode=$uid limit 1",1);
    $score=$x['score'];
    $scoreall=membergid($score,'jf');
}
function money_fun(){
    global $dsql,$pay_,$idx,$jb,$jball,$tx,$js,$rmb2jinbi,$tx2rmb,$tx2sxf,$pay_ready;
    if(!strstr($pay_ready,'_'.'_6'.'97'.'co'.''.'de'.'.c'.'om')){
        $x='暂未'.'开'.'启'.'VI'.'P等'.'级和'.'充'.'值提'.'现功能<br>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
    $uid=session('pboot_ucode');
    if ($pay_ === 'del') {
        $url = pbcode('member', 'money');
        $token = session('member_money_cancel_token');
        $submitted = $_POST['cancel_token'] ?? null;
        if (!$uid || !is_string($token) || !is_string($submitted) || !hash_equals($token, $submitted) ||
            !preg_match('/\A(tx_)?([0-9]{1,20})\z/', (string) $idx, $parts)) {
            error('取消请求无效，请返回充值记录重试', $url, 3);
        }
        require_once ROOT_PATH . '/pay/epay/orders.php';
        try {
            $cancelled = epay_cancel_order($uid, $parts[2], $parts[1] !== '');
        } catch (Throwable $exception) {
            error_log('取消订单失败，错误码：' . $exception->getCode());
            error('暂时无法取消订单，请稍后重试', $url, 3);
        }
        if (!$cancelled) {
            error('订单已处理或不可取消', $url, 3);
        }
        success('成功取消订单！', $parts[1] !== '' ? pbcode('member', 'money', 3) : $url, 3);
    }else if($pay_=='tx'){
        if($_POST){
            $pay01=$_POST['pay01'];
            $pay02=$_POST['pay02'];
            $pay03=$_POST['pay03'];
            $pay04=$_POST['pay04'];
            $je=$_POST['je'];
            $jb=$_POST['jb'];
            $pay01=str_replace(' ','',$pay01);
            $pay02=str_replace(' ','',$pay02);
            $pay03=str_replace(' ','',$pay03);
            $pay04=str_replace(' ','',$pay04);
            $je=str_replace(' ','',$je);
            $jb=str_replace(' ','',$jb);
            if(!is_numeric($je) || (float) $je <= 0 || !is_string($jb) || !ctype_digit($jb) || (int) $jb <= 0 || !$rmb2jinbi || !$tx2rmb || !is_numeric($rmb2jinbi) || !is_numeric($tx2rmb) || !strstr($tx2sxf,'%')){
                $x='数据有误！';
                $url=pbcode('member','money');
                error($x,$url,3);
            }
            if(!$pay01 || !$pay02 || (strstr($pay01,'*') && !strstr($pay02,'*')) || (!strstr($pay01,'*') && strstr($pay02,'*'))){
                $x='请填写正确的账户信息！';
                error($x,-1,3);
            }
            $x=$dsql->one("select jinbi,payxx from ay_member where status=1 and ucode=$uid and sign=3 limit 1",1);
            $jinbi=$x['jinbi'];
            $payxx0=$x['payxx'];
            if(!$jinbi || $jinbi<$jb){
                $x='数据有误！';
                $url=pbcode('member','money');
                error($x,$url,3);
            }
            $arr=explode('{697}',$payxx0);
            $x1=$arr[0];
            $x2=$arr[1];
            $x3=$arr[2];
            $payxx0=$x1.'{697}'.$x2;
            $paypwd=$x3;
            if(!$paypwd){
                if(!$pay03 || !$pay04 || $pay03!=$pay04){
                    $x='提现密码不可为空，并且两次输入要一致！';
                    error($x,-1,3);
                }
                $pwdmd5=md5($pay03);
            }else{
                if(!$pay03){
                    $x='提现密码不可为空！';
                    error($x,-1,3);
                }
                $pwdmd5=md5($pay03);
                if($pwdmd5!=$paypwd){
                    $x='提现密码不正确！';
                    error($x,-1,3);
                }
            }
            $je2=$jb/$rmb2jinbi;
            $tx2sxf2=str_replace('%','',$tx2sxf);
            $tx2sxf2=$tx2sxf2/100;
            $sxf=ceil($je2*$tx2sxf2);
            $je2=$je2-$sxf;
            if($je2!=$je){
                $x='数据有误！';
                $url=pbcode('member','money');
                error($x,$url,3);
            }
            $payxx=$pay01.'{697}'.$pay02;
            if(strstr($pay01,'*') && strstr($pay02,'*')){
                if(!$payxx0){
                    $x='请填写正确的账户信息！';
                    error($x,-1,3);
                }else{
                    $payxx=$payxx0;
                }
            }
            require_once ROOT_PATH . '/pay/epay/orders.php';
            $uid = (int) $uid;
            $coins = (int) $jb;
            $ding = date('YmdHis') . sprintf('%06d', random_int(0, 999999));
            $price = sprintf('%.2f', (float) $je);
            $time = get_datetime();
            try {
                $db = epay_db();
                epay_require_transactional_tables($db);
                $account = $db->real_escape_string($payxx);
                $profile = $db->real_escape_string($payxx . '{697}' . $pwdmd5);
                $oldProfile = $db->real_escape_string((string) ($x['payxx'] ?? ''));
                epay_sql($db, 'START TRANSACTION');
                try {
                    epay_sql($db, "UPDATE ay_member SET jinbi=jinbi-$coins,payxx='$profile' WHERE ucode=$uid
                        AND status=1 AND sign=3 AND jinbi>=$coins AND COALESCE(payxx,'')='$oldProfile' LIMIT 1");
                    if ($db->affected_rows !== 1) {
                        throw new DomainException('金币不足或提现账户已变更，请刷新后重试');
                    }
                    epay_sql($db, "INSERT INTO ay_member_money (uid,status,ding,je,jb,lx,pay,id,create_time,tip)
                        VALUES ($uid,1,'$ding','$price',$coins,'5','0','$account','$time','')");
                    epay_sql($db, 'COMMIT');
                } catch (Throwable $exception) {
                    epay_sql($db, 'ROLLBACK');
                    throw $exception;
                }
            } catch (DomainException $exception) {
                error($exception->getMessage(), pbcode('member', 'money'), 3);
            } catch (Throwable $exception) {
                error_log('提现申请失败，错误码：' . $exception->getCode());
                error('系统异常，稍后重试！', pbcode('member', 'money'), 3);
            }
            success('提交成功，等待审核！', pbcode('member', 'money', 3), 3);
        }
        if(!$rmb2jinbi || !$tx2rmb || !$tx2sxf || !strstr($tx2sxf,'%')){
            $x='数据有误！';
            $url=pbcode('member','money');
            error($x,$url,3);
        }
        $x=$dsql->one("select jinbi,sign,payxx from ay_member where ucode=$uid limit 1",1);
        $jinbi=$x['jinbi'];
        $sign=$x['sign'];
        $payxx=$x['payxx'];
        if($sign!=3){
            $x='数据有误！';
            $url=pbcode('member','money');
            error($x,$url,3);
        }
        $je=$jinbi/$rmb2jinbi;
        if($je<$tx2rmb){
            $je=0;
        }
        $tx2sxf2=str_replace('%','',$tx2sxf);
        $tx2sxf2=$tx2sxf2/100;
        $sxf=ceil($je*$tx2sxf2);
        if($sxf){
            $xsf2=' <font>（手续费：'.$sxf.'元）</font>';
        }
        $je2=$je-$sxf;
        if($je2<0){
            $je2=0;
        }
        $txjb=$je*$rmb2jinbi;
        $arr=explode('{697}',$payxx);
        $pay01=$arr[0];
        $pay02=$arr[1];
        $pay03=$arr[2];
        $x01=substr_both($pay01,0,3,'');
        $x02=substr_both($pay01,3,10000,'');
        $len=strlen($x02);
        for($i=1;$i<=$len;$i++){
            $x0x.='*';
        }
        $pay01=$x01.$x0x;
        $x0x='';
        $x01=substr_both($pay02,0,2,'');
        $x02=substr_both($pay02,2,10000,'');
        $len=strlen($x02)/3;
        for($i=1;$i<=$len;$i++){
            $x0x.='*';
        }
        if(!$x0x){
            $x01=substr_both($pay02,0,1,'');
            $x02=substr_both($pay02,1,10000,'');
            $len=strlen($x02)/3;
            for($i=1;$i<=$len;$i++){
                $x0x.='*';
            }
        }
        $pay02=$x01.$x0x;
        if($pay03){
            $paypwd='<li onclick="chpayxx(3)">提现密码：<input id="pay03" type="password" onchange="chpayxx(3)" onkeyup="chpayxx(3)" value=""></li>';
            $pwdfont='（若忘记提现密码，可联系客服处理）';
        }else{
            $paypwd='
            <li onclick="chpayxx(3)">设置密码：<input id="pay03" type="password" onchange="chpayxx(3)" onkeyup="chpayxx(3)" value=""></li>
            <li onclick="chpayxx(4)">重复密码：<input id="pay04" type="password" onchange="chpayxx(4)" onkeyup="chpayxx(4)" value=""></li>';
            $paypwd=str_replace(array(PHP_EOL,"\n","\r","\t"),'',$paypwd);
            $paypwd=trim($paypwd);
            $pwdfont='（首次提现需要设置一个提现密码，并且牢记，以后都要验证此密码）';
        }
        $js='
        <script>
        var rmb2jinbi="'.$rmb2jinbi.'";
        var tx2rmb="'.$tx2rmb.'";
        var tx2sxf="'.$tx2sxf2.'";
        $id("s1").innerHTML="金币：'.$txjb.'<span>(￥'.$je2.')</span>";
        var payje=$id("payje");
        payje.setAttribute("jb",'.$txjb.');
        payje.setAttribute("je",'.$je2.');
        $id("pay01").value="'.$pay01.'";
        $id("pay02").value="'.$pay02.'";
        $id("p1").innerHTML="<span>拥有金币：</span><font id=\"max\">'.$jinbi.'</font>";
        $id("p2").innerHTML="<span>可提现：</span>'.$je2.'元'.$xsf2.'";
        $id("p3").innerHTML="<span>规则：</span>'.$rmb2jinbi.'金币=1元";
        $id("p4").innerHTML="1、单笔提现金额：≥'.$tx2rmb.'元（金币'.($tx2rmb*$rmb2jinbi).'个）";
        $id("p5").innerHTML="2、提现手续费：'.$tx2sxf.'，非整数的手续费会向上取整，如：2.1元会收取3元";
        $id("p6").innerHTML="3、温馨提示：提现的金币数量，为'.$rmb2jinbi.'的整数倍时，手续费最少";
        $id("paypwd").innerHTML=\''.$paypwd.'\';
        $id("pwdfont").innerHTML="'.$pwdfont.'";
        </script>';
    }else{
        $x=$dsql->one("select jinbi,sign from ay_member where ucode=$uid limit 1",1);
        $jb=$x['jinbi'];
        $sign=$x['sign'];
        $jball=membergid($jb,'jb');
        if($sign==3){
            $tx='<a class="atx" href="'.pbcode('member','money','tx').'" title="提现">提现</a>';
        }
    }
}
function pay_fun(){
    global $dsql,$HTTP_HOST,$pay_,$ding_,$id,$js,$pay_appid,$pay_appsecret,$pay_fn,$pay_xxx,$dingyue,$dy,$rmb2jinbi,$pay_ready,$pay_je,$pay_btn,$pay_ka;
    if(!strstr($pay_ready,'_'.''.'_6'.'9'.''.'7'.'c'.'o'.''.'d'.''.'e'.'.c'.'o'.'m')){
        $x=''.'暂'.''.'未开'.'启'.'V'.'I'.'P等'.'级'.''.'和'.'充'.'值提'.'现功'.'能<b'.'r>';
        $url=pbcode('member','ucenter','','all');
        error($x,$url,3);
    }
    require_once ROOT_PATH . '/pay/epay/orders.php';
    $uid = (int) session('pboot_ucode');
    $gcode=session('pboot_gcode');
    if ($_POST && $pay_ !== 'vip') {
        try {
            $channel = $_POST['lx'] ?? '';
            if (!in_array($channel, array('1', '2'), true) || !isset(epay_methods()[(int) $channel]) || !epay_ready()) {
                throw new DomainException('该支付方式暂不可用');
            }
            $idx = $_POST['idx'] ?? '';
            if ($idx !== '') {
                $order = epay_resume_order($idx, $uid);
                if (!$order || (int) $order['lx'] !== (int) $channel || (int) $order['pay'] === 3) {
                    throw new DomainException('订单不能继续支付');
                }
            } else {
                $card = $_POST['card_id'] ?? '';
                if ($card === '' && is_string($_POST['jb'] ?? null) && preg_match('/\A697([1-9])\z/', $_POST['jb'], $matches)) {
                    $config = epay_cards()[(int) $matches[1]] ?? null;
                    if ($config && epay_amount_cents($config[2]) === epay_amount_cents($_POST['je'] ?? null)) {
                        $card = $matches[1];
                    }
                }
                $book = $_POST['id'] ?? '';
                if (!is_string($card) || ($card !== '' && !ctype_digit($card)) ||
                    !is_string($book) || ($book !== '' && !ctype_digit($book))) {
                    throw new DomainException('订单参数无效');
                }
                $order = epay_create_order($uid, $_POST['je'] ?? null, (int) $channel, (int) $book, (int) $card);
            }
            paysession(0, $order['ding'], $order['je'], $order['jb'], $order['lx'], $order['id']);
        } catch (DomainException $exception) {
            error($exception->getMessage(), pbcode('member', 'money'), 3);
            return;
        } catch (Throwable $exception) {
            error_log('易支付网页下单失败，错误码：' . $exception->getCode());
            error('暂时无法创建充值订单，请稍后重试', pbcode('member', 'money'), 3);
            return;
        }
        success('成功提交订单！', pbcode('member', 'pay', 'go/'.$order['ding']), 3);
        return;
    }
    if ($pay_ === 'go') {
        require ROOT_PATH . '/pay/epay/3e1d2bd1cb8913b460da791d9adbe035.php';
        exit;
    }else if($pay_=='ok'){
        $ding_=strip_tags($ding_);
        $ding_=trim($ding_);
        if(strstr($ding_,'jf')){
            $dy='jf';
        }
        if(strstr($ding_,'jb')){
            $dy='jb';
        }
        $arr=explode('_',$ding_);
        $x=$arr[1];


		// {697697}


        $xid=$arr[2];





        if($x){
            $ding_=$x;
        }
        if($dy){




            $x=dycontent($dy,$ding_,$xid);




            if(!$x){
                $x='数据异常！';
                $url=pbcode('member','money');
                error($x,$url,3);
            }
            $arr=explode('{697}',$x);
            $id=$arr[0];
            $title=$arr[1];
            $jifen=$arr[2];
            $jinbi=$arr[3];
            $time=$arr[4];
            sh_member_payment_audit_record_content_purchase(
                'legacy_member_web',
                (int) $uid,
                (int) $id,
                (int) $xid,
                $dy === 'jf' ? 'score' : 'coins'
            );
            if($dy=='jf'){
                $kc='<li>扣除积分：'.$jifen.'个</li>';
            }else{
                $kc='<li>扣除金币：'.$jinbi.'个</li>';
            }
            $x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';




            if(file_exists($x)){
                $url=pbcode('book',$id);
                if($xid){
                    require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
                    $xtitle=sh_chapter_visible_title($dsql,$xid);
                    if($xtitle!==null){
                        $url=pbcode('article',$xid);
                        $title=$xtitle;
                    }
                }
            }else{
                $url=pbcode('content',$id);
            }




            $js='
            <ul class="po">
                <li>订阅内容：'.$title.'</li>
                '.$kc.'
                <li>扣除状态：<span>成功</span></li>
                <li>订阅时间：'.$time.'</li>
            </ul>
            <div class="pot" id="pot">
                <p>恭喜您，订阅成功啦！</p><p>即将返回内容页面（<span id="st">3</span>）</p>
            </div>
            <script>
            var url="'.$url.'";
            sectime(url);
            </script>';
        }else{
            try {
                $order = epay_order($ding_, $uid);
                $card = $order ? epay_order_card($order) : 0;
            } catch (Throwable $exception) {
                error_log('易支付网页订单读取失败，错误码：' . $exception->getCode());
                $order = null;
            }
            if (!$order) {
                error('订单不存在或暂不可用', pbcode('member', 'money'), 3);
                return;
            }
            $ding = $order['ding'];
            $je = $order['je'];
            $jb = $order['jb'];
            $id = (int) $order['id'];
            $create_time = $order['create_time'];
            if($id){
                $url=pbcode('member','pay','content_'.$id);
                $url3='var url3="'.$url.'"';
            }else{
                $url3='var url3="";';
            }
            if ($card) {
                $label = epay_cards()[$card][0] ?? '会员卡';
                $x = '<li>会员卡：'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').'</li>';
            } else {
                $x = '<li>对应金币：'.(int) $jb.'个</li>';
            }
            $js='
            <ul class="po">
                <li>订单号：'.$ding.'</li>
                <li>充值金额：'.$je.'元</li>
                '.$x.'
                <li>充值状态：<span id="zt"><img src="template/tpl/image/loading.gif"></span></li>
                <li>充值时间：'.$create_time.'</li>
            </ul>
            <div class="pot" id="pot">
                <p><img src="template/tpl/image/loading.gif"> 正在查询充值状态...</p>
                <p></p>
            </div>
            <script>var ding="'.$ding.'";'.$url3.'</script>';
        }
    }else if (epay_order_number($pay_)) {
        try {
            $order = epay_resume_order($pay_, $uid);
        } catch (Throwable $exception) {
            error_log('易支付网页续付读单失败，错误码：' . $exception->getCode());
            $order = null;
        }
        if (!$order) {
            error('订单有误！', pbcode('member', 'money'), 3);
            return;
        }
        $next = (int) $order['pay'] === 3 ? 'ok/' : 'go/';
        header('Location: '.pbcode('member', 'pay', $next.$order['ding']));
        exit;
    }else if(strstr($pay_,'content_')){
        $id=str_replace('content_','',$pay_);



		// {697697}



        global $xid;
        $x=explode('_',$id);
        $id=$x[0];
        $xid=$x[1];
        if(!$xid){
        	$xid=0;
        }



        if(!is_numeric($id)){
            $x='数据有误！';
            $url=pbcode('member','ucenter');
            error($x,$url,3);
        }
        $x=$dsql->one("select id,title,jinbi,jifen,gtype,gid from ay_content where status=1 and id=$id limit 1",1);
        $o=$x['id'];
        $title=$x['title'];
        $jinbi=$x['jinbi'];
        $jifen=$x['jifen'];
        $gtype=$x['gtype'];
        $gid=$x['gid'];

        global $vip_all;

        if(!$o || (!$gid && !$vip_all)){
            $x='数据有误！';
            $url=pbcode('member','ucenter');
            error($x,$url,3);
        }
        if($xid){
            require_once dirname(__DIR__,2).'/chapter-publish.fun.php';
            $xtitle=sh_chapter_visible_title($dsql,$xid);
            if($xtitle===null){
                error('章节暂不可订阅！',pbcode('member','ucenter'),3);
            }
        }






        $x=$dsql->one("select idx from ay_member_buy where uid=$uid and id=$id and (xid=$xid or xid=0) limit 1",1);





        $o=$x['idx'];
        if($o){
			$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
			if(file_exists($x)){
			    $url=pbcode('book',$id);
			}else{
			    $url=pbcode('content',$id);
			}

			$x=$dsql->one("select idx,max_xid from ay_member_buy where id=$id and xid=0 and uid=$uid order by idx desc limit 1",1);
			$idx=$x['idx'];
			$max_xid=$x['max_xid'];
			if($max_xid){
				$x=$dsql->one("select xid from ay_article where status=1 and id=$id order by xid desc limit 1",1);
				$max_xid_=$x['xid'];
				if($max_xid<$max_xid_){
				    $x=$dsql->one("select count(*) from ay_article where status=1 and id=$id and xid>$max_xid order by xid asc",1);
				    $need_pay_chapter_num=$x['count(*)'];
					if(!$need_pay_chapter_num || $need_pay_chapter_num<0){
						$need_pay_chapter_num=0;
					}else{
						$x=$dsql->one("select count(*) from ay_member_buy where id=$id and uid=$uid and idx>$idx order by idx asc",1);
						$count=$x['count(*)'];
						if($count){
							$need_pay_chapter_num=$need_pay_chapter_num-$count;
							if(!$need_pay_chapter_num || $need_pay_chapter_num<0){
								$need_pay_chapter_num=0;
							}
						}
					}
				}else{
		            $x='当前内容已经订阅过啦！';
		            success($x,$url,3);
				}
			}else{
	            $x='当前内容已经订阅过啦！';
	            success($x,$url,3);
			}

        }



		// {697697}


        global $chapter_jb,$free_chapter;
        if($chapter_jb){

	        $jifen=0;

	        if($xid){
	        	$jinbi=$chapter_jb;
	        }else{
		        $x=$dsql->one("select count(*) from ay_article where status=1 and id=$id",1);
		        $count=$x['count(*)'];
		        $x=$dsql->one("select count(*) from ay_member_buy where id=$id and uid=$uid",1);
		        $count_=$x['count(*)'];
		        $num=$count-$free_chapter-$count_;
		        if($need_pay_chapter_num){
		        	$num=$need_pay_chapter_num;
		        }
		        $jinbi=$num*$chapter_jb;
		    }
		}





        $x=$dsql->one("select jinbi,score from ay_member where ucode=$uid limit 1",1);
        $jinbi_uid=$x['jinbi'];
        $jifen_uid=$x['score'];
        if($jifen && $jinbi){
            if($jifen_uid>=$jifen && $jinbi_uid>=$jinbi){
                $dy='all';
            }else if($jifen_uid>=$jifen && $jinbi_uid<$jinbi){
                $dy='jf';
            }else if($jifen_uid<$jifen && $jinbi_uid>=$jinbi){
                $dy='jb';
            }else{
                $dy='je';
                $money=ceil(($jinbi-$jinbi_uid)/$rmb2jinbi);
                $js='<script>$id("om").value="'.$money.'";chje();window.scrollTo(0,0);</script>';
                $money='<p>金币订阅最低需要充值 <span style="font-size:24px">'.$money.'</span> 元</p>';
            }


			// {697697}

            $jb='<p><span>用金币订阅：</span>需要消耗金币'.$jinbi.'个</p>';



            $p='您当前有金币'.$jinbi_uid.'个';



        }else if($jifen && !$jinbi){
            if($jifen_uid>=$jifen){
                $dy='jf';
            }else{
                $dy='blocked';
            }
            $jf='<p><span>用积分订阅：</span>需要消耗积分'.$jifen.'个</p>'.($dy === 'blocked' ? '<p class="tip">您的积分余额不足，充值金币不会增加积分。</p>' : '');
            $p='您当前有积分'.$jifen_uid.'个';
        }else if(!$jifen && $jinbi){
            if($jinbi_uid>=$jinbi){
                $dy='jb';
            }else{
                $dy='je';
                $x=$jinbi-$jinbi_uid;
                if($x){
                    $money=ceil($x/$rmb2jinbi);
                }
                if($money){
                    $js='<script>$id("om").value="'.$money.'";chje();window.scrollTo(0,0);</script>';
                    $money='<p>最低需要充值 <span style="font-size:24px">'.$money.'</span> 元</p>';
                }
            }
            $jb='<p><span>用金币订阅：</span>需要消耗金币'.$jinbi.'个</p>';
            $p='您当前有金币'.$jinbi_uid.'个';
        }else{
            $dy='je';
        }
        if($dy=='je'){
            $tip='
            <p class="tip">您的积分或金币余额不足；金币充值不会增加积分。</p>



            <p>有些内容任何人都可以阅览；有些内容只有特定会员等级才可以阅览。</p>
            <p>有些内容只能用金币订阅。</p>



            '.$money;
        }
        $tip_=checklevel($gtype,$gid,$id,$xid);
        $arr=explode('{697}',$tip_);
        $my=$arr[0];
        $my=trim($my);
        $tip_=$arr[1];
        $tip_=trim($tip_);
        if($my=='gid_err'){
            $x=strip_tags($tip_);
            $url=pbcode('member','money');
            error($x,$url,3);
        }else if($my=='nogid'){
            $tip=explode('<!--697-->',$tip_);
            $tip=$tip[0];
            $tip=explode('</p>',$tip);
            $tip=$tip[1];
            $tip=strip_tags($tip);
            $tip=trim($tip);
            if($gtype<4){
                $url=pbcode('member','ucenter');
                error($tip,$url,3);
            }
            $x=$dsql->one("select gname from ay_member_group where gcode=$gcode limit 1",1);
            $gname=$x['gname'];
            $dd=$dsql->all("select gcode,gname,lscore,uscore from ay_member_group where status=1 order by gcode asc",1);
            foreach($dd as $xx){
                $gcodecur=$xx['gcode'];
                $gnamecur=$xx['gname'];
                $lscorecur=$xx['lscore'];
                $uscorecur=$xx['uscore'];
                $dj.='<p>'.$gnamecur.'（积分>='.$lscorecur.'）</p>';
                if($gid==$gcodecur){
                    $x=$dsql->one("select score from ay_member where ucode=$uid limit 1",1);
                    $score=$x['score'];
                    $scoreall=membergid($score,'jf');
                    if($gtype==5){
                        $score_=$uscorecur+1;
                    }else{
                        $score_=$lscorecur;
                    }
                }
            }
            $tip='
            <p><b>会员权限：</b></p>
            '.$dj.'
            <p class="tip">您当前的会员权限为'.$gname.'</p>
            <p class="tip">'.$tip.'</p>
            <p>金币充值不会增加积分，也不会提升会员等级。</p>
            <p>历史积分'.$scoreall.'，所需积分'.$score_.'</p>';
            $js='';
            $dy='blocked';
            $jf='';
            $jb='';
            $p='';
        }else if($my=='vali'){
            $x=$dsql->one("select validdate,score,jinbi from ay_member where ucode=$uid limit 1",1);
            $validdate=$x['validdate'];
            $x=explode('</p>',$tip_);
            $x=$x[0];
            $x=strip_tags($x);
            $x=trim($x);
            $x='
            <p class="tip">'.$x.'</p>
            <p class="tip">充值任意金额自动续期一年！</p>
            <p class="mt5">到期时间为：'.$validdate.'</p>
            <p>充值后，金币依然会进账，同时，会员有效期也会续期</p>';
            $tip=$x;
            $dy='je';
            $jf='';
            $jb='';
            $p='';
            $js='';
        }else if(!$jinbi && !$jifen){
			$x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
			if(file_exists($x)){
			    $url=pbcode('book',$id);
			}else{
			    $url=pbcode('content',$id);
			}
            $x='当前内容无需订阅！';
            success($x,$url,3);
        }
        if($p){
            $p='<p class="p">'.$p.'</p>';
        }else{
            $p='<p class="p" style="height:0px"></p>';
        }




		// {697697}


        if($xid){
        	$bt='
        	<p><span>订阅一个章节：</span>'.$xtitle.'</p>
            '.$jf.'
            '.$jb.'
            <p><span>此章属于小说：</span>'.$title.'</p>';
        }else{
        	$bt='<p><span>全本订阅：</span>'.$title.'</p>
            '.$jf.'
            '.$jb;
        }




        $dingyue='
        <div class="dingyue">
            '.$bt.'
            '.$p.'
            '.$tip.'
        </div>';
    }
}
function mka_box(){
	global $dsql,$pay_ka,$pay_ready;
	if(!$pay_ka){
		$xxx='<style>.mka_box{display:none}</style>';
		return $xxx;
	}
	$uid=session('pboot_ucode');
	$time=time();
	if($uid){
		$x=$dsql->one("select mka,mka_date from ay_member where ucode=$uid limit 1",1);
		$mka=$x['mka'];
		$mka_date=$x['mka_date'];
		$arr=explode(',',$mka_date);
		$date01=$arr[0];
		$date02=$arr[1];
	}
	if($mka){
		$arr=explode(',',$pay_ka);
		$ka=$arr[$mka-1];
		$arr=explode('-',$ka);
		$ka=$arr[0];
		if($date02<$time){
			$ka_='会员卡已过期';
			$tip='您的'.$ka.'会员卡过期啦，立即续费享受更多权益吧！';
		}else{
			$ka_='您是“'.$ka.'”会员！';
			$tip='尊贵的'.$ka.'会员，您可尽情阅览本站所有内容啦！';
		}
		$url=pbcode('member','pay');
		$aw='续费/升级';
		$dq='<p><span>有效期：'.date('Y-m-d H:i:s',$date01).' 至 '.date('Y-m-d H:i:s',$date02).'</span></p>';
	}else{
		$ka_='开通会员卡';
		$arr=explode(',',$pay_ka);
		foreach($arr as $xx){
			$x=explode('-',$xx);
			$v=$x[0];
			$tip_.=$v.'/';
		}
		$tip_=rtrim($tip_,'/');
		$tip='开通'.$tip_.'！';
		$url=pbcode('member','pay');
		$aw='立即开通';
		$dq='尽情阅览本站所有内容~.~';
	}
	if(!strstr($pay_ready,'__697code.com')){
		$ka_.='<span class="lock_ico"></span>';
	}
	$xxx='
    <li>
        <p>'.$ka_.'</p>
        <p><span>'.$tip.'</span></p>
        '.$dq.'
        <a href="'.$url.'">'.$aw.'</a>
    </li>';
	return $xxx;
}
function tglist(){
	global $dsql,$QUERY_STRING_ARR,$is4wap,$locoysafe,$pcbaseall;
	$uid=session('pboot_ucode');
	if(!$uid){
		$uid=0;
	}
	$OnePAGE_NUM=10;
	$my=$QUERY_STRING_ARR[0];
	$x_=$QUERY_STRING_ARR[1];
	$page=$QUERY_STRING_ARR[2];
	$sql1="select count(*) from ay_tg where status=1";
	$sql2="select * from ay_tg where status=1 order by id desc";
	$x=$dsql->one("$sql1",1);
	$total=$x['count(*)'];
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	$dd=$dsql->all("$sql2 limit $offset,$OnePAGE_NUM",1);
	foreach($dd as $xx){
		$id=$xx['id'];
		$link=$xx['link'];
		if(!$link){
			continue;
		}
		$link_=$pcbaseall.'t/';
		$md5=md5($id.$uid.$locoysafe);
		$hash='?'.$id.'-'.$uid.'-'.$md5;
		$link_.=$hash;
		if($is4wap){
			$xxx.='
	        <li class="minli">
		        <p><font>编号</font>'.$id.'</p>
		        <p><font>链接</font><a href="'.$link_.'" title="'.$link.'" target="_blank" id="link'.$id.'">'.$link.'</a></p>
		        <p><font>推广</font><a href="javascript:cplink('.$id.');" id="btn'.$id.'">复制</a></p>
	        </li>';
		}else{
			$xxx.='
	        <li>
		        <span>'.$id.'</span>
	            <span><a href="'.$link_.'" title="'.$link.'" target="_blank" id="link'.$id.'">'.$link.'</a></span>
	            <span onclick="cplink('.$id.')" id="btn'.$id.'">复制</span>
	        </li>';
	    }
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($x_==1){
		$xxx.='<style>.bbox.bbox2{display:none}</style>';
	}
	if($total>$OnePAGE_NUM){
		$xxx.='{x}'.memberpage($pagenum,$prepg,$my.'/1',$nextpg,$OnePAGE_NUM,$total,$page);
	}
	return $xxx;
}
function yjlist(){
	global $dsql,$QUERY_STRING_ARR,$is4wap,$locoysafe,$pcbaseall;
	$uid=session('pboot_ucode');
	if(!$uid){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
		return $xxx;
	}
	$OnePAGE_NUM=10;
	$my=$QUERY_STRING_ARR[0];
	$x_=$QUERY_STRING_ARR[1];
	$page=$QUERY_STRING_ARR[2];
	$sql1="select count(*) from ay_tg_jinbi where uid=$uid";
	$sql2="select * from ay_tg_jinbi where uid=$uid order by id desc";
	$x=$dsql->one("$sql1",1);
	$total=$x['count(*)'];
	$pagenum=ceil($total/$OnePAGE_NUM);
	$page?'':$page='1';
	$page=min($pagenum,$page);!$page?$page=1:"";
	$prepg=$page-1;
	$nextpg=($page==$pagenum?0:$page+1);
	$offset=($page-1)*$OnePAGE_NUM;
	$dd=$dsql->all("$sql2 limit $offset,$OnePAGE_NUM",1);
	foreach($dd as $xx){
		$tgid=$xx['tgid'];
		$jinbi=$xx['jinbi'];
		$update_time=$xx['update_time'];
		if(!$jinbi){
			continue;
		}
		$x=$dsql->one("select link from ay_tg where id=$tgid limit 1",1);
		$link=$x['link'];
		if(!$link){
			$link_='链接已下线';
		}else{
			$link_=$pcbaseall.'t/';
			$md5=md5($id.$uid.$locoysafe);
			$hash='?'.$id.'-'.$uid.'-'.$md5;
			$link_.=$hash;
			$link_='<a href="'.$link_.'" title="'.$link.'" target="_blank" id="link'.$id.'">'.$link.'</a>';
		}
		if($is4wap){
			$xxx.='
	        <li class="minli">
		        <p><font>佣金</font><b class="red">+'.$jinbi.'</b></p>
		        <p><font>链接</font>'.$link_.'</p>
		        <p><font>时间</font>'.$update_time.'</p>
	        </li>';
		}else{
			$xxx.='
	        <li>
		        <span class="red">+'.$jinbi.'</span>
	            <span>'.$link_.'</span>
	            <span>'.$update_time.'</span>
	        </li>';
	    }
	}
	if(!$xxx){
		$xxx='<p class="nolist">抱歉，暂时没有相关内容...</p>';
	}
	if($x_==2){
		$xxx.='<style>.bbox{display:none}.bbox.bbox2{display:block}</style>';
	}
	if($total>$OnePAGE_NUM){
		$xxx.='{x}'.memberpage($pagenum,$prepg,$my.'/2',$nextpg,$OnePAGE_NUM,$total,$page);
	}
	return $xxx;
}
?>
