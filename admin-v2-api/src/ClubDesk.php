<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use app\home\model\ClubException;
use app\home\model\ClubModel;
use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__, 2) . '/apps/home/model/ClubException.php';
require_once dirname(__DIR__, 2) . '/apps/home/model/ClubModel.php';

/** Restricted projections of the community. No reporter, member or request keys. */
final class ClubDesk
{
    private const CONTENT = ['topic','reply','repost','repost_reply'];
    private const SOURCES = [
        'topic'=>['ay_club_topic c', 'c.id AS topic_id,c.title,c.type,c.is_pinned,c.is_featured,c.status AS topic_status'],
        'reply'=>['ay_club_reply c LEFT JOIN ay_club_topic t ON t.id=c.topic_id','c.topic_id,t.title,t.status AS topic_status'],
        'repost'=>['ay_club_repost c LEFT JOIN ay_club_topic t ON t.id=c.source_topic_id','c.source_topic_id AS topic_id,t.title,t.status AS topic_status'],
        'repost_reply'=>['ay_club_repost_reply c LEFT JOIN ay_club_repost p ON p.id=c.repost_id LEFT JOIN ay_club_topic t ON t.id=p.source_topic_id',
            'c.repost_id,p.status AS parent_status,p.source_topic_id AS topic_id,t.title,t.status AS topic_status'],
        'report'=>['ay_club_report c','c.target_type,c.target_id,c.target_version,c.reason,c.status,c.resolved_at'],
        'log'=>['ay_club_moderation_log c','c.admin_id,c.target_type,c.target_id,c.report_id,c.action,c.reason,c.content_status_before,c.content_status_after,c.report_status_before,c.report_status_after,c.flag_before,c.flag_after'],
    ];

    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    public function overview(array $actor): array
    {
        $this->rbac->requirePermission($actor, 'club.read');
        $from = gmdate('Y-m-d', time()+28800-6*86400);
        $counts = $this->db->query("SELECT COUNT(*) AS pending,COUNT(IF(created_at<UTC_TIMESTAMP()+INTERVAL 8 HOUR-INTERVAL 24 HOUR,1,NULL)) AS overdue
            FROM ay_club_report WHERE status='open'")->fetch();
        $days = [];
        for ($i=6; $i>=0; --$i) {
            $key = gmdate('Y-m-d', time()+28800-$i*86400);
            $days[$key] = ['day'=>substr($key,5), 'discussion'=>0,'recommendation'=>0,'reply'=>0,'closed'=>0,'minutes'=>null];
        }
        foreach (Op::query($this->db, "SELECT DATE(created_at) AS day,type,COUNT(*) AS n FROM ay_club_topic
            WHERE created_at>=? GROUP BY day,type", [$from]) as $r) {
            if (isset($days[$r['day']])) {
                $days[$r['day']][$r['type']==='recommendation'?'recommendation':'discussion'] += (int) $r['n'];
            }
        }
        foreach (Op::query($this->db, 'SELECT DATE(created_at) AS day,COUNT(*) AS n FROM ay_club_reply WHERE created_at>=? GROUP BY day', [$from]) as $r) {
            if (isset($days[$r['day']])) {
                $days[$r['day']]['reply'] = (int) $r['n'];
            }
        }
        foreach (Op::query($this->db, 'SELECT DATE(resolved_at) AS day,COUNT(*) AS n,ROUND(AVG(TIMESTAMPDIFF(SECOND,created_at,resolved_at))/60) AS minutes
            FROM ay_club_report WHERE resolved_at>=? GROUP BY day', [$from]) as $r) {
            if (isset($days[$r['day']])) {
                $days[$r['day']]['closed'] = (int) $r['n'];
                $days[$r['day']]['minutes'] = (int) $r['minutes'];
            }
        }
        return $counts + ['trend'=>array_values($days),'writable'=>$this->writable($actor)];
    }

    private function writable(array $actor): bool
    {
        return Op::ready('CLUB') && isset($actor['legacyUserId'],$actor['legacyUcode'])
            && (new ClubModel($this->db))->adminHasModerationPermission((int) $actor['legacyUserId'], (int) $actor['legacyUcode']);
    }

    private static function strings(array $row): array
    {
        foreach (['id','target_id','report_id','topic_id','repost_id'] as $k) {
            if (isset($row[$k])) {
                $row[$k] = (string) $row[$k];
            }
        }
        return $row;
    }

    public function page(array $actor, array $input): array
    {
        $this->rbac->requirePermission($actor, 'club.read');
        $tab = $input['tab'] ?? 'report';
        if (!is_string($tab) || !isset(self::SOURCES[$tab])) {
            throw new HttpException(422, '请选择有效版务列表。');
        }
        if ($tab==='log') {
            $this->rbac->requirePermission($actor, 'club.logs.read');
        }
        [$source,$fields] = self::SOURCES[$tab];
        $direct = in_array($tab, self::CONTENT, true);
        if ($direct) {
            $fields .= ',c.status,c.version,LEFT(c.body,120) AS excerpt';
        }
        $where = ['1=1'];
        $args = [];
        $reason=$input['reason'] ?? '';
        $action=$input['action'] ?? '';
        if ($reason!=='') {
            if ($direct || !is_string($reason) || !isset(ClubModel::REPORT_REASONS[$reason])) {
                throw new HttpException(422,'举报原因无效。');
            }
            $where[]=$tab==='report' ? 'c.reason=?' : 'EXISTS (SELECT 1 FROM ay_club_report q WHERE q.id=c.report_id AND q.reason=?)';
            $args[]=$reason;
        }
        if ($action!=='') {
            if ($tab!=='log' || !in_array($action,['hide','restore','pin','unpin','feature','unfeature','dismiss','resolve'],true)) {
                throw new HttpException(422,'版务动作无效。');
            }
            $where[]='c.action=?';
            $args[]=$action;
        }
        $word=MemberDesk::keyword($input);
        if ($word!=='') {
            if (!$direct) throw new HttpException(422,'请在内容列表中检索正文。');
            $pattern='%'.MemberDesk::prefix($word);
            $where[]=$tab==='topic' ? "(c.body LIKE ? ESCAPE '!' OR c.title LIKE ? ESCAPE '!')" : "c.body LIKE ? ESCAPE '!'";
            $args[]=$pattern;
            if ($tab==='topic') $args[]=$pattern;
        }
        $topic=$input['topic'] ?? '';
        if ($topic!=='') {
            if (!$direct || !is_string($topic) || !preg_match('/^[1-9][0-9]{0,17}$/D',$topic)) {
                throw new HttpException(422,'来源主题编号无效。');
            }
            $where[]=$tab==='topic' ? 'c.id=?' : 't.id=?';
            $args[]=$topic;
        }
        $status = $input['status'] ?? '';
        if ($status!=='') {
            if ($tab==='log' || !in_array($status,$direct ? ['visible','hidden','deleted'] : ['open','dismissed','resolved'],true)) {
                throw new HttpException(422, '状态筛选无效。');
            }
            $where[] = 'c.status=?';
            $args[] = $status;
        }
        if (($input['filter'] ?? '')!=='') {
            $filter = $input['filter'];
            if (!$direct && in_array($filter,self::CONTENT,true)) {
                $where[]='c.target_type=?';
                $args[]=$filter;
            } elseif ($tab==='topic') {
                $where[] = match ($filter) {
                    'pinned'=>'c.is_pinned=1','featured'=>'c.is_featured=1',
                    'discussion'=>"c.type='discussion'",'recommendation'=>"c.type='recommendation'",
                    default=>throw new HttpException(422, '主题筛选无效。'),
                };
            } elseif ($tab==='report' && $filter==='overdue') {
                $where[]="c.status='open' AND c.created_at<UTC_TIMESTAMP()+INTERVAL 8 HOUR-INTERVAL 24 HOUR";
            } else {
                throw new HttpException(422, '请核对筛选。');
            }
        }
        foreach (['id'=>'id','target'=>'target_id','admin'=>'admin_id'] as $param=>$column) {
            if (($input[$param] ?? '')==='') {
                continue;
            }
            if (!is_string($input[$param]) || !preg_match('/^[1-9][0-9]{0,17}$/D',$input[$param])
                || ($direct && $param!=='id') || ($param==='admin' && $tab!=='log')) {
                throw new HttpException(422, '请核对编号。');
            }
            $where[]="c.$column=?";
            $args[]=$input[$param];
        }
        foreach (['start'=>'c.created_at>=?','end'=>'c.created_at<DATE_ADD(?,INTERVAL 1 DAY)'] as $key=>$sql) {
            $date = $input[$key] ?? '';
            if ($date==='') {
                continue;
            }
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8),(int)$date)) {
                throw new HttpException(422, '日期无效。');
            }
            $where[]=$sql;
            $args[]=$date;
        }
        $page=max(1,min(100000,(int) ($input['current'] ?? 1)));
        $offset=($page-1)*20;
        $sql=" FROM $source WHERE " . implode(' AND ', $where);
        $total=(int) Op::query($this->db,'SELECT COUNT(*)'.$sql,$args)->fetchColumn();
        $rows=Op::query($this->db,"SELECT c.id,c.created_at,$fields$sql ORDER BY c.id DESC LIMIT 20 OFFSET $offset",$args)->fetchAll();
        return ['current'=>$page,'total'=>$total,'size'=>20,'records'=>array_map(self::strings(...),$rows)];
    }

