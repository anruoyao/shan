<?php
declare(strict_types=1);

namespace core\basic {
    /** No application configuration is loaded by this integration test. */
    final class Config
    {
        public static function get(string $key): mixed
        {
            return $key==='database.type' ? 'mysqli' : false;
        }
    }
}

namespace {
    use Shan\AdminV2\Archive;

    const DESK_TEST='mysql:host=127.0.0.1;port=13306;dbname=shan_admin_v2_test;charset=utf8mb4';
    if (PHP_SAPI!=='cli' || getenv('ADMIN_V2_ALLOW_ISOLATED_TEST')!=='shan_admin_v2_test'
        || getenv('ADMIN_V2_AUDIT_DSN')!==DESK_TEST || getenv('ADMIN_V2_DSN')!==DESK_TEST
        || getenv('ADMIN_V2_AUDIT_DB_USER')!=='shan_legacy_audit' || getenv('ADMIN_V2_DB_USER')!=='shan_admin_v2') exit(2);
    require dirname(__DIR__,2).'/include/member/include/admin-desk-audit.fun.php';
    require dirname(__DIR__).'/src/Archive.php';
    function session(string $field): mixed
    {
        return ['id'=>$GLOBALS['operator'],'rcodes'=>['desk_fixture']][$field] ?? null;
    }
    $operator=random_int(1200000000,2000000000);
    $reader=new PDO(DESK_TEST,getenv('ADMIN_V2_DB_USER'),getenv('ADMIN_V2_DB_PASSWORD'),[
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $driver=new class {
        public bool $committed=true;
        public function insertId(): int { return 451; }
        public function query(string $sql,string $role,mixed $dbname,bool $throw): object
        {
            if ($sql!=='SELECT @@SESSION.autocommit' || $role!=='master' || !$throw) throw new LogicException();
            return new class($this->committed) {
                public function __construct(private bool $committed) {}
                public function fetch_row(): array { return [(int)$this->committed]; }
                public function free(): void {}
            };
        }
    };
    $_SERVER['HTTP_USER_AGENT']='not_capture_me';
    $_SERVER['HTTP_X_REQUEST_ID']=str_repeat('z',32);
    $_POST=['password'=>'not_capture_me','url'=>'not_capture_me','adbody'=>'not_capture_me'];
    $min=(int)$reader->query('SELECT COALESCE(MAX(id),0) FROM ay_v2_audit_events')->fetchColumn();
    $driver->committed=false;
    sh_admin_desk_receipt($driver,'site.updated',1);
    $driver->committed=true;
    if (sh_admin_desk_events('site.not_capture_me',[1]) || sh_admin_desk_events('site.updated',['not_capture_me','-1',0,[],true])) {
        throw new RuntimeException('Only known actions and confirmed numeric ids are allowed.');
    }
    sh_admin_desk_receipt($driver,'link.created',null);
    sh_admin_desk_receipt($driver,'distribution.granted',range(201,253));
    sh_legacy_admin_content_audit($driver,[['id'=>260,'source'=>251,'model'=>'18']]);
    sh_legacy_admin_content_audit($driver,[['id'=>301],['id'=>302]],12);
    $q=$reader->prepare("SELECT * FROM ay_v2_audit_events WHERE id>? AND source='legacy_admin' AND actor_id=? ORDER BY id");
    $q->execute([$min,(string)$operator]);
    $items=$q->fetchAll();
    $archive=new Archive($reader);
    $valid=new ReflectionMethod(Archive::class,'validEvent');
    if (count($items)!==56 || $items[0]['object_id']!=='451' || $items[54]['action']!=='content.copied'
        || $items[55]['action']!=='content.batch_insert_receipt' || $items[55]['object_id']!=='301') {
        throw new RuntimeException('One receipt per known result only, not one per requested ID.');
    }
    foreach ($items as $index=>$event) {
        if ($event['user_agent']!=='' || $event['request_id']===$_SERVER['HTTP_X_REQUEST_ID']
            || str_contains(json_encode($event,JSON_THROW_ON_ERROR),'not_capture_me') || !$valid->invoke($archive,$event)) {
            throw new RuntimeException('Receipt must be private and verifiable.');
        }
        if ($index>0 && $index<54 && ($event['book_id']!==(string)(200+$index) || $event['action']!=='legacy.distribution.granted')) {
            throw new RuntimeException('Batch book reference mismatch.');
        }
    }
    echo "PASS guarded legacy receipts, 50+3, safe projection, no transaction guesses, archive compatibility\n";
}
