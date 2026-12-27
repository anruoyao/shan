<?php
declare(strict_types=1);

// Exercise the site's own mysqli path without loading any site credentials.
namespace core\basic {
    final class Config
    {
        public static function get(string $key): mixed
        {
            if ($key === 'database') throw new \LogicException('No site connection permitted.');
            return null;
        }
    }
}

namespace {
    use Shan\AdminV2\AuthorNotice;

    require __DIR__.'/isolated-console.php';
    define('ROOT_PATH', dirname(__DIR__, 2));
    require ROOT_PATH.'/core/database/Builder.php';
    require ROOT_PATH.'/core/database/Mysqli.php';
    require ROOT_PATH.'/include/member/include/member.fun.php';
    require ROOT_PATH.'/include/member/include/author-inbox.fun.php';
    require ROOT_PATH.'/include/member/include/author-comments.fun.php';
    require ROOT_PATH.'/include/author-comment-notice.fun.php';
    require ROOT_PATH.'/include/reader-tip.fun.php';

    // Use only the socket-only schema pair already checked by isolated-console.php.
    // The independent bridge sees the real fixture chain, not our session's TEMPORARY tables.
    foreach (['DSN','DB_USER','DB_PASSWORD'] as $field) {
        putenv('ADMIN_V2_AUDIT_'.$field.'='.getenv('ADMIN_V2_'.$field));
    }
    $auditReader = Shan\AdminV2\Database::connect();
    $start = (int)$auditReader->query('SELECT last_event_id FROM ay_v2_audit_chain WHERE id=1')->fetchColumn();
    $_SERVER['HTTP_USER_AGENT'] = 'fixture-header-must-not-appear';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'fixture-header-must-not-appear';

    function is_mobile(): bool { return false; }
    function pbcode($group,$name): string { return "?{$group}/{$name}/"; }
    function session(string $name, mixed $value = null): mixed
    {
        if ($value !== null) $_SESSION[$name] = $value;
        return $_SESSION[$name] ?? null;
    }
    function error(string $message): never { throw new RuntimeException($message, http_response_code()); }
    final class InboxResult extends RuntimeException {}
    function app_api_fail(int $code, string $message): never { throw new InboxResult($message, $code); }
    function app_api_ok(array $data, string $message): never { throw new InboxResult($message, 200); }
    function receipt(int $expected, callable $action): void
    {
        try { $action(); } catch (InboxResult $result) {
            checkConsole($expected===$result->getCode(), 'unexpected receipt: '.$result->getMessage());
            return;
        }
        throw new RuntimeException('Missing reader receipt');
    }

