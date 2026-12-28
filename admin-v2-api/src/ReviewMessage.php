<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Review feedback is a single private letter. The route identifies a manuscript,
 * never a client-supplied recipient, label or excerpt. */
final class ReviewMessage
{
    public function __construct(private PDO $reader,private Rbac $rbac,private Op $operations)
    {
    }

    public static function enabled(Rbac $rbac,array $actor): bool
    {
        return $rbac->identity?->unified && isset($actor['_legacy']) && Op::ready('MEMBERS')
            && $rbac->allows((int)$actor['id'],'authors.message');
    }

    private function permissions(int $chapter): array
    {
        return ['books.read','authors.message',...($chapter ? ['chapters.read','chapters.read.body'] : [])];
    }

    private function target(PDO $pdo,array $actor,int $book,int $chapter,bool $lock): array
    {
        if (!self::enabled($this->rbac,$actor)) throw new HttpException(403,'未获得站内信发送授权，或发信服务未开启。');
        $args=[$book];
        $scope=BookAccess::where($this->rbac,$actor,$args,...($chapter ? ['chapters.read','chapters.read.body'] : []));
        // Share locks prevent transfer, deletion or a title change while sending. No book/chapters UPDATE grants for the member writer.
        $share=$lock ? ' LOCK IN SHARE MODE' : '';
        $work=Op::query($pdo,"SELECT b.id,b.title,b.uid,b.acode,b.ucode FROM ay_content b WHERE b.id=? AND $scope$share",$args)->fetch();
        if (!$work) throw new HttpException(404,'作品不存在或不在当前审阅范围。');
        $part=$chapter ? Op::query($pdo,'SELECT xid,xtitle FROM ay_article WHERE id=? AND xid=?'.$share,[$book,$chapter])->fetch() : null;
        if ($chapter && !$part) throw new HttpException(404,'章节不存在或不属于该作品。');
        $authors=Op::query($pdo,'SELECT id,ucode,nickname,status,sign FROM ay_member WHERE ucode=? AND ucode>4 LIMIT 2'.$share,[$work['uid']])->fetchAll();
        if (count($authors)!==1 || (int)$authors[0]['status']!==1 || (int)$authors[0]['sign']===0) {
            throw new HttpException(409,'该作品未绑定唯一且可收信的启用作者。');
        }
        return ['work'=>$work,'chapter'=>$part,'author'=>$authors[0]];
    }

    private static function title(string $value): string
    {
        return trim(preg_replace('/[\s\p{Cc}\p{Cf}]+/u',' ',html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8')));
    }

    public function preview(array $actor,int $book,int $chapter): array
    {
        $row=$this->target($this->reader,$actor,$book,$chapter,false);
        return ['version'=>Op::version($row),'authorId'=>(string)$row['author']['ucode'],
            'nickname'=>LegacyReadModel::publicName($row['author']['nickname']),
            'bookId'=>$book,'bookTitle'=>self::title($row['work']['title']),
            'chapterId'=>$chapter ?: null,'chapterTitle'=>$chapter ? self::title($row['chapter']['xtitle']) : null];
    }

    public function send(array $actor,int $book,int $chapter,array $input): array
    {
        if (array_diff(array_keys($input),['message','version','operationId','confirm'])) {
            throw new HttpException(422,'不接受指定收件人、稿件标题或正文。');
        }
        $message=AuthorNotice::text($input['message'] ?? null);
        $expected=$this->target($this->reader,$actor,$book,$chapter,false);
        Op::compare($expected,$input['version'] ?? null);
        $author=(string)$expected['author']['ucode'];
        $permissions=$this->permissions($chapter);
        return $this->operations->run('MEMBERS',$actor,$input,'author.message.sent','author',$author,(string)$book,$permissions,
            function (PDO $pdo,array $current) use ($book,$chapter,$input,$message,$author,$permissions): array {
                Op::requireInnoDB($pdo,'ay_content','ay_member',...($chapter ? ['ay_article'] : []));
                $pdo->beginTransaction();
                $row=$this->target($pdo,$current,$book,$chapter,true);
                Op::compare($row,$input['version'] ?? null);
                $p=$current['_legacy'];
                $live=$this->rbac->identity->directoryPolicy($p['id'],$p['code']);
                if ($p['created']!==$live['created'] || $p['count']!==$live['count'] || !in_array($row['work']['acode'],$live['areas'],true)
                    || (!LegacyIdentity::fullAccess($live) && !in_array((string)$row['work']['ucode'],['0',$live['code']],true))) {
                    throw new HttpException(403,'审阅范围或发信授权已变化。');
                }
                foreach ($permissions as $grant) {
                    if (!LegacyIdentity::permits($live,$grant)) throw new HttpException(403,'审阅或发信授权已变化。');
                }
                $title=self::title($row['work']['title']);
                $context="关联作品：《{$title}》（作品 #{$book}）";
                if ($chapter) {
                    $part=self::title($row['chapter']['xtitle']);
                    $context.="\n关联章节：《{$part}》（章节 #{$chapter}）";
                }
                $notice=AuthorNotice::send($pdo,$current,(int)$author,'custom',$input['operationId'],
                    $context."\n\n编辑说明：\n".$message,$book,htmlspecialchars($title,ENT_QUOTES,'UTF-8'));
                $pdo->commit();
                return ['notice'=>$notice,'after'=>['sent'=>true,'chapterId'=>$chapter ?: null]];
            });
    }
}
