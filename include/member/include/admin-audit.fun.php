<?php

// Best-effort bridge for legacy admin writes into the Admin V2 append-only audit chain.
// This intentionally uses the separate ADMIN_V2_* connection and records the legacy admin session identity.
function sh_admin_audit_text($value, $max)
{
	$text=trim((string)$value);
	return function_exists('mb_substr')?mb_substr($text,0,$max,'UTF-8'):substr($text,0,$max);
}

function sh_admin_audit_safe_value($value, $depth=0)
{
	if($depth>8) return '[已省略]';
	if(is_object($value)) $value=get_object_vars($value);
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
			?'[已脱敏]':sh_admin_audit_safe_value($item,$depth+1);
	}
	return $safe;
}

function sh_admin_audit_json($value)
{
	$value=sh_admin_audit_safe_value($value);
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

function sh_admin_audit_append($event)
{
	return sh_admin_audit_append_batch(array($event));
}

function sh_admin_audit_append_batch($events, $captureHeaders=true)
{
	try{
		if(!is_array($events) || !$events) return true;
		$actor=session('id');
		if((!is_string($actor) && !is_int($actor)) || !ctype_digit((string)$actor) || (int)$actor<=0){
			throw new RuntimeException('后台管理会话缺少有效管理员身份。');
		}
		$actorId=(string)(int)$actor;
		$actorLabel='管理员#'.$actorId;
		$roles=session('rcodes');
		if(!is_array($roles)) $roles=array();
		$roleCodes=array();
		foreach($roles as $role){
			if(is_scalar($role)) $roleCodes[]=sh_admin_audit_text($role,64);
		}

		$dsn=getenv('ADMIN_V2_AUDIT_DSN');
		$user=getenv('ADMIN_V2_AUDIT_DB_USER');
		$password=getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
		if(!is_string($dsn) || $dsn==='' || !is_string($user) || $user===''){
			throw new RuntimeException('未配置独立 ADMIN_V2_AUDIT_DSN / ADMIN_V2_AUDIT_DB_USER。');
		}
		$db=new PDO($dsn,$user,is_string($password)?$password:'',array(
			PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES=>false,
			PDO::ATTR_TIMEOUT=>2
		));
		$db->exec('SET SESSION innodb_lock_wait_timeout=2');
		$db->beginTransaction();
		try{
			$chain=$db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
			if(!$chain) throw new RuntimeException('审计链状态行缺失。');
			$previousHash=(string)$chain['last_hash'];
			$insertSql='INSERT INTO ay_v2_audit_events (event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action, object_type, object_id, object_label, author_id, author_label, book_id, book_label, source, result, description, before_json, after_json, detail_json, ip_address, user_agent, request_id, previous_hash, event_hash) VALUES (:event_id, :occurred_at, :actor_type, :actor_id, :actor_label, :actor_roles, :action, :object_type, :object_id, :object_label, :author_id, :author_label, :book_id, :book_label, :source, :result, :description, :before_json, :after_json, :detail_json, :ip_address, :user_agent, :request_id, :previous_hash, :event_hash)';
			$insert=$db->prepare($insertSql);
			$head=$db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');
			$requestId=$captureHeaders ? (string)($_SERVER['HTTP_X_REQUEST_ID'] ?? '') : '';
			if(!preg_match('/\A[a-zA-Z0-9_-]{32}\z/D',$requestId)) $requestId=bin2hex(random_bytes(16));
			$ip=(string)($_SERVER['REMOTE_ADDR'] ?? '');
			if(!filter_var($ip,FILTER_VALIDATE_IP)) $ip='';
			$agent=$captureHeaders ? sh_admin_audit_text($_SERVER['HTTP_USER_AGENT'] ?? '',500) : '';
			foreach($events as $event){
				if(!is_array($event)) throw new RuntimeException('审计事件参数无效。');
				$now=new DateTime('now',new DateTimeZone('UTC'));
				$authorId=sh_admin_audit_text($event['author_id'] ?? '',100);
				$fields=array(
					'event_id'=>bin2hex(random_bytes(16)),
					'occurred_at'=>$now->format('Y-m-d H:i:s.u'),
					'actor_type'=>'admin',
					'actor_id'=>$actorId,
					'actor_label'=>$actorLabel,
					'actor_roles'=>sh_admin_audit_json($roleCodes),
					'action'=>sh_admin_audit_text($event['action'] ?? 'admin.member.write',100),
					'object_type'=>sh_admin_audit_text($event['object_type'] ?? 'member',64),
					'object_id'=>sh_admin_audit_text($event['object_id'] ?? '',100),
					'object_label'=>sh_admin_audit_text($event['object_label'] ?? '',255),
					'author_id'=>$authorId,
					'author_label'=>sh_admin_audit_text($event['author_label'] ?? '',160),
					'book_id'=>sh_admin_audit_text($event['book_id'] ?? '',100),
					'book_label'=>sh_admin_audit_text($event['book_label'] ?? '',255),
					'source'=>'legacy_admin',
					'result'=>'success',
					'description'=>sh_admin_audit_text($event['description'] ?? '',1000),
					'before_json'=>array_key_exists('before',$event)?sh_admin_audit_json($event['before']):null,
					'after_json'=>array_key_exists('after',$event)?sh_admin_audit_json($event['after']):null,
					'detail_json'=>sh_admin_audit_json($event['detail'] ?? array()),
					'ip_address'=>sh_admin_audit_text($ip,45),
					'user_agent'=>$agent,
					'request_id'=>$requestId,
					'previous_hash'=>$previousHash
				);
				$canonical=json_encode($fields,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				if($canonical===false) throw new RuntimeException('审计事件无法序列化。');
				$eventHash=hash('sha256',$previousHash."\n".$canonical);
				$fields['event_hash']=$eventHash;
				$insert->execute($fields);
				$id=(int)$db->lastInsertId();
				if($id<=0) throw new RuntimeException('审计事件没有获得有效编号。');
				$head->execute(array('id'=>$id,'hash'=>$eventHash));
				if($head->rowCount()!==1) throw new RuntimeException('审计链状态行未能更新。');
				$previousHash=$eventHash;
			}
			$db->commit();
			return true;
		}catch(Throwable $exception){
			if($db->inTransaction()) $db->rollBack();
			throw $exception;
		}
	}catch(Throwable $exception){
		error_log('后台会员审计写入失败：'.get_class($exception));
		return false;
	}
}

function sh_admin_audit_member_snapshot($row)
{
	if(is_object($row)) $row=get_object_vars($row);
	if(!is_array($row) || !$row) return null;
	// Immutable snapshots avoid names/contact data and never store credentials.
	$fields=array('id','ucode','status','gid','score','jinbi','sign','validdate','mka','mka_date','activation','register_time','last_login_time','login_count');
	$snapshot=array();
	foreach($fields as $field){
		if(array_key_exists($field,$row)) $snapshot[$field]=$row[$field];
	}
	return $snapshot;
}

function sh_admin_audit_member_event($action,$row,$before,$after,$description,$detail=array())
{
	if(is_object($row)) $row=get_object_vars($row);
	$row=is_array($row)?$row:array();
	$ucode=(string)($row['ucode'] ?? '');
	$label=$ucode!==''?'会员#'.$ucode:'会员';
	$isAuthor=!empty($row['sign']);
	return array(
		'action'=>$action,
		'object_type'=>$isAuthor?'author':'member',
		'object_id'=>(string)($row['id'] ?? $ucode),
		'object_label'=>$label,
		'author_id'=>$isAuthor?$ucode:'',
		'author_label'=>$isAuthor?('作者#'.$ucode):'',
		'before'=>$before,
		'after'=>$after,
		'description'=>$description,
		'detail'=>$detail
	);
}
?>