    public function detail(array $actor, string $kind, string $id): array
    {
        $this->rbac->requirePermission($actor, 'club.read');
        $report = null;
        if ($kind==='report') {
            $report = Op::query($this->db,'SELECT id,target_type,target_id,target_version,reason,note,status,created_at,resolved_at
                FROM ay_club_report WHERE id=?',[$id])->fetch();
            if (!$report) {
                throw new HttpException(404, '举报不存在。');
            }
            $report=self::strings($report);
            $kind=$report['target_type'];
            $id=$report['target_id'];
        }
        if (!in_array($kind,self::CONTENT,true)) {
            throw new HttpException(422,'目标类型暂不支持。');
        }
        [$source,$fields] = self::SOURCES[$kind];
        $row=Op::query($this->db,"SELECT c.id,c.created_at,c.updated_at,c.status,c.body,c.version,$fields FROM $source WHERE c.id=?",[$id])->fetch();
        if (!$row) {
            throw new HttpException(404,'内容已不存在。');
        }
        $topicId = (string) $row['topic_id'];
        $parent = $row['topic_status']==='visible' && ($kind!=='repost_reply' || $row['parent_status']==='visible');
        $links=[];
        if ($this->rbac->allows((int)$actor['id'],'books.read')) {
            $args=[$topicId];
            $scope=BookAccess::where($this->rbac,$actor,$args);
            $links=Op::query($this->db,"SELECT CAST(b.id AS CHAR) AS id,b.title FROM ay_club_topic_book cb
                JOIN ay_content b ON b.id=cb.book_id WHERE cb.topic_id=? AND $scope ORDER BY cb.position LIMIT 10",$args)->fetchAll();
        }
        $paths=Op::query($this->db,'SELECT image_path FROM ay_club_topic_image WHERE topic_id=? ORDER BY position LIMIT 10',[$topicId])->fetchAll(PDO::FETCH_COLUMN);
        $images=[];
        // Never substitute a static storage URL for the public controller's visibility check.
        if ($row['topic_status']==='visible') {
            foreach ($paths as $path) {
                if (preg_match('~^uploads/club/([0-9]{6}/[a-f0-9]{32}\.(?:jpg|png|webp|gif))$~D',(string)$path,$match)) {
                    $images[]='/club/media/'.$match[1];
                }
            }
        }
        $context=[];
        if ($kind!=='topic') {
            $topic=Op::query($this->db,'SELECT id,status,body FROM ay_club_topic WHERE id=?',[$topicId])->fetch();
            if ($topic) $context[]=['kind'=>'topic']+self::strings($topic);
            if ($kind==='repost_reply') {
                $post=Op::query($this->db,'SELECT id,status,body FROM ay_club_repost WHERE id=? AND source_topic_id=?',[$row['repost_id'],$topicId])->fetch();
                if ($post) $context[]=['kind'=>'repost']+self::strings($post);
            }
        }
        $pending=(int)Op::query($this->db,"SELECT COUNT(*) FROM ay_club_report WHERE target_type=? AND target_id=? AND status='open'",[$kind,$id])->fetchColumn();
        $history=null;
        if ($this->rbac->allows((int)$actor['id'],'club.logs.read')) {
            $history=Op::query($this->db,'SELECT CAST(id AS CHAR) AS id,action,created_at,admin_id,reason FROM ay_club_moderation_log
                WHERE target_type=? AND target_id=? ORDER BY id DESC LIMIT 5',[$kind,$id])->fetchAll();
        }
        return ['kind'=>$kind,'target'=>self::strings($row),'report'=>$report,'books'=>$links,'imageCount'=>count($paths),
            'images'=>$images,'context'=>$context,'pending'=>$pending,'history'=>$history,
            'visible'=>$parent && $row['status']==='visible','restorable'=>$kind==='topic' || $parent,'writable'=>$this->writable($actor)];
    }

    public function submit(array $actor, string $kind, string $id, array $input): array
    {
        $read = $this->detail($actor,$kind,$id);
        if (!$read['writable']) {
            throw new HttpException(403,'治理需绑定具有书友圈权限的旧管理员，且已启用版务写入。');
        }
        $reportId = $kind==='report' ? (int) $id : null;
        $target = $read['target'];
        $action = $input['action'] ?? '';
        $reason = $input['reason'] ?? null;
        $version = $input['version'] ?? null;
        $permission = match ($action) {
            'hide','restore'=>'club.content.manage',
            'pin','unpin','feature','unfeature'=>'club.flags.manage',
            'resolve','dismiss'=>'club.reports.manage',
            default=>throw new HttpException(422,'操作无效。'),
        };
        if (!is_string($reason) || trim($reason)==='' || mb_strlen($reason)>200 || !is_int($version) || $version<1
            || array_diff(array_keys($input),['operationId','confirm','action','reason','version'])
            || ($reportId && !in_array($action,['hide','resolve','dismiss'],true))) {
            throw new HttpException(422, '必须核对内容版本并填写 1–200 字处置理由。');
        }
        $needs=['club.read',$permission];
        if ($reportId) {
            $needs[]='club.reports.manage';
        }
        return $this->operations->run('CLUB',$actor,$input,'club.'.$action,$read['kind'],$target['id'],'',array_unique($needs),
            function (PDO $pdo, array $current) use ($action,$read,$target,$version,$reportId,$reason) {
                Op::requireInnoDB($pdo,'ay_club_topic','ay_club_reply','ay_club_repost','ay_club_repost_reply','ay_club_report','ay_club_moderation_log');
                $model = new ClubModel($pdo);
                $admin=(int) ($current['legacyUserId'] ?? 0);
                $event = [];
                $model->setAuditObserver(static function (array $e) use (&$event) {
                    $event = ['before'=>$e['before'], 'after'=>$e['after']+['logId'=>$e['detail']['moderation_log_id'],'reportId'=>$e['detail']['report_id']]];
                });
                try {
                    if (!$admin || !$model->adminHasModerationPermission($admin,(int)$current['legacyUcode'])) {
                        throw new HttpException(403,'旧后台版务授权已失效。');
                    }
                    $model->moderate($admin,$action,$read['kind'],(int) $target['id'],$version,$reportId,$reason,true);
                } catch (ClubException $e) {
                    if ($e->getCode()>=500) {
                        throw $e; // commit may be uncertain
                    }
                    throw new HttpException($e->getCode(), $e->getMessage());
                }
                return $event;
            });
    }
}