    preg_match('/unix_socket=([^;]+)/', getenv('ADMIN_V2_LEGACY_DSN'), $socket);
    $link = new mysqli('localhost', getenv('ADMIN_V2_LEGACY_DB_USER'), getenv('ADMIN_V2_LEGACY_DB_PASSWORD'),
        'shan_v2_legacy_fixture', 0, $socket[1]);
    $link->set_charset('utf8'); // Also test four-byte editor letters on old connections.
    $dsql = new class($link) extends \core\database\Mysqli {
        public function __construct(mysqli $link) { $this->master = $this->slave = $link; }
    };
    $rmb2jinbi = 100;
    $id = random_int(300000, 900000);
    $reader = $id + 1000000;
    $author = $reader + 1;
    $book = $reader + 2000000;
    $user = ['id'=>$id,'ucode'=>$reader];
    $member = "ucode IN ($reader,$author)";
    $cleanup = [
        'ay_author_notice'=>"author_uid IN ($reader,$author)", 'ay_reader_tip_event'=>$member,
        'ay_score_ticket_event'=>$member, 'ay_score_ticket_lock'=>$member, 'ay_score_ticket_member'=>$member,
        'ay_member_comment'=>"contentid=$book", 'ay_member_xidcmt'=>"xid=$book", 'ay_article'=>"xid=$book",
        'ay_content'=>"id=$book", 'ay_member'=>"$member OR id IN ($id,".($id+1).')',
    ];
    foreach ($cleanup as $table=>$where) {
        checkConsole(!$legacy->query("SELECT 1 FROM $table WHERE $where")->fetchColumn(),'unused fixture: '.$table);
    }
    try {
        fixtureRow($legacy, 'ay_member', $user+['status'=>1,'nickname'=>'书海','username'=>'reader'.$id,'jinbi'=>1000]);
        fixtureRow($legacy, 'ay_member', ['id'=>$id+1,'ucode'=>$author,'status'=>1,'sign'=>2,'username'=>'author'.$id]);
        fixtureRow($legacy, 'ay_content', ['id'=>$book,'uid'=>$author,'title'=>'长风 &amp; 星辰','mcode'=>18,'status'=>1]);
        fixtureRow($legacy, 'ay_score_ticket_member', ['ucode'=>$reader,'tickets_monthly'=>1,'tickets_recommend'=>1,'tickets_urge'=>1]);
        fixtureRow($legacy, 'ay_score_ticket_member', ['ucode'=>$author,'tickets_recommend'=>1]);
        $all = static fn()=>sh_inbox_data($dsql,$author,'all',false);
        foreach (['monthly','recommend','urge'] as $type) {
            $key=bin2hex(random_bytes(16));
            $vote=static fn()=>sh_score_ticket_mutate($dsql,$user,'vote',$type,$book,$key);
            receipt(200,$vote);
            receipt(200,$vote);
        }
        receipt(409,static fn()=>sh_score_ticket_mutate($dsql,$user,'vote','monthly',$book,bin2hex(random_bytes(16))));
        receipt(200,static fn()=>sh_score_ticket_mutate($dsql,['ucode'=>$author,'id'=>$id+1],'vote','recommend',$book,bin2hex(random_bytes(16))));
        $legacy->exec("UPDATE ay_member SET nickname=username WHERE ucode=$reader");
        $tip=static fn()=>sh_reader_tip_mutate($dsql,$user,$book,88,$key);
        receipt(200,$tip);
        receipt(200,$tip);
        receipt(409,static fn()=>sh_reader_tip_mutate($dsql,$user,$book,5000,bin2hex(random_bytes(16))));
        $votes=$all();
        checkConsole(array_column($votes['items'],'kind')===['tip','urge','recommend','monthly'] && $votes['counts']['reader']===4,
            'one per successful event, no duplicate, own or failed vote');
        checkConsole($votes['items'][0]['sender_name']==='书友' && str_contains($votes['items'][0]['body'],'88')
            && $votes['items'][1]['sender_name']==='书海' && $votes['items'][1]['book_title']==='长风 & 星辰','public name and safe snapshot');
        $letter=static function(int $uid, string $kind='custom') use ($legacy,$book): void {
            $legacy->beginTransaction();
            AuthorNotice::send($legacy, ['username'=>'青山'], $uid, $kind, bin2hex(random_bytes(16)),
                "你好 🌊\n{pboot:sitename} [测试] <b>文字</b>", $kind==='custom'?0:$book);
            $legacy->commit();
        };
        $letter($reader);
        for ($i=0; $i<16; ++$i) $letter($author);
        $page=$all();
        $text=sh_inbox_escape($page['items'][0]['body']);
        checkConsole(str_contains($text,'🌊') && !preg_match('/[{}<>\[\]]/u',$text),'template and HTML escaping');
        $older=sh_inbox_data($dsql,$author,'all',false,$page['older']);
        $newer=sh_inbox_data($dsql,$author,'all',false,0,$older['newer']);
        checkConsole(count($page['items'])===15 && count($older['items'])===5 && $newer['items']===$page['items']
            && $page['counts']['editor']===16 && $page['counts']['all']===20,'bidirectional paging and recipient boundary');
        $_SESSION=['pboot_ucode'=>$author];
        $_POST=['notice_action'=>'read','notice_id'=>$page['through']];
        $_SERVER['REQUEST_METHOD']='POST';
        try { sh_inbox_mark($dsql,$author,'all',$_POST); throw new RuntimeException('CSRF missing'); }
        catch (RuntimeException $e) { checkConsole($e->getCode()===403 && $all()['counts']['all']===20,'csrf required'); }
        $_POST['author_csrf_token']=author_csrf_token();
        $mark=static fn($tab,$action,$target)=>sh_inbox_mark($dsql,$author,$tab,['notice_action'=>$action,'notice_id'=>$target]);
        $other=sh_inbox_data($dsql,$reader,'all',true)['through'];
        $mark('all','read',$other);
        $mark('reader','read',$page['through']);
        checkConsole(sh_inbox_data($dsql,$reader,'all',true)['through']===$other && $all()['counts']['all']===20,'read scoped to recipient and tab');
        $letter($author);
        $mark('editor','read_all',$page['through']);
        checkConsole(count(sh_inbox_data($dsql,$author,'editor',true)['items'])===1 && $all()['counts']['all']===5,'new mail survives read all');
        checkConsole($mark('reader','open',$votes['through'])===author_book_url('yc_info',$book) && $all()['counts']['reader']===3,'open marks read');
        fixtureRow($legacy,'ay_article',['xid'=>$book,'id'=>$book,'status'=>1,'xtitle'=>'第一章']);
        foreach (['book','paragraph'] as $type) {
            for ($i=0;$i<21;++$i) {
                if ($type==='book') {
                    fixtureRow($legacy,'ay_member_comment',['contentid'=>$book,'uid'=>$id,'status'=>'1','comment'=>'新书评','pid'=>0,'puid'=>0]);
                } else {
                    fixtureRow($legacy,'ay_member_xidcmt',['xid'=>$book,'idx'=>7,'uid'=>$reader,'comment'=>'新段评','update_time'=>'2026-01-01 12:00:00']);
                }
                if (!$i) $focus=(int)$legacy->lastInsertId();
            }
            $notify=static fn()=>$type==='book' ? sh_author_notice_review($dsql,$focus,$book,$id,$reader)
                : sh_author_notice_paragraph($dsql,$focus,$book,7,$reader);
            $notify()?->auditReader($dsql,true);
            checkConsole($notify()===null,'duplicate public comments have no second receipt');
            $url=$mark('reader','open',$all()['through']);
            checkConsole($url===author_book_url('yc_comments',$book)."&type=$type&focus=$focus#comment-$focus",'private comment target');
            parse_str(parse_url($url,PHP_URL_QUERY),$_GET);
            $_SERVER['REQUEST_METHOD']='GET';
            $found=author_comments_page($dsql,$author,$book);
            checkConsole($found['current']===2 && !$found['missingFocus'] && (int)$found['rows'][0]['id']===$focus,'locate older comment');
            checkConsole(author_comments_page($dsql,$reader,$book)['missingFocus'],'focus cannot bypass ownership');
            if ($type==='paragraph') {
                $legacy->exec("UPDATE ay_member_xidcmt SET idx=idx+2147483648 WHERE id=$focus AND xid=$book");
                checkConsole(author_comments_page($dsql,$author,$book)['missingFocus'],'deleted paragraph has no target');
            }
            $_SERVER['REQUEST_METHOD']='POST';
        }
        $events=static fn()=>$auditReader->query("SELECT * FROM ay_v2_audit_events WHERE id>$start AND book_id='$book'
            AND object_type='author_notice' ORDER BY id")->fetchAll();
        $deliveries=$events();
        $ids=$legacy->query("SELECT id FROM ay_author_notice WHERE author_uid=$author AND book_id=$book ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        checkConsole(array_column($deliveries,'action')===array_map(fn($kind)=>'author.notice.'.$kind,
            ['monthly','recommend','urge','tip','review','paragraph']) && array_column($deliveries,'object_id')===array_map('strval',$ids),
            'one audit per committed notice; retries, failed votes, self-votes and reads are not deliveries');
        $archive=new Shan\AdminV2\Archive($auditReader);
        $valid=new ReflectionMethod($archive,'validEvent');
        foreach ($deliveries as $i=>$event) {
            checkConsole($event['source']===($i<4?'legacy_member_app':'legacy_member_web') && $event['actor_type']==='member'
                && $event['actor_id']===(string)$reader && $event['author_id']===(string)$author && $event['result']==='success'
                && $event['detail_json']==='[]' && $event['after_json']==='null' && $event['before_json']==='null'
                && $valid->invoke($archive,$event), 'source, actor, recipient, minimal detail and archive verification');
        }
        checkConsole(!preg_match('/fixture-header|书海|长风|新书评|新段评|88 金币|reader'.$id.'/u',json_encode($deliveries,JSON_UNESCAPED_UNICODE)),
            'no requester headers, names, bodies, amount or title in bridge audit');
        $legacy->exec("UPDATE ay_content SET uid=$reader WHERE id=$book");
        checkConsole($mark('all','open',$votes['through'])===null && $all()['counts']['reader']===3,'transferred book loses link');
        $mark('all','read_all',$all()['through']);
        checkConsole(!$all()['counts']['all'] && !sh_inbox_data($dsql,$author,'all',true)['items'],'all read without deleting');
        // An unavailable audit connection after payment cannot trigger a retry or roll back a delivery.
        $legacy->exec("UPDATE ay_content SET uid=$author WHERE id=$book");
        putenv('ADMIN_V2_AUDIT_DSN');
        $failureKey=bin2hex(random_bytes(16));
        $repeat=static fn()=>sh_reader_tip_mutate($dsql,$user,$book,5,$failureKey);
        receipt(200,$repeat);
        receipt(200,$repeat);
        checkConsole($all()['counts']['reader']===1 && (int)$legacy->query("SELECT jinbi FROM ay_member WHERE ucode=$reader")->fetchColumn()===907
            && count($events())===6,'audit outage never causes another debit or a false receipt');
        echo "PASS reader transactions, audit deliveries, inbox privacy, navigation, pagination, unread bounds and transfers\n";
    } finally {
        if ($legacy->inTransaction()) $legacy->rollBack();
        foreach ($cleanup as $table=>$where) $legacy->exec("DELETE FROM $table WHERE $where");
    }
}
