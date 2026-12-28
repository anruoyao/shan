<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** Account review never signs a book. Writing facts are scoped independently from author profiles. */
final class AuthorDesk
{
    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    private function record(PDO $db, array $actor, string $code, bool $write): array
    {
        $this->rbac->requirePermission($actor,'authors.read');
        $allowed = $this->rbac->resourceValues($actor,'authors');
        $where = 'ucode=? AND sign<>0';
        if (BookAccess::constrainAuthor($actor)) {
            // 只锁定归属，防止核验后作品被转派。会员写身份无权修改作品。
            $where .= ' AND EXISTS(SELECT 1 FROM ay_content b WHERE b.mcode=18 AND b.uid=ay_member.ucode AND '
                . BookAccess::editor($actor,'b.',$write) . ($write ? ' LOCK IN SHARE MODE' : '') . ')';
        }
        // 头像只用于展示。未授此列时仍可查看档案，不给初审写账号追加读取权。
        $photo = !$write && $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='ay_member' AND COLUMN_NAME='headpic'")->fetchColumn() ? ',headpic' : '';
        if (($allowed!==null && !in_array($code,$allowed,true)) || !($row = Op::query($db,
            "SELECT id,ucode,nickname,status,sign,author_bio,author_title,author_honor,register_time$photo FROM ay_member
             WHERE $where" . ($write ? ' FOR UPDATE' : ''), [$code])->fetch())) {
            throw new HttpException(404,'该作者不在当前管理范围内。');
        }
        return $row;
    }

    private function canApprove(array $actor, string $code): bool
    {
        if (!isset($actor['_legacy']) || !Op::ready('MEMBERS') || !$this->rbac->allows((int)$actor['id'],'authors.review')
            || (string)($actor['legacy_member_ucode'] ?? '')===$code) return false;
        $scope=$this->rbac->resourceValues($actor,'authors','authors.review');
        return $scope === null ? ($this->rbac->identity?->unified && $actor['_legacy']['founder']) : in_array($code,$scope,true);
    }

    private function canMessage(array $actor, string $code): bool
    {
        if ((int)$code <= 4 || !isset($actor['_legacy']) || !Op::ready('MEMBERS')
            || !$this->rbac->allows((int)$actor['id'],'authors.message')) return false;
        $scope=$this->rbac->resourceValues($actor,'authors','authors.message');
        return $scope===null || in_array($code,$scope,true);
    }

    /** One bounded lookup for the author list; the send handler still checks live ownership. */
    public function messageable(array $actor, array $rows): array
    {
        $codes = [];
        foreach ($rows as $row) {
            $code = (string)($row['ucode'] ?? '');
            if ((int)($row['status'] ?? 0) === 1 && $this->canMessage($actor, $code)) $codes[] = $code;
        }
        if ($codes && BookAccess::constrainAuthor($actor)) {
            $marks = implode(',', array_fill(0, count($codes), '?'));
            $codes = Op::query($this->db, "SELECT DISTINCT b.uid FROM ay_content b WHERE b.mcode=18
                AND b.uid IN ($marks) AND ".BookAccess::editor($actor,'b.',true), $codes)->fetchAll(PDO::FETCH_COLUMN);
        }
        return array_fill_keys($codes, true);
    }

    public function profile(array $actor,string $code,array $input): array
    {
        $row=$this->record($this->db,$actor,$code,false);
        $avatar = LegacyReadModel::avatarPath($row['headpic'] ?? null);
        unset($row['headpic']);
        $row['version']=Op::version($row);
        $row['avatar']=$avatar;
        $row['nickname']=LegacyReadModel::publicName($row['nickname']);
        $canWrite=(int)$row['status']===1 && (!BookAccess::constrainAuthor($actor) || Op::query($this->db,
            'SELECT 1 FROM ay_content b WHERE b.uid=? AND b.mcode=18 AND '.BookAccess::editor($actor,'b.',true).' LIMIT 1',[$code])->fetchColumn());
        $row['canApprove']=$canWrite && (int)$row['sign']===1 && $this->canApprove($actor,$code);
        $row['canMessage']=$canWrite && $this->canMessage($actor,$code);
        $zone=new DateTimeZone('Asia/Shanghai');
        $month=$input['month'] ?? (new DateTimeImmutable('now',$zone))->format('Y-m');
        if (!is_string($month) || !preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)) throw new HttpException(422,'请核对统计月份。');
        $row['month']=$month;
        $id=(int)$actor['id'];
        if (!$this->rbac->allows($id,'books.read')) return $row;
        $args=[$code];
        $filter=BookAccess::where($this->rbac,$actor,$args);
        $row['books']=Op::query($this->db,"SELECT b.id,b.title,b.status,b.author,b.update_time FROM ay_content b
            WHERE b.uid=? AND $filter ORDER BY b.update_time DESC,b.id DESC LIMIT 5",$args)->fetchAll();
        if (!$this->rbac->allows($id,'chapters.read')) return $row;
        $start=new DateTimeImmutable($month.'-01',$zone);
        $args=[$code,$start->format('Y-m-d'),$start->modify('+1 month')->format('Y-m-d')];
        $filter=BookAccess::where($this->rbac,$actor,$args,'chapters.read');
        // Same calendar as sh_author_writing_calendar, limited to the operator's books.
        $row['writing']=Op::query($this->db,"SELECT DATE(a.writing_submitted_at) AS day,SUM(a.writing_words) AS words,COUNT(*) AS chapters
            FROM ay_article a JOIN ay_content b ON b.id=a.id WHERE b.uid=? AND a.status<>4
            AND a.writing_submitted_at>=? AND a.writing_submitted_at<? AND $filter GROUP BY day ORDER BY day DESC",$args)->fetchAll();
        return $row;
    }

    public function message(array $actor,string $code,array $input): array
    {
        if (($input['action'] ?? '')!=='message' || array_diff(array_keys($input),['action','message','operationId','confirm','version'])) {
            throw new HttpException(422,'请核对站内信参数。');
        }
        if (!$this->canMessage($actor,$code)) throw new HttpException(403,'没有向该作者发信的权限。');
        $message=AuthorNotice::text($input['message'] ?? null);
        $this->record($this->db,$actor,$code,false);
        return $this->operations->run('MEMBERS',$actor,$input,'author.message.sent','author',$code,'',
            ['authors.read','authors.message'],function (PDO $db,array $current) use ($code,$input,$message) {
                if (!$this->canMessage($current,$code)) throw new HttpException(403,'发信授权已变化。');
                Op::requireInnoDB($db,'ay_member','ay_content');
                $db->beginTransaction();
                $row=$this->record($db,$current,$code,true);
                Op::compare($row,$input['version'] ?? null);
                if ((int)$row['status']!==1) throw new HttpException(409,'作者账号已停用，无法发信。');
                $notice=AuthorNotice::send($db,$current,(int)$code,'custom',$input['operationId'],$message);
                $db->commit();
                return ['notice'=>$notice,'after'=>['sent'=>true]];
            });
    }

    public function approve(array $actor,string $code,array $input): array
    {
        if (($input['action'] ?? '')!=='approve' || array_diff(array_keys($input),['action','operationId','confirm','version'])) {
            throw new HttpException(422,'此处仅支持待审作者初审。');
        }
        if (!$this->canApprove($actor,$code)) throw new HttpException(403,'未获指定作者初审权限。');
        $this->record($this->db,$actor,$code,false);
        return $this->operations->run('MEMBERS',$actor,$input,'author.approved','author',$code,'',
            ['authors.read','authors.review'],function (PDO $db,array $current) use ($code,$input) {
                if (!$this->canApprove($current,$code)) throw new HttpException(403,'初审授权已变化。');
                Op::requireInnoDB($db,'ay_member','ay_content');
                $db->beginTransaction();
                $row=$this->record($db,$current,$code,true);
                Op::compare($row,$input['version'] ?? null);
                if (Op::query($db,"UPDATE ay_member SET sign=2 WHERE id=? AND ucode=? AND sign=1 AND status='1'",[$row['id'],$code])->rowCount()!==1) {
                    throw new HttpException(409,'只能通过启用中的待审作者，不能变更签约状态。');
                }
                $db->commit();
                return ['before'=>['sign'=>1],'after'=>['sign'=>2]];
            });
    }
}
