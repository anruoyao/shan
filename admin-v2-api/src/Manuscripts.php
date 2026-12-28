<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__,2).'/include/chapter-publish.fun.php';
require_once dirname(__DIR__,2).'/include/book-description.fun.php';

/** New entries enter the review queue. No direct public posting, transfer of royalties or ownership. */
final class Manuscripts
{
    public function __construct(private PDO $reader,private Rbac $rbac,private Op $ops)
    {
    }

    public static function categories(PDO $pdo,array $actor): array
    {
        $rows=$pdo->query("SELECT scode,acode,name FROM ay_content_sort WHERE mcode='18' AND status=1 AND scode>0 ORDER BY sorting,scode")->fetchAll();
        return array_values(array_filter($rows,static fn(array $row)=>!isset($actor['_legacy']) || in_array($row['acode'],$actor['_legacy']['areas'],true)));
    }

    public static function text(mixed $value,int $max,bool $required=true): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$max
            || preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x{10000}-\x{10FFFF}]/u',$value)
            || ($required && trim($value)==='')) throw new HttpException(422,'请检查必填内容、长度和纯文本格式，旧站作品表不支持表情等四字节字符。');
        return trim($value);
    }

    public static function paragraphs(PDO $pdo,string $text): string
    {
        $body='<p>'.implode('</p><p>',preg_split('/\R/u',htmlspecialchars($text,ENT_QUOTES,'UTF-8'))).'</p>';
        if (strlen($body)>48000) throw new HttpException(422,'排版后正文超过 48,000 字节，请分章或使用旧编辑器。');
        self::assertLegacyWords($pdo,$body,$text);
        return $body;
    }

    /** The old editor may substitute random alternatives. Do not silently rewrite an editor's correction. */
    public static function assertLegacyWords(PDO $pdo,string ...$texts): void
    {
        foreach ($pdo->query('SELECT `key` FROM ay_jin ORDER BY id DESC') as $rule) {
            foreach (explode(',', $rule['key']) as $word) {
                $word=trim($word);
                if ($word==='') continue;
                foreach ($texts as $text) {
                    if (str_contains($text,$word)) throw new HttpException(409,'正文涉及旧站替换规则，请在原编辑器核对。');
                }
            }
        }
    }

    private function context(PDO $pdo,array $actor,int $book,bool $lock): array
    {
        if (!$book) {
            $this->rbac->requirePermission($actor,'books.read');
            $this->rbac->requirePermission($actor,'books.create');
            if (!isset($actor['_legacy']) || (int)$actor['_legacy']['code']>2147483647
                || $this->rbac->resourceScope($actor,'books','books.read')!==null || $this->rbac->resourceScope($actor,'books','books.create')!==null) {
                throw new HttpException(403,'新建站内书需旧后台登录，并由联动角色授予查看和建书权限。');
            }
            return ['editor'=>$actor['_legacy']['code'],'categories'=>self::categories($pdo,$actor)];
        }
        $params=[$book];
        $scope=BookAccess::where($this->rbac,$actor,$params,'chapters.read','chapters.read.body','chapters.create');
        $row=Op::query($pdo,"SELECT b.id,b.title,b.author,b.uid,b.ucode,b.subscode,b.status,b.update_time FROM ay_content b
            WHERE b.id=? AND b.mcode=18 AND $scope".($lock?' FOR UPDATE':''),$params)->fetch();
        if (!$row) throw new HttpException(404,'作品不存在或没有新增章节权限。');
        if (!preg_match('/^[0-9]{0,12}$/D',(string)$row['subscode'])) throw new HttpException(409,'作品字数需在原系统校正后再新增。');
        return $row;
    }

    public function options(array $actor,int $book): array
    {
        $info=$this->context($this->reader,$actor,$book,false);
        return ['version'=>Op::version($info),'writable'=>Op::ready('EDITORIAL') && getenv('ADMIN_V2_MANUSCRIPTS_ENABLED')==='1',
            'categories'=>$info['categories'] ?? [],'editor'=>$info['editor'] ?? $info['ucode'],'title'=>$info['title'] ?? ''];
    }

    public function create(array $actor,int $book,array $input): array
    {
        if (getenv('ADMIN_V2_MANUSCRIPTS_ENABLED')!=='1') throw new HttpException(503,'新稿创建未开启。');
        $this->context($this->reader,$actor,$book,false);
        $permissions=$book?['books.read','chapters.read','chapters.read.body','chapters.create']:['books.read','books.create'];
        $allowed=$book?['appointment']:['author','category','cover','filename'];
        if (array_diff(array_keys($input),['operationId','version','confirm','body','title',...$allowed])) throw new HttpException(422,'不能指定其他资料。');
        $title=self::text($input['title'] ?? null,255);
        $body=self::text($input['body'] ?? null,$book?48000:4000);
        $cover=$input['cover'] ?? '';
        if ($cover!=='') $permissions[]='media.read';
        $type=$book?'chapter':'book';
        return $this->ops->run('EDITORIAL',$actor,$input,$type.'.create',$type,'0',$book?(string)$book:'',$permissions,
            function(PDO $pdo,array $user) use ($book,$input,$title,$body,$cover) {
                Op::requireInnoDB($pdo,'ay_content',...($book?['ay_article','ay_member_add_update']:[]));
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->beginTransaction();
                $row=$this->context($pdo,$user,$book,true);
                Op::compare($row,$input['version'] ?? null);
                $html=self::paragraphs($pdo,$body);
                if ($book) {
                    $when=$input['appointment'] ?? '';
                    if ($when!=='') {
                        $when=sh_chapter_parse_appointment_time($when);
                        if (!$when || $when<=$pdo->query('SELECT NOW()')->fetchColumn()) throw new HttpException(422,'预约时间应晚于当前北京时间。');
                    }
                    if (Op::query($pdo,'SELECT 1 FROM ay_article WHERE id=? AND xtitle=? LIMIT 1',[$book,$title])->fetchColumn()) {
                        throw new HttpException(409,'同书中已有这个章节标题，请先核对目录。');
                    }
                    Op::query($pdo,'INSERT INTO ay_article (id,xtitle,content,status,cjid,updated_at) VALUES (?,?,?,2,1,NOW())',[$book,$title,$html]);
                    $id=(int)$pdo->lastInsertId();
                    if ($when!=='') Op::query($pdo,'INSERT INTO ay_member_add_update (xid,update_time) VALUES (?,?)',[$id,$when]);
                    $length=(int)$row['subscode']+mb_strlen(strip_tags($html));
                    Op::query($pdo,'UPDATE ay_content SET update_time=NOW(),subscode=? WHERE id=?',[$length,$book]);
                } else {
                    $category=$input['category'] ?? null;
                    $option=array_column($row['categories'],null,'scode');
                    if (!is_int($category) || !isset($option[$category])) throw new HttpException(422,'请在授权区域选择小说栏目。');
                    $author=self::text($input['author'] ?? null,30);
                    $slug=$input['filename'] ?? '';
                    if (!is_string($slug) || !preg_match('/^[a-z][a-z0-9-]{1,79}$/D',$slug)) throw new HttpException(422,'指定一个唯一的英文地址名（2–80 位小写字母、数字和短横线，字母开头）。');
                    if (!is_string($cover)) throw new HttpException(422,'封面格式错误。');
                    if ($cover!=='') $this->ops->requireMedia($cover);
                    if (Op::query($pdo,'SELECT id FROM ay_content WHERE title=? LIMIT 1 FOR UPDATE',[$title])->fetchColumn()
                        || Op::query($pdo,'SELECT id FROM ay_content WHERE filename=? LIMIT 1 FOR UPDATE',[$slug])->fetchColumn()) {
                        throw new HttpException(409,'不能使用该书名或地址，请核对后修改。');
                    }
                    $editor='v2:'.$user['id'];
                    // Explicit URL like the legacy manual field. No fake traffic, author assignment, tags or syndication.
                    Op::query($pdo,"INSERT INTO ay_content(acode,scode,subscode,title,titlecolor,subtitle,filename,author,source,outlink,`date`,ico,
                        pics,picstitle,content,tags,enclosure,keywords,description,status,create_user,update_user,create_time,update_time,
                        gid,mcode,zt,num_zs_month,ucode) VALUES (?,?,'0',?,'','',?,?,'','',NOW(),?,'','',?,'','','',?,2,?,?,NOW(),NOW(),'',18,'','',?)",
                        [$option[$category]['acode'],$category,$title,$slug,$author,$cover,$html,sh_book_description_store(mb_substr($body,0,150)),$editor,$editor,$row['editor']]);
                    $id=(int)$pdo->lastInsertId();
                }
                $pdo->commit();
                return ['created'=>$id,'after'=>['status'=>2,'scheduled'=>!empty($when),'id'=>$id]];
            });
    }
}
