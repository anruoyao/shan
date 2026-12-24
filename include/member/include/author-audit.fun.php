<?php

// Best-effort bridge to the Admin V2 tamper-evident audit tables. Keep this
// file compatible with the legacy site's PHP runtime; do not load Admin V2's
// PHP 8-only Audit class from the public site.
function sh_author_audit_text($value, $max)
{
	$text=trim((string)$value);
	return function_exists('mb_substr')?mb_substr($text,0,$max,'UTF-8'):substr($text,0,$max);
}

function sh_author_audit_content_summary($value)
{
	$text=(string)$value;
	return array('bytes'=>strlen($text),'sha256'=>hash('sha256',$text));
}

function sh_author_audit_redact($value,$depth=0)
{
	if($depth>8) return '[已省略]';
	if(!is_array($value)){
		if(is_string($value) && strlen($value)>2000){
			return array('bytes'=>strlen($value),'sha256'=>hash('sha256',$value));
		}
		return $value;
	}
	$safe=array();
	foreach($value as $key=>$item){
		$name=(string)$key;
		$safe[$key]=preg_match('/password|passwd|token|cookie|secret|captcha|verification|authorization|private.?key/i',$name)
			?'[已脱敏]':sh_author_audit_redact($item,$depth+1);
	}
	return $safe;
}

function sh_author_audit_json($value)
{
	$value=sh_author_audit_redact($value);
	$encoded=json_encode($value,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if($encoded===false){
		$encoded=json_encode(array('invalid_utf8'=>true,'sha256'=>hash('sha256',serialize($value))),JSON_UNESCAPED_SLASHES);
	}
	if($encoded===false) return '{}';
	if(strlen($encoded)>65536){
		$encoded=json_encode(array('truncated'=>true,'sha256'=>hash('sha256',$encoded),'bytes'=>strlen($encoded)),JSON_UNESCAPED_SLASHES);
	}
	return $encoded===false?'{}':$encoded;
}

function sh_author_audit_append($event,$trustedActorId=null,$trustedActorLabel=null)
{
	try{
		if(!is_array($event)) throw new RuntimeException('审计事件参数无效。');
		$isTrustedApiActor=$trustedActorId!==null;
		// API callers may pass identity only after their own server-side token lookup.
		// Never derive this value from request parameters; ordinary web calls keep using session().
		$actor=$trustedActorId!==null?$trustedActorId:session('pboot_ucode');
		if((!is_string($actor) && !is_int($actor)) || !ctype_digit((string)$actor) || (int)$actor<=0){
			throw new RuntimeException('服务端作者会话缺少有效身份。');
		}
		$actorId=(string)(int)$actor;
		// Account names/nicknames can be a contact channel. Keep immutable actor
		// identity searchable without exposing a credential-like or private label.
		$actorLabel='作者#'.$actorId;

		$dsn=getenv('ADMIN_V2_AUDIT_DSN');
		$user=getenv('ADMIN_V2_AUDIT_DB_USER');
		$password=getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
		if(!is_string($dsn) || $dsn==='' || !is_string($user) || $user===''){
			throw new RuntimeException('未配置独立 ADMIN_V2_AUDIT_DSN / ADMIN_V2_AUDIT_DB_USER。');
		}
		$db=new PDO($dsn,$user,is_string($password)?$password:'',array(
			PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES=>false
		));
		$db->beginTransaction();
		try{
			$chain=$db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
			if(!$chain) throw new RuntimeException('审计链状态行缺失。');
			$previousHash=(string)$chain['last_hash'];
			$now=new DateTime('now',new DateTimeZone('UTC'));
			$requestId=(string)($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
			if(!preg_match('/\A[a-zA-Z0-9_-]{8,32}\z/D',$requestId)) $requestId=bin2hex(random_bytes(16));
			$ip=(string)($_SERVER['REMOTE_ADDR'] ?? '');
			if(!filter_var($ip,FILTER_VALIDATE_IP)) $ip='';
			$fields=array(
				'event_id'=>bin2hex(random_bytes(16)),
				'occurred_at'=>$now->format('Y-m-d H:i:s.u'),
				'actor_type'=>'author',
				'actor_id'=>sh_author_audit_text($actorId,64),
				'actor_label'=>$actorLabel,
				'actor_roles'=>sh_author_audit_json(array('author')),
				'action'=>sh_author_audit_text($event['action'] ?? 'author.write',100),
				'object_type'=>sh_author_audit_text($event['object_type'] ?? '',64),
				'object_id'=>sh_author_audit_text($event['object_id'] ?? '',100),
				'object_label'=>sh_author_audit_text($event['object_label'] ?? '',255),
				'author_id'=>sh_author_audit_text($actorId,100),
				'author_label'=>$actorLabel,
				'book_id'=>sh_author_audit_text($event['book_id'] ?? '',100),
				'book_label'=>sh_author_audit_text($event['book_label'] ?? '',255),
				'source'=>$isTrustedApiActor?'legacy_app':'legacy_author',
				'result'=>'success',
				'description'=>sh_author_audit_text($event['description'] ?? '',1000),
				'before_json'=>array_key_exists('before',$event)?sh_author_audit_json($event['before']):null,
				'after_json'=>array_key_exists('after',$event)?sh_author_audit_json($event['after']):null,
				'detail_json'=>sh_author_audit_json($event['detail'] ?? array()),
				'ip_address'=>sh_author_audit_text($ip,45),
				'user_agent'=>sh_author_audit_text($_SERVER['HTTP_USER_AGENT'] ?? '',500),
				'request_id'=>$requestId,
				'previous_hash'=>$previousHash
			);
			$canonical=json_encode($fields,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if($canonical===false) throw new RuntimeException('审计事件无法序列化。');
			$eventHash=hash('sha256',$previousHash."\n".$canonical);
			$fields['event_hash']=$eventHash;
			$columns=implode(', ',array_keys($fields));
			$placeholders=':'.implode(', :',array_keys($fields));
			$insert=$db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
			$insert->execute($fields);
			$id=(int)$db->lastInsertId();
			$head=$db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');
			$head->execute(array('id'=>$id,'hash'=>$eventHash));
			$db->commit();
			return $id>0;
		}catch(Throwable $exception){
			if($db->inTransaction()) $db->rollBack();
			throw $exception;
		}
	}catch(Throwable $exception){
		error_log('作者审计写入失败：'.$exception->getMessage());
		return false;
	}
}
