<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__, 2) . '/include/member/include/book-contract.fun.php';
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__, 2));
}

final class ContractDesk
{
    private const FIELDS=['author_name','pen_name','mobile','qq','username'];
    private const COLUMNS='c.id AS contractId,c.author_uid,c.editor_ucode,c.initiator_type,c.status,c.source,c.created_at,
        c.updated_at,c.author_agreed_at,c.editor_agreed_at,c.signed_at,c.cancelled_at';

    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations, private Audit $audit,
        private ?\Closure $renderPages = null)
    {
    }

    public function page(array $actor, array $input): array
    {
        $view=$input['view'] ?? 'pending';
        $args=[];
        $where=BookAccess::where($this->rbac,$actor,$args,'contracts.read').Distribution::search($input,$args);
        $where.=match ($view) {
            'all'=>' AND (c.id IS NOT NULL OR (b.uid>4 AND b.status=1))',
            'pending'=>" AND c.status IN ('pending_editor','pending_author')",
            'unsigned'=>" AND b.uid>4 AND b.status=1 AND NOT EXISTS (SELECT 1 FROM ay_book_contract t WHERE t.book_id=b.id AND t.status IN ('pending_editor','pending_author','signed'))",
            'signed'=>" AND c.status='signed'",'cancelled'=>" AND c.status='cancelled'",'rejected'=>" AND c.status='rejected'",
            'missing'=>" AND c.source='legacy' AND c.status IN ('signed','cancelled')
                AND CASE WHEN JSON_VALID(CONVERT(FROM_BASE64(c.contract_data) USING utf8mb4)) THEN
                JSON_LENGTH(CONVERT(FROM_BASE64(c.contract_data) USING utf8mb4),'$.missing_fields')>0 ELSE 0 END",
            default=>throw new HttpException(422,'请选择签约队列。'),
        };
        $unsigned=$view==='unsigned';
        $from=' FROM ay_content b '.($unsigned?'':($view==='all'?' LEFT':'').' JOIN ay_book_contract c ON c.book_id=b.id')." WHERE $where";
        $total=(int) Op::query($this->db,'SELECT COUNT(*)'.$from,$args)->fetchColumn();
        $page=max(1,min(100000,(int)($input['current'] ?? 1)));
        $offset=($page-1)*20;
        $select=$unsigned?"0 AS contractId,'unsigned' AS status,b.create_time AS created_at":self::COLUMNS;
        $sort=$unsigned?'b.id':'c.id';
        $rows=Op::query($this->db,"SELECT b.id,b.title,b.author,b.uid,b.ucode,$select$from ORDER BY $sort DESC LIMIT 20 OFFSET $offset",$args)->fetchAll();
        foreach ($rows as &$row) {
            $row['contractId'] ??= 0;
            $row['status'] ??= 'unsigned';
        }
        unset($row);
        return ['total'=>$total,'size'=>20,'current'=>$page,'records'=>$rows];
    }

    private function row(PDO $pdo, array $actor, int $book, int $contract, array $needs=[], bool $lock=false): array
    {
        $args=[$book];
        $where=BookAccess::where($this->rbac,$actor,$args,'contracts.read',...$needs);
        $forUpdate=$lock?' FOR UPDATE':'';
        $row=Op::query($pdo,"SELECT b.id,b.uid,b.title,b.author,b.ucode,b.acode,b.status AS bookStatus FROM ay_content b
            WHERE b.id=? AND $where$forUpdate",$args)->fetch();
        if (!$row) {
            throw new HttpException(404,'作品不存在或无权访问。');
        }
        if (!$contract) {
            if ((int)$row['bookStatus']!==1 || (int)$row['uid']<=4 || Op::query($pdo,"SELECT 1 FROM ay_book_contract
                WHERE book_id=? AND status IN ('pending_editor','pending_author','signed') LIMIT 1$forUpdate",[$book])->fetchColumn()) {
                throw new HttpException(409,'该书尚未通过审核、没有作者，或已有有效签约/申请。');
            }
            return $row+['status'=>'unsigned','contractId'=>0];
        }
        $record=Op::query($pdo,'SELECT '.self::COLUMNS.',c.contract_no,c.contract_file,SHA2(c.contract_data,256) AS snapshotVersion
            FROM ay_book_contract c WHERE c.id=? AND c.book_id=?'.$forUpdate,[$contract,$book])->fetch();
        if (!$record) {
            throw new HttpException(404,'该书无此签约记录。');
        }
        return $row+$record;
    }

    private static function fileGate(): bool
    {
        return getenv('ADMIN_V2_CONTRACTS_FILES_ENABLED')==='1' && class_exists('ZipArchive')
            && class_exists('DOMDocument') && is_file(book_contract_template_path());
    }

    private function eligible(array $actor, array $row, string $action): bool
    {
        if (!isset($actor['_legacy']) || (isset($row['author_uid']) && $row['author_uid']!=$row['uid'])) {
            return false;
        }
        return match ($action) {
            'start'=>$row['status']==='unsigned',
            'approve'=>$row['status']==='pending_editor' && $row['author_agreed_at'] && self::fileGate(),
            'reject'=>$row['status']==='pending_editor',
            'cancel'=>$row['status']==='signed' && LegacyIdentity::fullAccess($actor['_legacy']),
            'manual'=>in_array($row['status'],['signed','cancelled'],true) && $row['source']==='legacy' && self::fileGate(),
            'preview'=>in_array($row['status'],['signed','cancelled','pending_author','pending_editor'],true) && self::fileGate(),
            'download'=>in_array($row['status'],['signed','cancelled'],true) && self::fileGate() && $row['contract_file']!=='',
            default=>false,
        };
    }

    private static function permissions(string $action): array
    {
        return match ($action) {
            'start','reject'=>['contracts.manage'],
            'approve'=>['contracts.manage','contracts.document'],
            'cancel'=>['contracts.manage','contracts.cancel'],
            'manual'=>['contracts.manage','contracts.document','contracts.supplement'],
            'preview','download'=>['contracts.document'],
            default=>throw new HttpException(422,'未支持的签约动作。'),
        };
    }

    public function detail(array $actor, int $book, int $contract): array
    {
        $row=$this->row($this->db,$actor,$book,$contract);
        $row['version']=Op::version($row);
        $actions=[];
        foreach (['start','approve','reject','manual','cancel','preview','download'] as $action) {
            if (!$this->eligible($actor,$row,$action) || (!in_array($action,['preview','download'],true) && !Op::ready('CONTRACTS'))) {
                continue;
            }
            try {
                $this->row($this->db,$actor,$book,$contract,self::permissions($action));
                $actions[]=$action;
            } catch (HttpException $e) {
                if (!in_array($e->status,[403,404],true)) {
                    throw $e;
                }
            }
        }
        unset($row['contract_no'],$row['contract_file'],$row['snapshotVersion']);
        return $row+['actions'=>$actions];
    }

    public function submit(array $actor,int $book,int $contract,array $input): array
    {
        $action=$input['action'] ?? '';
        if (!in_array($action,['start','approve','reject','cancel','manual'],true) || array_diff(array_keys($input),
            ['action','operationId','version','confirm',...($action==='manual'?['fields']:['message'])])) {
            throw new HttpException(422,'请核对操作类型和输入内容。');
        }
        $fields=$input['fields'] ?? [];
        if ($action==='manual' && (!is_array($fields) || array_diff(array_keys($fields),self::FIELDS)
            || array_diff(self::FIELDS,array_keys($fields)) || count(array_filter($fields,'is_string'))!==count(self::FIELDS))) {
            throw new HttpException(422,'请完整填写历史合同的五项资料。');
        }
        $needed=self::permissions($action);
        $row=$this->row($this->db,$actor,$book,$contract,$needed);
        if (!$this->eligible($actor,$row,$action)) {
            throw new HttpException(403,'请核对责编、签约状态、旧站身份和文件开关。');
        }
        $message=$action==='manual' ? null : AuthorNotice::text($input['message'] ?? null);
        return $this->operations->run('CONTRACTS',$actor,$input,'contract.'.$action,$contract?'book_contract':'book',
            (string)($contract?:$book),(string)$book,['books.read','contracts.read',...$needed],
            function(PDO $pdo,array $current) use ($action,$fields,$input,$book,$contract,$needed,$row,$message) {
                Op::requireInnoDB($pdo,'ay_content','ay_book_contract','ay_member');
                $pdo->beginTransaction();
                // Same lock order as legacy start and member removal. Refuse a transferred book.
                if ($action!=='cancel' && !Op::query($pdo,'SELECT ucode FROM ay_member WHERE ucode=? LIMIT 1 FOR UPDATE',[$row['uid']])->fetchColumn()) {
                    throw new HttpException(409,'作者账号不存在。');
                }
                $locked=$this->row($pdo,$current,$book,$contract,$needed,true);
                Op::compare($locked,$input['version'] ?? null);
                if ($locked['uid']!==$row['uid'] || !$this->eligible($current,$locked,$action)) {
                    throw new HttpException(409,'签约信息已变化，请重新核对。');
                }
                if ($action==='manual' && !empty($locked['contract_no']) && !preg_match('/^[A-Za-z0-9_-]{1,50}$/D',$locked['contract_no'])) {
                    throw new HttpException(409,'旧合同编号格式特殊，需人工核实。');
                }
                // Stage before any DOCX generation. The driver cannot commit this caller-owned transaction.
                if ($message!==null) {
                    $notice=AuthorNotice::send($pdo,$current,(int)$locked['uid'],'contract_'.$action,$input['operationId'],
                        $message,$book,$locked['title']);
                }
                $editor=(int)$current['legacyUcode'];
                $fullEditor=LegacyIdentity::fullAccess($current['_legacy']);
                $driver=new ContractDriver($pdo);
                $result=$driver->call(static fn()=>match ($action) {
                    'start'=>book_contract_start($book,'editor',$editor,$fullEditor),
                    'approve'=>book_contract_agree($contract,'editor',$editor,$fullEditor),
                    'reject'=>book_contract_reject($contract,'editor',$editor,$fullEditor),
                    'cancel'=>book_contract_cancel($contract,$editor,$fullEditor),
                    'manual'=>book_contract_update_legacy_fields($contract,$fields),
                });
                if (empty($result['ok'])) {
                    throw new HttpException(409,$result['message'] ?? '原签约流程未通过。');
                }
                $id=$contract ?: (int)($result['id'] ?? 0);
                $next=Op::query($pdo,'SELECT status,author_agreed_at,editor_agreed_at FROM ay_book_contract WHERE id=? AND book_id=?',[$id,$book])->fetch();
                $expected=match ($action) {'start'=>'pending_author','approve'=>'signed','reject'=>'rejected','cancel'=>'cancelled','manual'=>$locked['status']};
                if (!$driver->accepted($action==='manual') || !$next || $next['status']!==$expected
                    || ($action==='approve' && (!$next['author_agreed_at'] || !$next['editor_agreed_at']))) {
                    throw new \RuntimeException('Contract result needs review.');
                }
                $pdo->commit();
                return ['notice'=>$notice ?? null,'before'=>['status'=>$locked['status']],
                    'after'=>['status'=>$expected,'contractId'=>$id,'regenerated'=>$action==='manual']];
            });
    }

    /** Called only on explicit document requests. Do not cache or put content in logs. */
    public function document(array $actor,int $book,int $contract,string $action): array
    {
        $row=$this->row($this->db,$actor,$book,$contract,['contracts.document']);
        if (!in_array($action,['preview','download'],true) || !$this->eligible($actor,$row,$action)) {
            throw new HttpException(403,'当前身份、状态或文件配置不允许查看此合同。');
        }
        $args=[$contract,$book,$row['uid']];
        $where=BookAccess::where($this->rbac,$actor,$args,'contracts.read','contracts.document');
        $raw=Op::query($this->db,"SELECT c.contract_data,c.contract_file,c.contract_no,c.status FROM ay_book_contract c JOIN ay_content b
            ON b.id=c.book_id AND c.author_uid=b.uid WHERE c.id=? AND c.book_id=? AND b.uid=? AND $where",$args)->fetch();
        if (!$raw || $raw['status']!==$row['status']) {
            throw new HttpException(409,'签约状态已变更。');
        }
        $pending = in_array($raw['status'], ['pending_author','pending_editor'], true);
        $file = (string) $raw['contract_file'];
        $xml = '';
        if ($action === 'download' || (!$pending && $file !== '')) {
            $path=book_contract_resolve_file($file);
            if (!$path || !preg_match('~^book-contract-'.$contract.'-'.$book.'-[0-9]{8}\.docx$~D',$file) || is_link($path)) {
                throw new HttpException(404,'未找到与该合同和作品匹配的文件。');
            }
            $source = 'archive';
        } else {
            $snapshot=book_contract_decode_snapshot($raw['contract_data']);
            if (!$snapshot && $pending) {
                $day=gmdate('Y-m-d',time()+28800);
                $snapshot=(new ContractDriver($this->db))->call(static fn()=>book_contract_snapshot($row,
                    book_contract_profile((int)$row['uid']),$book.'-'.str_replace('-','',$day),$day));
            }
            if (!$snapshot || (int)($snapshot['book_id'] ?? 0)!==$book) {
                throw new HttpException(409,'快照或模板不可用于该作品，无法预览。');
            }
            $source = $pending ? 'draft' : 'snapshot';
            $path = book_contract_template_path();
            $xml = ContractPreview::draftXml($snapshot);
        }
        if ($action === 'preview') {
            $render = $this->renderPages ?? ContractPreview::render(...);
            $pages = $render(ContractPreview::read($path), $xml);
            // Rendering may take seconds. Never serve a superseded document or a transferred work.
            $latest = $this->row($this->db, $actor, $book, $contract, ['contracts.document']);
            Op::compare($latest, Op::version($row));
            $out = ['source'=>$source, 'pages'=>$pages];
        } else {
            $out = ['file'=>$file];
        }
        $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$actor['id'],'actor_label'=>$actor['display_name'],
            'actor_roles'=>array_column($actor['roles'],'code'),'action'=>'contract.'.$action,'object_type'=>'book_contract',
            'object_id'=>(string)$contract,'book_id'=>(string)$book,'description'=>'签约资料经单独鉴权后提供。']);
        return $out;
    }
}
