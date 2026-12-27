<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__,2).'/include/paragraph-comment.fun.php';

final class CommentDesk
{
    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    private static function source(string $type): array
    {
        return match ($type) {
            'review' => ['c.id', 'c.comment AS body,c.status,c.create_time AS posted,c.update_time,c.likes',
                'ay_member_comment c JOIN ay_content b ON b.id=c.contentid'],
            'reply' => ['c.reid', 'c.comment AS body,c.status,c.update_time AS posted,c.likes,c.id AS parent,p.status AS parentStatus',
                'ay_member_comment_re c JOIN ay_member_comment p ON p.id=c.id JOIN ay_content b ON b.id=p.contentid'],
            'report' => ['c.id', 'c.comment_text AS body,c.created_at AS posted,c.comment_id AS commentId,c.reason,c.chapter_id AS chapter,c.paragraph,a.xtitle'
                    .(self::enabled()?',d.decision,d.decided_at,x.comment AS original,x.update_time AS sourceTime':''),
                'ay_member_xidcmt_report c JOIN ay_content b ON b.id=c.book_id LEFT JOIN ay_article a ON a.id=b.id AND a.xid=c.chapter_id'
                    .(self::enabled()?' LEFT JOIN ay_paragraph_decision d ON d.report_id=c.id LEFT JOIN ay_member_xidcmt x ON x.id=c.comment_id
                        AND x.uid=c.author_ucode AND x.xid=a.xid AND x.idx=c.paragraph AND x.update_time=c.comment_created_at AND '.sh_paragraph_comment_visible_sql('x'):'')],
            default => throw new HttpException(422, '评论类型无效。'),
        };
    }

    public static function enabled(): bool
    {
        return getenv('ADMIN_V2_COMMENT_TOOLS_ENABLED')==='1';
    }

    private static function matchesSnapshot(array $row): bool
    {
        return isset($row['original']) && html_entity_decode(strip_tags($row['original']),ENT_QUOTES|ENT_HTML5,'UTF-8')===$row['body'];
    }

    private static function permissions(string $type, bool $write = false): array
    {
        $codes = ['comments.read'];
        if ($type==='reply') {
            $codes[] = 'comments.replies';
        }
        if ($write) {
            $codes[] = 'comments.manage';
        }
        return $codes;
    }

    public function page(array $user, string $type, array $input): array
    {
        [$key, $fields, $source] = self::source($type);
        $params = [];
        $scope = BookAccess::where($this->rbac,$user,$params,...self::permissions($type));
        $where = " FROM $source WHERE $scope";
        $word = MemberDesk::keyword($input);
        $page = MemberDesk::pageNumber($input);
        $status = $input['status'] ?? '';
        if (!in_array($status, $type==='report' ? (self::enabled()?['','open','closed']:['']) : ['','1','0'], true)) {
            throw new HttpException(422, '审核状态无效。');
        }
        if ($type==='report' && $status!=='') {
            $where.=$status==='open'?' AND d.report_id IS NULL':' AND d.report_id IS NOT NULL';
        } elseif ($status !== '') {
            $where .= ' AND c.status=?';
            $params[] = $status;
        }
        if ($word!=='') {
            if (ctype_digit($word)) {
                $where .= " AND ($key=? OR b.id=?)";
                array_push($params,$word,$word);
            } else {
                $column = $type==='report' ? 'c.comment_text' : 'c.comment';
                $where .= " AND (b.title LIKE ? ESCAPE '!' OR $column LIKE ? ESCAPE '!')";
                array_push($params,MemberDesk::prefix($word),'%'.MemberDesk::prefix($word));
            }
        }
        $total = (int) Op::query($this->db,'SELECT COUNT(*)'.$where,$params)->fetchColumn();
        $offset = ($page-1)*20;
        $rows = Op::query($this->db,"SELECT $key AS id,b.id AS book,b.title,$fields".$where." ORDER BY $key DESC LIMIT 20 OFFSET $offset",$params)->fetchAll();
        $writable = [];
        $extra=[];
        $additional=$type==='report'?'comments.resolve':'comments.delete';
        if ($rows && isset($user['_legacy']) && Op::ready('MEMBERS') && $this->rbac->allows((int)$user['id'],'comments.manage')) {
            $params = [];
            $scope = BookAccess::where($this->rbac,$user,$params,...self::permissions($type,true));
            $ids = implode(',',array_map('intval',array_column($rows,'book')));
            $writable = Op::query($this->db,"SELECT b.id FROM ay_content b WHERE $scope AND b.id IN ($ids)",$params)->fetchAll(PDO::FETCH_COLUMN);
            if (self::enabled() && $this->rbac->allows((int)$user['id'],$additional)) {
                $params=[];
                $scope=BookAccess::where($this->rbac,$user,$params,$additional,...self::permissions($type,true));
                $extra=Op::query($this->db,"SELECT b.id FROM ay_content b WHERE $scope AND b.id IN ($ids)",$params)->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        foreach ($rows as &$row) {
            $row['version'] = Op::version($row);
            if ($type==='report') {
                $row['canResolve']=empty($row['decision']) && in_array($row['book'],$extra,true);
                $row['matches']=self::matchesSnapshot($row);
                unset($row['original'],$row['sourceTime']);
                $row['commentId'] = (string)$row['commentId'];
            } else {
                $row['canRemove']=$row['status']==='0' && in_array($row['book'],$extra,true);
                $row['manageable'] = in_array($row['book'],$writable,true);
            }
            $row['id'] = (string)$row['id'];
        }
        unset($row);
        return ['records'=>$rows,'total'=>$total,'current'=>$page,'size'=>20,'tools'=>self::enabled()];
    }

    private function decide(array $actor,string $type,int $id,array $input): array
    {
        $report=$type==='report';
        $action=$input['action'] ?? '';
        $book=$input['book'] ?? 0;
        if (!self::enabled() || empty($actor['_legacy'])) throw new HttpException(403,'未开放专项处理。');
        if (!is_int($book) || $book<1 || !in_array($action,$report?['dismiss','resolve','hide']:['delete'],true)
            || array_diff(array_keys($input),['action','book','operationId','confirm','version','checkedId']) || ($input['checkedId'] ?? null)!==(string)$id) {
            throw new HttpException(422,'请核对对象编号、作品和处理动作。');
        }
        $codes=[...self::permissions($type,true),$report?'comments.resolve':'comments.delete'];
        return $this->operations->run('MEMBERS',$actor,$input,'comment.'.$type.'.'.$action,'comment_'.$type,(string)$id,(string)$book,
            ['books.read',...$codes],function(PDO $db,array $user) use ($type,$id,$book,$codes,$report,$action,$input) {
                if (empty($user['_legacy'])) throw new HttpException(403,'请使用原后台管理员账号重新登录。');
                [$key,$fields,$source]=self::source($type);
                $args=[$id,$book];
                $where="$key=? AND b.id=? AND ".BookAccess::where($this->rbac,$user,$args,...$codes);
                if ($report) {
                    Op::requireInnoDB($db,'ay_member_xidcmt_report','ay_paragraph_decision','ay_content','ay_article');
                    $db->beginTransaction();
                }
                $row=Op::query($db,"SELECT $key AS id,b.id AS book,b.title,$fields FROM $source WHERE $where".($report?' FOR UPDATE':''),$args)->fetch();
                if (!$row) throw new HttpException(404,'目标不在当前处理范围内。');
                Op::compare($row,$input['version'] ?? null);
                if (!$report) {
                    if ($row['status']!=='0') throw new HttpException(409,'只可删除已隐藏的评论。');
                    // A reply chain must never be orphaned by cleaning up its parent.
                    $guard=$type==='reply'?' LEFT JOIN ay_member_comment_re child ON child.re_id=c.reid':
                        ' LEFT JOIN ay_member_comment_re child ON child.id=c.id LEFT JOIN ay_member_comment nested ON nested.pid=c.id';
                    $where.=" AND child.reid IS NULL AND c.status='0' AND BINARY c.comment=BINARY ? AND c.update_time=?";
                    if ($type==='review') $where.=' AND nested.id IS NULL';
                    else $where.=' AND c.id='.(int)$row['parent'];
                    if (Op::query($db,"DELETE c FROM $source$guard WHERE $where",[...$args,$row['body'],$row['update_time'] ?? $row['posted']])->rowCount()!==1) {
                        throw new HttpException(409,'仍有下级评论，或记录已变化，未删除。');
                    }
                    return ['before'=>['status'=>0],'after'=>['deleted'=>true]];
                }
                if ($row['decision']!==null || ($action==='hide' && !self::matchesSnapshot($row))) {
                    throw new HttpException(409,'已处理，或当前段评与快照不一致，不能隐藏。');
                }
                Op::query($db,'INSERT INTO ay_paragraph_decision(report_id,comment_id,operation_id,decision,decided_at) VALUES(?,?,?,?,NOW())',
                    [$id,$row['commentId'],$input['operationId'],$action]);
                if ($action==='hide') {
                    // The original paragraph table is MyISAM: its single conditional
                    // update comes last. A failed commit after the update stays pending.
                    $q=Op::query($db,'UPDATE ay_member_xidcmt x JOIN ay_member_xidcmt_report r ON r.comment_id=x.id AND x.uid=r.author_ucode
                        SET x.idx=x.idx | '.SH_PARAGRAPH_COMMENT_DELETED_BIT.' WHERE r.id=? AND x.xid=? AND x.idx=? AND x.update_time=?
                        AND BINARY x.comment=BINARY ? AND '.sh_paragraph_comment_visible_sql('x'),[$id,$row['chapter'],$row['paragraph'],$row['sourceTime'],$row['original']]);
                    if ($q->rowCount()!==1) throw new HttpException(409,'段评已变化，未执行。');
                }
                $db->commit();
                return ['after'=>['decision'=>$action,'commentId'=>(string)$row['commentId']]];
            });
    }

    public function submit(array $actor, string $type, int $id, array $input): array
    {
        if (isset($input['action'])) return $this->decide($actor,$type,$id,$input);
        if (!isset($actor['_legacy']) || !in_array($type, ['review','reply'], true)) {
            throw new HttpException(403, '书评审核需有效管理员身份，段评举报需使用专项处理动作。');
        }
        $status = $input['status'] ?? null;
        $book = $input['book'] ?? null;
        if (!is_int($book) || $book<1 || !in_array($status,[0,1],true) || array_diff(array_keys($input),['status','book','operationId','version','confirm'])) {
            throw new HttpException(422, '书评或审核状态无效。');
        }
        $permissions = self::permissions($type,true);
        return $this->operations->run('MEMBERS',$actor,$input,'comment.'.$type.'.status','comment_'.$type,(string)$id,(string)$book,
            ['books.read',...$permissions], function (PDO $pdo, array $current) use ($type,$status,$input,$book,$id,$permissions) {
                if (!isset($current['_legacy'])) {
                    throw new HttpException(403, '请重新登录以核实管理员身份。');
                }
                [$key, $fields, $source] = self::source($type);
                $params = [$id,$book];
                $scope = BookAccess::where($this->rbac,$current,$params,...$permissions);
                $where = "$key=? AND b.id=? AND $scope";
                $row = Op::query($pdo,"SELECT $key AS id,b.id AS book,b.title,$fields FROM $source WHERE $where",$params)->fetch();
                if (!$row) {
                    throw new HttpException(404, '书评不存在或不在可审核作品范围内。');
                }
                Op::compare($row,$input['version'] ?? null);
                if ((string)$status===$row['status'] || ($status===1 && ($row['parentStatus'] ?? '1')!=='1')) {
                    throw new HttpException(409, '审核状态没有变化或上级评论已隐藏。');
                }
                // Both old comment tables are MyISAM. Perform a single conditional
                // UPDATE including parent state, current book scope and exact text.
                $where .= ' AND c.status=? AND BINARY c.comment=BINARY ? AND c.update_time=?';
                array_push($params,$row['status'],$row['body'],$row['update_time'] ?? $row['posted']);
                if ($type==='reply') {
                    $where .= ' AND c.id=? AND p.status=?';
                    array_push($params,$row['parent'],$row['parentStatus']);
                }
                if (Op::query($pdo,"UPDATE $source SET c.status=?,c.update_time=NOW() WHERE $where",[$status,...$params])->rowCount()!==1) {
                    throw new HttpException(409, '评论或授权已变化，请刷新后重试。');
                }
                if ($type==='review' && $status===1 && $row['status']==='0') {
                    require_once dirname(__DIR__,2).'/include/author-comment-notice.fun.php';
                    $notice=\sh_author_notice_review($pdo,$id,$book);
                }
                return ['notice'=>$notice ?? null,'before'=>['status'=>(int)$row['status']],'after'=>['status'=>$status]];
            });
    }
}
