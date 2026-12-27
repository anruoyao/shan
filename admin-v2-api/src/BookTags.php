<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Old tag tables are MyISAM, without a unique name or membership constraint.
 * The caller holds short table locks from re-reading the book through verification.
 * Any failure after the first mutation is indeterminate, never a safe retry. */
final class BookTags
{
    public static function enabled(): bool
    {
        return Op::ready('EDITORIAL') && getenv('ADMIN_V2_TAGS_ENABLED')==='1';
    }

    private static function split(mixed $text): array
    {
        $text=Manuscripts::text($text,500,false);
        if ($text==='') return [];
        $items=array_map('trim',explode(',',str_replace('，',',',$text)));
        $seen=[];
        foreach ($items as $name) {
            $key=mb_strtolower($name);
            if (!preg_match('/^[\p{Han}a-zA-Z0-9_· -]{1,40}$/uD',$name) || isset($seen[$key]) || count($seen)>=20) {
                throw new HttpException(422,'最多 20 个不同标签，每个 1–40 字，只用汉字、字母、数字、空格、间隔号、短横线或下划线。');
            }
            $seen[$key]=true;
        }
        return $items;
    }

    public static function change(PDO $db,array $user,array $book,array $changes): array
    {
        $id=(int)$book['id'];
        $category=$changes['scode'] ?? null;
        if (!is_int($category) || count($changes)!==2 || !isset($changes['tags']) || !Op::query($db,
            "SELECT 1 FROM ay_content_sort WHERE scode=? AND mcode='18' AND acode=? AND status=1",[$category,$book['acode']])->fetchColumn()) {
            throw new HttpException(422,'请核对本区小说栏目与标签。');
        }
        $next=self::split($changes['tags']);
        $value=implode(',',$next);
        if ($category===(int)$book['scode'] && $value===$book['tags']) throw new HttpException(422,'栏目或标签没有变化。');
        $old=self::split($book['tags']);
        $links=Op::query($db,'SELECT tid,tag,scode FROM ay_taglist WHERE id=? ORDER BY tid LIMIT 21',[$id])->fetchAll();
        $prior=array_column($links,null,'tag');
        if (count($links)!==count($old) || count($prior)!==count($old) || array_diff($old,array_column($links,'tag'))) {
            throw new HttpException(409,'标签列表与作品索引不一致，请先核对旧索引。');
        }
        $all=array_unique([...$old,...$next]);
        if (count(array_unique(array_map('mb_strtolower',$all)))!==count($all)) throw new HttpException(409,'不能只改标签大小写。');
        $ids=[];
        foreach ($all as $name) {
            $index=Op::query($db,'SELECT id,tag FROM ay_tagindex WHERE tag=? LIMIT 2',[$name])->fetchAll();
            if (count($index)>1 || ($index && $index[0]['tag']!==$name) || (isset($prior[$name]) && (!$index
                || $index[0]['id']!==$prior[$name]['tid'] || $prior[$name]['scode']!==$book['scode']))) {
                throw new HttpException(409,'存在重复标签、失效编号或不一致的栏目，请先核对。');
            }
            if ($index) $ids[$name]=$index[0]['id'];
        }
        // No business rejection beyond this point: table lock spans all writes and verification.
        Op::query($db,'UPDATE ay_content AS b SET tags=?,scode=?,update_user=?,update_time=NOW() WHERE b.id=?',
            [$value,$category,'v2:'.$user['id'],$id]);
        foreach ($next as $name) {
            if (isset($ids[$name])) continue;
            Op::query($db,'INSERT INTO ay_tagindex(tag,`count`,total,create_time) VALUES (?,0,0,NOW())',[$name]);
            $ids[$name]=(int)$db->lastInsertId();
        }
        foreach (array_diff($old,$next) as $name) {
            Op::query($db,'DELETE FROM ay_taglist WHERE id=? AND tid=?',[$id,$ids[$name]]);
        }
        if ($category!==(int)$book['scode']) Op::query($db,'UPDATE ay_taglist SET scode=? WHERE id=?',[$category,$id]);
        foreach (array_diff($next,$old) as $name) {
            Op::query($db,'INSERT INTO ay_taglist(tid,id,scode,tag) VALUES (?,?,?,?)',[$ids[$name],$id,$category,$name]);
        }
        foreach ($ids as $tid) {
            $total=(int)Op::query($db,'SELECT COUNT(*) FROM ay_taglist WHERE tid=?',[$tid])->fetchColumn();
            if (!$total) Op::query($db,'DELETE FROM ay_tagindex WHERE id=?',[$tid]);
            else Op::query($db,'UPDATE ay_tagindex SET total=? WHERE id=?',[$total,$tid]);
        }
        $actual=Op::query($db,'SELECT tag,tid,scode FROM ay_taglist WHERE id=?',[$id])->fetchAll();
        $saved=Op::query($db,'SELECT b.tags,b.scode FROM ay_content b WHERE b.id=?',[$id])->fetch();
        if (count($actual)!==count($next) || array_diff($next,array_column($actual,'tag')) || $saved['tags']!==$value || $saved['scode']!==$category) {
            throw new \RuntimeException('Tag write requires reconciliation');
        }
        foreach ($actual as $link) {
            if ($link['scode']!==$category || $link['tid']!==($ids[$link['tag']] ?? null)) throw new \RuntimeException('Tag link mismatch');
        }
        return ['before'=>['scode'=>$book['scode'],'tagCount'=>count($old)],'after'=>['scode'=>$category,'tagCount'=>count($next)]];
    }
}
