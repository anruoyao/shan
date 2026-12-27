<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Throwable;

require_once dirname(__DIR__,2).'/include/admin-v2-handoff.php';

/** Never expose credentials, filesystem locations, client addresses or unfiltered exception text. */
final class SystemDesk
{
    private const OVERDUE = "o.state='pending' AND o.created_at<UTC_TIMESTAMP()-INTERVAL 5 MINUTE
            AND NOT EXISTS(SELECT 1 FROM ay_v2_operation_checks c WHERE c.operation_id=o.operation_id)";

    public function __construct(private PDO $db, private ?PDO $legacy, private Rbac $rbac, private Audit $audit)
    {
    }

    public static function attention(PDO $db): array
    {
        $pending = (int)$db->query('SELECT COUNT(*) FROM ay_v2_operations o WHERE '.self::OVERDUE)->fetchColumn();
        $previous = 0;
        foreach (['author_status','book_display'] as $key) {
            $previous += (int)$db->query("SELECT COUNT(*) FROM ay_v2_{$key}_operations WHERE state IN ('pending','uncertain')
                AND updated_at<UTC_TIMESTAMP()-INTERVAL 5 MINUTE")->fetchColumn();
        }
        $late = (bool)$db->query('SELECT EXISTS(SELECT 1 FROM ay_v2_audit_events
            WHERE occurred_at<UTC_TIMESTAMP()-INTERVAL 3 MONTH-INTERVAL 1 DAY)')->fetchColumn();
        return ['pending'=>$pending,'previous'=>$previous,'overdueArchive'=>$late];
    }

    public function health(array $user): array
    {
        $this->rbac->requirePermission($user,'system.read');
        $info = self::attention($this->db);
        // Single consistent statement; this compares the latest pointer, not the entire chain.
        $head = $this->db->query('SELECT h.last_event_id AS lastId,
          COALESCE(e.occurred_at,a.period_end) + INTERVAL 8 HOUR AS latest,
          COALESCE(e.event_hash,a.last_event_hash)=h.last_hash AS matches
          FROM ay_v2_audit_chain h LEFT JOIN ay_v2_audit_events e ON e.id=h.last_event_id
          LEFT JOIN ay_v2_audit_archives a ON a.last_event_id=h.last_event_id WHERE h.id=1 LIMIT 1')->fetch();
        $info['lastEvent'] = $head['latest'] ?? null;
        $info['head'] = !$head ? 'missing' : ($head['lastId'] === null ? 'empty' : ($head['matches'] ? 'matched' : 'mismatch'));
        $info['jobs'] = [];
        foreach (['archive','verify'] as $job) {
            $info['jobs'][$job] = ConsoleOperation::query($this->db,'SELECT finished_at + INTERVAL 8 HOUR AS finished,
                succeeded,files_checked AS files FROM ay_v2_job_receipts WHERE job=? ORDER BY id DESC LIMIT 1',[$job])->fetch() ?: null;
        }
        $info['reader'] = $this->legacy && (bool)$this->legacy->query('SELECT 1')->fetchColumn();
        $info['cache'] = $this->rbac->allows((int)$user['id'],'system.cache') ? PageCache::preview() : null;
        $info['lastActivity'] = $this->db->query("SELECT MAX(last_seen) FROM ay_v2_pulse_hours")->fetchColumn() ?: null;
        $info['lastActivity'] = $info['lastActivity'] ? gmdate('Y-m-d H:i:s',(int)$info['lastActivity']+28800) : null;
        $info['pendingMedia'] = (int)$this->db->query('SELECT COUNT(*) FROM ay_v2_media WHERE ready=0
            AND created_at<UTC_TIMESTAMP()-INTERVAL 5 MINUTE')->fetchColumn();
        $info['switches'] = ['旧管理员同源交接'=>\ShanAdminHandoff::sameHost(),
            '作者启停'=>Database::legacyWriterConfigured(),'三项展示'=>Database::bookDisplayWriterConfigured()];
        foreach (['EDITORIAL'=>'作品与章节','CLUB'=>'书友圈','CHANNELS'=>'渠道','ROYALTIES'=>'稿费',
            'CONTRACTS'=>'合同','SITE'=>'站点','CATALOG'=>'栏目与运营','MEMBERS'=>'会员与评论'] as $key=>$title) {
            $info['switches'][$title] = ConsoleOperation::ready($key);
        }
        $info['switches'] += ['小说栏目与专题新建'=>CatalogTree::available(),'作品专题归属'=>BookPlacement::enabled('topics'),
            '作品标签索引'=>BookTags::enabled(),'审稿回收站'=>Editorial::binEnabled(),
            '转派责编'=>BookPlacement::enabled('assign'),'章节预约调整'=>BookPlacement::enabled('schedule'),
            '站内新稿'=>ConsoleOperation::ready('EDITORIAL') && getenv('ADMIN_V2_MANUSCRIPTS_ENABLED')==='1',
            'WAP 设置'=>ConsoleOperation::ready('SITE') && getenv('ADMIN_V2_WAP_CONFIG_ENABLED')==='1',
            '单页与文章校对'=>CmsText::available(),'字典与模型显示字段'=>ConsoleOperation::ready('CATALOG') && getenv('ADMIN_V2_CATALOG_TOOLS_ENABLED')==='1',
            '站内图片广告'=>ConsoleOperation::ready('CATALOG') && getenv('ADMIN_V2_AD_CREATIVE_ENABLED')==='1',
            '移除停用版本与未使用推广'=>ConsoleOperation::ready('CATALOG') && getenv('ADMIN_V2_RETIRE_RELEASES_ENABLED')==='1',
            '有限表单记录'=>(string)getenv('ADMIN_V2_FORM_COLUMNS')!=='','受限页面缓存'=>getenv('ADMIN_V2_CACHE_ENABLED')==='1',
            '普通会员开户'=>ConsoleOperation::ready('MEMBERS') && getenv('ADMIN_V2_MEMBER_ENROL_ENABLED')==='1',
            '停用会员归档'=>getenv('ADMIN_V2_MEMBER_ARCHIVE_ENABLED')==='1','段评与评论专项处理'=>CommentDesk::enabled(),
            '正式稿费单'=>ConsoleOperation::ready('ROYALTIES') && getenv('ADMIN_V2_ROYALTIES_LEDGER_ENABLED')==='1',
            '签约文件'=>getenv('ADMIN_V2_CONTRACTS_FILES_ENABLED')==='1','统计预汇总'=>getenv('ADMIN_V2_PULSE_ROLLUP')==='1'];
        $info['queue'] = $info['checks'] = $info['oldQueue'] = [];
        if ($this->rbac->isSuperAdmin((int)$user['id'])) {
            $info['queue'] = $this->db->query('SELECT operation_id AS operationId,actor,action,object_type AS objectType,
                object_id AS objectId,created_at+INTERVAL 8 HOUR AS created FROM ay_v2_operations o WHERE '.self::OVERDUE.
                ' ORDER BY created_at LIMIT 50')->fetchAll();
            $info['checks'] = $this->db->query('SELECT operation_id AS operationId,reviewer,conclusion,work_order AS workOrder,
                checked_at+INTERVAL 8 HOUR AS checked FROM ay_v2_operation_checks ORDER BY checked_at DESC LIMIT 20')->fetchAll();
            foreach (['author_status'=>'author_ucode','book_display'=>'book_id'] as $key=>$field) {
                $info['oldQueue'] = array_merge($info['oldQueue'],$this->db->query("SELECT operation_id AS operationId,actor_id AS actor,
                    '$key' AS action, $field AS objectId,created_at+INTERVAL 8 HOUR AS created FROM ay_v2_{$key}_operations
                    WHERE state IN ('pending','uncertain') AND updated_at<UTC_TIMESTAMP()-INTERVAL 5 MINUTE ORDER BY updated_at LIMIT 20")->fetchAll());
            }
        }
        return $info;
    }

    public function check(array $user,string $id,array $input): array
    {
        $this->rbac->requirePermission($user,'system.read');
        $code = $input['workOrder'] ?? null;
        $conclusion = $input['conclusion'] ?? null;
        if (!is_string($code) || !preg_match('/^[A-Z][A-Z0-9_-]{3,39}$/D',$code) || ($input['confirm'] ?? null)!==true
            || !in_array($conclusion,['absent','applied','repaired'],true)) {
            throw new HttpException(422,'请确认核对结论并填写内部工单编号，不填写任何个人信息。');
        }
        $this->db->beginTransaction();
        try {
            $this->rbac->lockSuperAdmin((int)$user['id']);
            $current = $this->rbac->lockActiveWriteActor($user,'system.read');
            $row = ConsoleOperation::query($this->db,'SELECT actor,action,book_id FROM ay_v2_operations o
                WHERE o.operation_id=? AND '.self::OVERDUE.' FOR UPDATE',[$id])->fetch();
            if (!$row) throw new HttpException(409,'该记录尚不能复核或已登记结论，请刷新。');
            if ((int)$row['actor']===(int)$user['id']) throw new HttpException(403,'不能复核自己的操作，请转交人工核对。');
            ConsoleOperation::query($this->db,'INSERT INTO ay_v2_operation_checks(operation_id,reviewer,conclusion,work_order,checked_at)
                VALUES(?,?,?,?,UTC_TIMESTAMP(6))',[$id,$user['id'],$conclusion,$code]);
            $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$user['id'],'actor_label'=>$current['display_name'],
                'actor_roles'=>$current['roles'],'action'=>'operation.checked','object_type'=>'operation','object_id'=>$id,
                'book_id'=>$row['book_id'],'detail'=>['operationId'=>$id,'conclusion'=>$conclusion,'workOrder'=>$code],
                'description'=>'已登记交叉复核结论，未重放或更改原业务操作。']);
            $this->db->commit();
            return ['recorded'=>true];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
