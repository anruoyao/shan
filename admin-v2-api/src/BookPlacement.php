<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Topic index and editorial ownership are deliberate, separate operations, not text fields. */
final class BookPlacement
{
    public static function enabled(string $kind): bool
    {
        return Op::ready('EDITORIAL') && getenv('ADMIN_V2_'.match ($kind) {
            'topics'=>'TOPICS','assign'=>'ASSIGN','schedule'=>'SCHEDULE',
        }.'_ENABLED')==='1';
    }

    public static function editors(PDO $db,string $area): array
    {
        // Only active, unambiguous old operators entitled to edit books in this area.
        return Op::query($db,"SELECT CAST(u.ucode AS UNSIGNED) AS code,u.username AS label FROM ay_user u
            WHERE u.status=1 AND u.ucode REGEXP '^[1-9][0-9]{0,9}$' AND CAST(u.ucode AS UNSIGNED)<=2147483647
            AND NOT EXISTS (SELECT 1 FROM ay_user d WHERE d.ucode=u.ucode AND d.id<>u.id)
            AND ((u.id=1 AND u.ucode='10001') OR (u.id<>1 AND u.ucode<>'10001' AND EXISTS(
                SELECT 1 FROM ay_user_role r JOIN ay_role a ON r.rcode=a.rcode
                JOIN ay_role_level l ON l.rcode=a.rcode JOIN ay_role_area z ON z.rcode=a.rcode
                WHERE r.ucode=u.ucode AND z.acode=? AND l.level='/Sort/index')))
            ORDER BY u.ucode LIMIT 500",[$area])->fetchAll();
    }

    public static function assign(PDO $db,array $user,array $row,mixed $code): array
    {
        if (!self::enabled('assign') || !LegacyIdentity::fullAccess($user['_legacy'] ?? null)) throw new HttpException(403,'当前身份不可转派责编。');
        if (!is_int($code) || $code===(int)$row['ucode'] || !in_array($code,array_column(self::editors($db,$row['acode']),'code'),true)) {
            throw new HttpException(422,'请选择同区域内有权接管作品的其他责编。');
        }
        if (Op::query($db,"SELECT 1 FROM ay_book_contract WHERE book_id=? AND status IN ('pending_editor','pending_author') LIMIT 1 FOR UPDATE",[$row['id']])->fetchColumn()) {
            throw new HttpException(409,'请先核实该作品的待确认签约。');
        }
        Op::query($db,'UPDATE ay_content SET ucode=?,update_user=?,update_time=NOW() WHERE id=?',[$code,'v2:'.$user['id'],$row['id']]);
        return ['before'=>['editor'=>$row['ucode']],'after'=>['editor'=>$code]];
    }

    public static function schedule(PDO $db,array $row,mixed $when): array
    {
        $old=$row['appointments'][0]['update_time'] ?? '';
        $now=$db->query('SELECT NOW()')->fetchColumn();
        if (!self::enabled('schedule') || count($row['appointments'])!==1 || !sh_chapter_appointment_editable($row['status'],$old,$now)) {
            throw new HttpException(409,'仅可调整待审或已审待发布章节的一条未来预约。');
        }
        $when=sh_chapter_parse_appointment_time($when);
        if (!$when || $when<=$now || $when===$old) throw new HttpException(422,'请设置与原来不同的未来时间。');
        $change=Op::query($db,'UPDATE ay_member_add_update SET update_time=? WHERE idx=? AND xid=? AND update_time=? AND update_time>NOW() AND ?>NOW()',
            [$when,$row['appointments'][0]['idx'],$row['xid'],$old,$when]);
        if ($change->rowCount()!==1) throw new HttpException(409,'预约已变更或到期。');
        return ['before'=>['schedule'=>$old],'after'=>['schedule'=>$when,'status'=>$row['status']]];
    }

    public static function topics(PDO $db): array
    {
        return $db->query('SELECT scode AS code,name AS label,status,pcode FROM ay_zt ORDER BY pcode,sorting,scode LIMIT 1001')->fetchAll();
    }

    public static function selection(string $value): ?array
    {
        if ($value==='') return [];
        if (!preg_match('/^,(?:[1-9][0-9]{0,9},)+$/D',$value)) return null;
        $codes=array_map('intval',explode(',',trim($value,',')));
        return count($codes)===count(array_unique($codes))?$codes:null;
    }

    public static function index(PDO $db,int $id): string
    {
        return (string)Op::query($db,'SELECT zt FROM ay_ztlist WHERE id=?',[$id])->fetchColumn();
    }

    /** A withdrawal keeps the book's list so a later approval can rebuild the public index. */
    public static function reviewIssue(PDO $db,array $row): string
    {
        $topics=self::selection((string)$row['zt']);
        if ($topics===null) return '专题编号格式异常，请在旧后台核对。';
        $indexed=Op::query($db,'SELECT zt FROM ay_ztlist WHERE id=?',[$row['id']])->fetchColumn();
        $expected=(int)$row['status']===1 && $topics ? $row['zt'] : false;
        if ($indexed!==$expected) return '作品与公开专题索引不一致，请先复核。';
        if ($topics && (int)$row['status']!==1) {
            $enabled=$db->query('SELECT scode FROM ay_zt WHERE status=1 ORDER BY scode LIMIT 1001')->fetchAll(PDO::FETCH_COLUMN);
            if (count($enabled)>1000 || array_diff($topics,$enabled)) return '所属专题缺失、停用或数量异常，暂不能重新公开。';
        }
        return '';
    }

    /** Last business statement before commit. Unknown result => leave the operation pending. */
    public static function publishIndex(PDO $db,array $row,bool $publish): void
    {
        if (!$row['zt']) return;
        if ($publish) {
            $write=Op::query($db,'INSERT INTO ay_ztlist (id,zt) VALUES (?,?)',[$row['id'],$row['zt']]);
        } else {
            $write=Op::query($db,'DELETE FROM ay_ztlist WHERE id=? AND BINARY zt=?',[$row['id'],$row['zt']]);
        }
        $expected=$publish ? $row['zt'] : '';
        if ($write->rowCount()!==1 || self::index($db,(int)$row['id'])!==$expected) {
            throw new \RuntimeException('Review topic index needs reconciliation');
        }
    }

    /** MyISAM may back the index. Lock the InnoDB book first; do exactly one index CAS last.
     * Any indeterminate error after it is a pending operation, never an automatic compensating write. */
    public static function setTopics(PDO $db,array $actor,array $row,mixed $new,mixed $optionsVersion): array
    {
        if (!self::enabled('topics') || empty($actor['_legacy'])) throw new HttpException(403,'专题写入未启用或未使用联动身份。');
        $before=self::selection($row['zt']);
        $id=(int)$row['id'];
        if ((int)$row['status']!==1 || $before===null || self::index($db,$id)!==$row['zt']) {
            throw new HttpException(409,'未公开的作品或专题索引不一致，请先核对。');
        }
        $options=self::topics($db);
        Op::compare($options,$optionsVersion);
        $list=array_column($options,'status','code');
        if (count($list)>1000 || array_diff($before,array_keys($list))) throw new HttpException(409,'旧专题存在缺失或数量异常，请核对。');
        if (!is_array($new) || !array_is_list($new) || count($new)>100 || $new===$before) throw new HttpException(422,'请指定变更后的全部专题。');
        foreach ($new as $code) {
            if (!is_int($code) || !isset($list[$code]) || (!$list[$code] && !in_array($code,$before,true))) throw new HttpException(422,'新增的专题必须已启用。');
        }
        $value=$new ? ','.implode(',',$new).',' : '';
        if (count(array_unique($new))!==count($new) || strlen($value)>255) throw new HttpException(422,'专题重复或超长。');
        $event=['before'=>['topics'=>$before],'after'=>['topics'=>$new]];
        Op::query($db,'UPDATE ay_content SET zt=?,update_user=?,update_time=NOW() WHERE id=?',[$value,'v2:'.$actor['id'],$id]);
        if (!$before) {
            $statement=Op::query($db,'INSERT INTO ay_ztlist (id,zt) VALUES (?,?)',[$id,$value]);
        } elseif (!$new) {
            $statement=Op::query($db,'DELETE FROM ay_ztlist WHERE id=? AND BINARY zt=?',[$id,$row['zt']]);
        } else {
            $statement=Op::query($db,'UPDATE ay_ztlist SET zt=? WHERE id=? AND BINARY zt=?',[$value,$id,$row['zt']]);
        }
        if ($statement->rowCount()!==1 || self::index($db,$id)!==$value) throw new \RuntimeException('Topic index needs review');
        return $event;
    }
}
