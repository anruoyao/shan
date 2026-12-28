<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__, 2) . '/include/chapter-publish.fun.php';
require_once dirname(__DIR__, 2) . '/include/book-description.fun.php';

/** Editorial queue, proofing and publication. Never expose raw HTML. */
final class Editorial
{
    private const ZONES = ['bjlj'=>'编辑力荐','rdjx'=>'热读精选','hrlz'=>'火热连载','qljz'=>'潜力佳作'];
    private const SHARED_ACTIONS = ['books.edit','books.review','books.tags','chapters.edit','chapters.review','chapters.schedule'];

    public function __construct(private PDO $reader, private Rbac $rbac, private Op $operations)
    {
    }

    public static function binEnabled(): bool
    {
        return getenv('ADMIN_V2_REVIEW_BIN_ENABLED')==='1';
    }

    public function queue(array $user, array $input): array
    {
        $kind = $input['kind'] ?? 'chapter';
        $chapter = $kind === 'chapter';
        $status = $input['status'] ?? '2';
        $keyword = $input['keyword'] ?? '';
        $bin=$status==='5' && self::binEnabled();
        if (!in_array($kind, ['chapter','book'], true) || !is_string($keyword) || mb_strlen($keyword)>100
            || (!$bin && !in_array($status, $chapter ? ['0','1','2','3','4'] : ['0','1','2'], true))) {
            throw new HttpException(422, '请核对队列筛选条件。');
        }
        $params = [];
        $needed=$chapter ? ['chapters.read'] : [];
        if ($bin) $needed[]=$kind.'s.retire';
        $scope = BookAccess::where($this->rbac, $user, $params, ...$needed);
        $from = $chapter ? 'ay_article a JOIN ay_content b ON b.id=a.id' : 'ay_content b';
        $fields = $chapter ? 'a.xid,a.xtitle,a.updated_at,a.first_published_at,
            (SELECT MAX(q.update_time) FROM ay_member_add_update q WHERE q.xid=a.xid) AS scheduled' : 'b.update_time AS updated_at';
        $order = $chapter ? 'a.xid' : 'b.id';
        $filter=$scope;
        if (self::binEnabled()) {
            $from.=' LEFT JOIN ay_editorial_bin r ON r.book_id=b.id AND r.chapter_id='.($chapter?'a.xid':'0');
            $filter.=$bin?' AND r.book_id IS NOT NULL':' AND r.book_id IS NULL';
            if ($bin) {
                $fields.=',r.removed_at';
                $order='r.removed_at DESC,'.$order;
            }
        }
        if (!$bin) {
            $filter.=' AND '.($chapter ? 'a' : 'b').'.status=?';
            $params[]=$status;
        }
        if (trim($keyword) !== '') {
            $prefix = strtr(trim($keyword), ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
            $filter .= " AND (b.title LIKE ? ESCAPE '!' OR b.author LIKE ? ESCAPE '!' OR b.id=?";
            array_push($params, $prefix, $prefix, ctype_digit($keyword) ? $keyword : 0);
            if ($chapter) {
                $filter .= " OR a.xtitle LIKE ? ESCAPE '!' OR a.xid=?";
                array_push($params, $prefix, ctype_digit($keyword) ? $keyword : 0);
            }
            $filter .= ')';
        }
        $page = max(1,min(100000, (int) ($input['current'] ?? 1)));
        $offset = ($page-1)*20;
        $count = Op::query($this->reader, "SELECT COUNT(*) FROM $from WHERE $filter", $params)->fetchColumn();
        $items = Op::query($this->reader, "SELECT b.id,b.title,b.author,b.ucode,$fields FROM $from
            WHERE $filter ORDER BY $order DESC LIMIT 20 OFFSET $offset", $params)->fetchAll();
        return ['records'=>$items,'total'=>(int) $count,'current'=>$page,'size'=>20,'binEnabled'=>self::binEnabled()];
    }

    private function load(PDO $pdo, array $user, int $book, int $chapter, ?string $write = null): array
    {
        $args = [$book];
        $needed = $chapter ? ['chapters.read','chapters.read.body'] : [];
        if ($write !== null) {
            $needed[] = $write;
            if ($write==='books.tags') $needed[]='books.edit';
            if (str_ends_with($write,'.retire')) $needed[]=($chapter?'chapters':'books').'.review';
        }
        $scope = in_array($write,self::SHARED_ACTIONS,true)
            ? BookAccess::reviewWhere($this->rbac,$user,$args,...$needed)
            : BookAccess::where($this->rbac,$user,$args,...$needed);
        $lock = $write === null ? '' : ' FOR UPDATE';
        $columns = $chapter ? '' : ',b.subtitle,b.keywords,b.description,b.tags,b.sorting,b.bjlj,b.rdjx,b.hrlz,b.qljz,b.zt,b.ico,b.update_time,b.content,b.app_channel';
        $row = Op::query($pdo, "SELECT b.id,b.title,b.author,b.uid,b.ucode,b.scode,b.acode,b.status$columns
            FROM ay_content b WHERE b.id=? AND b.mcode=18 AND $scope$lock", $args)->fetch();
        if (!$row) {
            throw new HttpException(404, '作品不存在或不在当前授权范围。');
        }
        if ($chapter) {
            $a = Op::query($pdo, 'SELECT xid,xtitle,content,author_say,sorting,status,first_published_at,updated_at
                FROM ay_article WHERE xid=? AND id=?' . $lock, [$chapter,$book])->fetch();
            if (!$a) {
                throw new HttpException(404, '章节不存在或不属于当前作品。');
            }
            $a['appointments'] = Op::query($pdo, 'SELECT idx,update_time FROM ay_member_add_update WHERE xid=? ORDER BY idx' . $lock, [$chapter])->fetchAll();
            $row['bookStatus'] = $row['status'];
            $row = $a + $row;
        }
        if (self::binEnabled()) {
            $row['removed']=Op::query($pdo,'SELECT removed_at,operation_id FROM ay_editorial_bin WHERE book_id=? AND chapter_id=?'.$lock,[$book,$chapter])->fetch() ?: null;
        }
        return $row;
    }

    private static function shared(array $user,array $row,string $permission): bool
    {
        return ($user['_legacy']['sharedReview'] ?? false) && (int)$row['ucode']===0
            && ((int)$row['status']===2 || ($permission==='chapters.schedule' && (int)$row['status']===3));
    }

    private function can(array $user, int $book, string $permission, ?array $row = null): bool
    {
        if (!$this->rbac->allows((int) $user['id'], $permission)) {
            return false;
        }
        $args = [$book];
        $scope = $row && self::shared($user,$row,$permission)
            ? BookAccess::reviewWhere($this->rbac,$user,$args,$permission)
            : BookAccess::where($this->rbac,$user,$args,$permission);
        return (bool) Op::query($this->reader, "SELECT 1 FROM ay_content b WHERE b.id=? AND $scope", $args)->fetchColumn();
    }

    /** Recheck this additional right after waiting for the actual manuscript lock. */
    private function guardShared(array $actor,array $row,string $permission,array $permissions): void
    {
        $p=$actor['_legacy'] ?? null;
        if (!$p || LegacyIdentity::fullAccess($p) || (int)$row['ucode']!==0) return;
        $live=$this->rbac->identity->directoryPolicy($p['id'],$p['code']);
        if (!self::shared(['_legacy'=>$live],$row,$permission) || $p['created']!==$live['created'] || $p['count']!==$live['count']
            || !in_array($row['acode'],$live['areas'],true)) throw new HttpException(403,'未分配稿件的状态或审校授权已变化。');
        foreach ($permissions as $grant) {
            if (!LegacyIdentity::permits($live,$grant)) throw new HttpException(403,'审校授权已变化。');
        }
    }

    private function reviewBlock(PDO $pdo, array $user, array $row): string
    {
        if (isset($row['xid'])) {
            $times = $row['appointments'];
            if ((int) $row['status'] === 4 || (!$times && (int) $row['status'] === 3) || count($times)>1
                || ($times && !sh_chapter_parse_appointment_time($times[0]['update_time']))) {
                return '预约未完成或记录异常，请先核实预约。';
            }
        } else {
            if (str_contains((string) $row['ico'], '697.')) return '涉及采集封面文件联动，请在旧后台复核。';
            if ((string)$row['zt']!=='') {
                if (!isset($user['_legacy']) || !BookPlacement::enabled('topics')
                    || !$this->rbac->allows((int)$user['id'],'books.topics.manage')) {
                    return '审核需同步专题索引，请由有专题操作权限的联动账号处理。';
                }
                $args=[$row['id']];
                $scope=self::shared($user,$row,'books.review')
                    ? BookAccess::reviewWhere($this->rbac,$user,$args,'books.topics.manage')
                    : BookAccess::where($this->rbac,$user,$args,'books.topics.manage');
                if (!Op::query($pdo,"SELECT 1 FROM ay_content b WHERE b.id=? AND $scope",$args)->fetchColumn()) {
                    return '此作品不在专题操作范围。';
                }
            }
            return BookPlacement::reviewIssue($pdo,$row);
        }
        return '';
    }

    public function detail(array $user, int $book, int $chapter): array
    {
        $row = $this->load($this->reader, $user, $book, $chapter);
        $row['version'] = Op::version($row);
        $row['blocked'] = $this->reviewBlock($this->reader,$user,$row);
        $domain = $chapter ? 'chapters' : 'books';
        $row['removedAt']=$row['removed']['removed_at'] ?? null;
        unset($row['removed']);
        $row['canRetire']=self::binEnabled() && isset($user['_legacy']) && $this->can($user,$book,$domain.'.retire')
            && $this->can($user,$book,$domain.'.review') && ($row['removedAt'] || (in_array((int)$row['status'],[0,2],true) && empty($row['appointments'])));
        if ($row['removedAt']) $row['blocked']='此稿已移入审稿回收站。恢复后仍需重新审核，不会直接发布。';
        $row['canReview'] = !$row['blocked'] && $this->can($user,$book,$domain.'.review',$row);
        $row['canEdit'] = (!$chapter || in_array((int) $row['status'], [0,2], true)) && $this->can($user,$book,$domain.'.edit',$row);
        $row['sharedPending'] = !LegacyIdentity::fullAccess($user['_legacy'] ?? null) && self::shared($user,$row,$domain.'.review');
        $row['canPromote'] = !$chapter && $this->can($user, $book, 'books.display.manage');
        $row['canChannel'] = !$chapter && $this->can($user,$book,'books.app.manage');
        if ($chapter) {
            $row['canSchedule']=BookPlacement::enabled('schedule') && count($row['appointments'])===1
                && sh_chapter_appointment_editable($row['status'],$row['appointments'][0]['update_time'],gmdate('Y-m-d H:i:s',time()+28800))
                && $this->can($user,$book,'chapters.schedule',$row);
        }
        if (!$chapter) {
            $row['topics']=BookPlacement::selection($row['zt']);
            if (isset($user['_legacy']) && $row['status']===1 && is_array($row['topics']) && BookPlacement::enabled('topics')
                && $this->can($user,$book,'books.topics.manage')) {
                $choices=BookPlacement::topics($this->reader);
                if (count($choices)<=1000 && BookPlacement::index($this->reader,$book)===$row['zt'] && !array_diff($row['topics'],array_column($choices,'code'))) {
                    $row['topicChoices']=$choices;
                    $row['topicsVersion']=Op::version($choices);
                } else {
                    $row['topicWarning']='专题索引与作品记录不一致或清单过大，请在旧站核对。';
                }
            }
            if (LegacyIdentity::fullAccess($user['_legacy'] ?? null) && BookPlacement::enabled('assign') && $this->can($user,$book,'books.assign')) {
                $row['editors']=BookPlacement::editors($this->reader,$row['acode']);
            }
            $row['cover']=LegacyReadModel::coverPath($row['ico']);
            $row['canTag']=isset($user['_legacy']) && BookTags::enabled() && $row['canEdit'] && $this->can($user,$book,'books.tags',$row);
            $row['categories']=$row['canEdit'] && (!$row['tags'] || $row['canTag']) ? array_values(array_filter(Manuscripts::categories($this->reader,$user),
                static fn(array $item):bool=>$item['acode']===$row['acode'])) : [];
        }
        $row['writable'] = Op::ready('EDITORIAL');
        $row['canMessage'] = !$row['removedAt'] && (int)$row['uid']>4 && ReviewMessage::enabled($this->rbac,$user);
        $html = (string) $row['content'];
        if ($chapter) {
            $proof=ChapterProof::view($html);
            $row['body']=$proof['body'];
            $row['plain']=($proof['format'] ?? null)==='text';
            $row['proofSegments']=$row['canEdit'] ? $proof['segments'] ?? [] : [];
            $row['proofReason']=$proof['reason'] ?? '';
        } else {
            $row['description'] = sh_book_description_text($row['description'], true);
            $row['plain'] = !preg_match('~<(?!/?p>|br\s*/?>)~i', $html) && strlen($html) <= 48000;
            $row['body'] = trim(html_entity_decode(strip_tags(preg_replace('~(?:</p>|<br\s*/?>)~i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        unset($row['content'], $row['ico'], $row['zt']);
        return $row;
    }

    public function submit(array $actor, int $book, int $chapter, array $input): array
    {
        $action = $input['action'] ?? '';
        $resource = $chapter ? 'chapter' : 'book';
        $permission = match ($action) {
            'approve','withdraw','resubmit' => $resource . 's.review',
            'edit' => $resource . 's.edit',
            'tags'=>'books.tags',
            'retire','restore'=>$resource.'s.retire',
            'promote' => 'books.display.manage',
            'app' => 'books.app.manage',
            'schedule'=>'chapters.schedule','assign'=>'books.assign','topics'=>'books.topics.manage',
            default => throw new HttpException(422, '不支持该编辑操作。'),
        };
        if ((in_array($action,['promote','app','assign','topics','tags'],true) && $chapter) || (in_array($action,['resubmit','schedule'],true) && !$chapter)
            || array_diff(array_keys($input), ['action','version','operationId','confirm','changes'])) {
            throw new HttpException(422, '操作与当前对象不匹配。');
        }
        $permissions = ['books.read',$permission];
        // Refuse out-of-scope object IDs before persisting a target in the ledger.
        $row=$this->load($this->reader,$actor,$book,$chapter);
        $shared=in_array($permission,self::SHARED_ACTIONS,true) ? $row : null;
        $extra=match ($action) {
            'tags'=>'books.edit','retire','restore'=>$resource.'s.review',default=>null,
        };
        if ($extra) {
            if (!isset($actor['_legacy']) || !($action==='tags' ? BookTags::enabled() : self::binEnabled()) || !$this->can($actor,$book,$extra,$shared)) {
                throw new HttpException(403,'当前未开启此操作或缺少联动身份及对应权限。');
            }
            $permissions[]=$extra;
        }
        if (!$chapter && $action==='edit' && isset($input['changes']['cover'])) $permissions[]='media.read';
        if ($chapter) {
            array_push($permissions, 'chapters.read','chapters.read.body');
        }
        if (!$this->can($actor,$book,$permission,$shared)) {
            throw new HttpException(403, '当前对象没有此操作权限。');
        }
        return $this->operations->run('EDITORIAL',$actor,$input,"$resource.$action",$resource,(string) ($chapter ?: $book),
            (string) $book,$permissions,function (PDO $pdo, array $current) use ($book,$chapter,$permission,$permissions,$input,$action) {
                if (in_array($action,['tags','retire','restore'],true) && !isset($current['_legacy'])) throw new HttpException(403,'联动身份已变化。');
                if ($action==='tags') {
                    $pdo->exec('SET SESSION lock_wait_timeout=4');
                    $pdo->exec('LOCK TABLES ay_content AS b WRITE, ay_content_sort READ, ay_tagindex WRITE, ay_taglist WRITE'
                        .(self::binEnabled()?', ay_editorial_bin WRITE':''));
                    try {
                        $row=$this->load($pdo,$current,$book,0,$permission);
                        Op::compare($row,$input['version'] ?? null);
                        $this->guardShared($current,$row,$permission,$permissions);
                        if (!empty($row['removed'])) throw new HttpException(409,'请先恢复该稿。');
                        return BookTags::change($pdo,$current,$row,is_array($input['changes'] ?? null)?$input['changes']:[]);
                    } finally {
                        $pdo->exec('UNLOCK TABLES');
                    }
                }
                Op::requireInnoDB($pdo, 'ay_content', ...($chapter ? ['ay_article','ay_member_add_update'] : []),
                    ...(self::binEnabled()?['ay_editorial_bin']:[]));
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->beginTransaction();
                $row = $this->load($pdo, $current, $book, $chapter, $permission);
                Op::compare($row, $input['version'] ?? null);
                $this->guardShared($current,$row,$permission,$permissions);
                if (in_array($action,['retire','restore'],true)) {
                    if (isset($input['changes'])) throw new HttpException(422,'回收和恢复时不可夹带编辑。');
                    $before=(int)$row['status'];
                    if ($action==='retire') {
                        if (!empty($row['removed']) || !in_array($before,[0,2],true) || !empty($row['appointments'])) {
                            throw new HttpException(409,'仅可回收未公开且没有预约的稿件，请先核实原状态。');
                        }
                        $next=0;
                        Op::query($pdo,'INSERT INTO ay_editorial_bin(book_id,chapter_id,operation_id,removed_at) VALUES (?,?,?,NOW())',[$book,$chapter,$input['operationId']]);
                    } else {
                        if (empty($row['removed'])) throw new HttpException(409,'稿件不在回收站。');
                        // Never undo a subsequent legacy publication or alter an appointment from this desk.
                        $next=$before===0 && empty($row['appointments']) ? 2 : $before;
                        Op::query($pdo,'DELETE FROM ay_editorial_bin WHERE book_id=? AND chapter_id=?',[$book,$chapter]);
                    }
                    if ($before!==$next) {
                        $this->review($pdo,$row,$next===0?'withdraw':'resubmit');
                    }
                    $pdo->commit();
                    return ['before'=>['status'=>$before],'after'=>['status'=>$next,'inBin'=>$action==='retire']];
                }
                if (!empty($row['removed'])) throw new HttpException(409,'请在审稿回收站恢复后再处理。');
                if (in_array($action,['topics','assign','schedule'],true)) {
                    $change=$input['changes'] ?? [];
                    $expected=$action==='topics'?['topics','topicsVersion']:[$action];
                    if (!is_array($change) || count($expected)!==count($change) || array_diff($expected,array_keys($change))) {
                        throw new HttpException(422,'请核对更改字段。');
                    }
                    $event=match ($action) {
                        'assign'=>BookPlacement::assign($pdo,$current,$row,$change['assign']),
                        'topics'=>BookPlacement::setTopics($pdo,$current,$row,$change['topics'],$change['topicsVersion']),
                        'schedule'=>BookPlacement::schedule($pdo,$row,$change['schedule']),
                    };
                    $pdo->commit();
                    return $event;
                }
                if ($action==='app') {
                    $values=$input['changes'] ?? null;
                    if (!is_array($values) || array_keys($values)!==['app_channel'] || !in_array($values['app_channel'],[0,1,2],true)
                        || (int)$row['app_channel']===$values['app_channel']) throw new HttpException(422,'请指定与当前不同的有效 App 站内频道。');
                    Op::query($pdo,'UPDATE ay_content SET app_channel=?,update_user=? WHERE id=? AND mcode=18',[$values['app_channel'],'v2:'.$current['id'],$book]);
                    $fields=['app_channel'];
                } elseif (in_array($action, ['edit','promote'], true)) {
                    $fields = $this->edit($pdo, $row, $input['changes'] ?? null, $action==='promote', (int) $current['id']);
                } else {
                    $block = $this->reviewBlock($pdo,$current,$row);
                    if ($block !== '') {
                        throw new HttpException(409, $block);
                    }
                    $this->review($pdo, $row, $action);
                    $fields = ['status'];
                }
                $after = $this->load($pdo, $current, $book, $chapter, $permission);
                if ($action === 'promote') {
                    $placements = [];
                    foreach ($fields as $field) {
                        if ((string) $after[$field] !== (string) $input['changes'][$field]) {
                            throw new HttpException(409, '专区设置未生效，请刷新后再试。');
                        }
                        $placements[] = ((int) $after[$field] === 1 ? '已开启' : '已撤销') . '「' . self::ZONES[$field] . '」';
                    }
                    $notice = AuthorNotice::send($pdo, $current, (int) $row['uid'], 'placement', $input['operationId'],
                        implode('，', $placements) . '。', $book, (string) $row['title']);
                }
                $safe = array_flip(['status','sorting','first_published_at','app_channel','scode',...array_keys(self::ZONES)]);
                if (!$chapter && $row['zt'] && in_array($action,['approve','withdraw'],true)) {
                    BookPlacement::publishIndex($pdo,$row,$action==='approve');
                    $fields[]='topic_index';
                }
                $pdo->commit();
                return ['notice'=>$notice ?? null, 'before'=>array_intersect_key($row,$safe),
                    'after'=>array_intersect_key($after,$safe)+['fields'=>$fields]];
            });
    }

    private function review(PDO $pdo, array $row, string $action): void
    {
        $old = (int) $row['status'];
        $target = match ($action) {'approve'=>1,'withdraw'=>0,'resubmit'=>2};
        if ($old === $target || !in_array($old,[0,1,2,3],true)) {
            throw new HttpException(409, '当前状态不支持此次操作。');
        }
        if (!isset($row['xid'])) {
            $change = Op::query($pdo, 'UPDATE ay_content SET status=? WHERE id=? AND status=?', [$target,$row['id'],$old]);
        } else {
            $id = (int) $row['xid'];
            if ($target === 1) {
                // Exactly the decision used by sh_chapter_approve, including future appointments.
                $decision = sh_chapter_approval_sql('ay_article', (string) $id, 'NOW()');
                $future = $decision['future'];
                $change = Op::query($pdo, "UPDATE ay_article SET
                    first_published_at=IF($future,first_published_at,COALESCE(first_published_at,NOW())),
                    updated_at=IF($future,updated_at,NOW()),status={$decision['nextStatus']}
                    WHERE xid=? AND id=? AND {$decision['eligible']}", [$id,$row['id']]);
            } else {
                if ($old===1) {
                    Op::query($pdo, 'DELETE q FROM ay_member_add_update q JOIN ay_article a ON a.xid=q.xid
                        WHERE q.xid=? AND a.id=? AND a.status=1', [$id,$row['id']]);
                }
                $change = Op::query($pdo, 'UPDATE ay_article SET status=? WHERE xid=? AND id=? AND ' . sh_chapter_status_change_guard_sql(), [$target,$id,$row['id']]);
            }
        }
        if ($change->rowCount() !== 1) {
            throw new HttpException(409, '状态未变化，请核实预约时间与当前状态。');
        }
    }

    private function edit(PDO $pdo, array $row, mixed $changes, bool $promote, int $actor): array
    {
        $chapter = isset($row['xid']);
        if (!is_array($changes) || !$changes || ($chapter && !in_array((int) $row['status'],[0,2],true))) {
            throw new HttpException(422, '仅可修改未公开、待审章节或可编辑的作品字段。');
        }
        $limits = $chapter ? ['xtitle'=>255,'sorting'=>0,'body'=>0,'segments'=>0]
            : ['title'=>255,'subtitle'=>100,'author'=>30,'keywords'=>200,'sorting'=>0,'cover'=>100,'scode'=>0,'body'=>4000,'description'=>500];
        if (array_diff(array_keys($changes), array_keys($promote ? self::ZONES : $limits))) {
            throw new HttpException(422, '存在不允许修改的字段。');
        }
        if (array_key_exists('body',$changes) && array_key_exists('segments',$changes)) throw new HttpException(422,'一次只能使用一种正文编辑方式。');
        $values = [];
        foreach ($changes as $field=>$value) {
            if ($field==='subtitle' && !in_array($value,['','1'],true)) throw new HttpException(422,'请选择连载或完结。');
            if ($chapter && in_array($field,['body','segments'],true)) {
                $value=ChapterProof::save($pdo,(string)$row['content'],$field,$value);
                $field='content';
            } elseif ($field==='scode') {
                if (!is_int($value) || $value<=0 || (string)$row['tags']!=='' || !Op::query($pdo,
                    "SELECT 1 FROM ay_content_sort WHERE scode=? AND mcode='18' AND acode=? AND status=1",[$value,$row['acode']])->fetchColumn()
                    || Op::query($pdo,'SELECT 1 FROM ay_taglist WHERE id=? LIMIT 1',[$row['id']])->fetchColumn()) {
                    throw new HttpException(409,'栏目不可用或作品涉及标签索引，请在旧后台核对。');
                }
            } elseif ($promote || $field==='sorting') {
                if (!is_int($value) || $value<0 || $value>($promote ? 1 : 2147483647)) {
                    throw new HttpException(422, '专区或排序值无效。');
                }
            } elseif ($field === 'description') {
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value)>$limits[$field]
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                    throw new HttpException(422, '简介格式有误或超过 500 字。');
                }
                $value=trim(str_replace(["\r\n","\r"],"\n",$value));
                if ($value===sh_book_description_text($row['description'], true)) continue;
                $stored=sh_book_description_store($value);
                Manuscripts::assertLegacyWords($pdo,$value,$stored);
                $value=$stored;
            } else {
                $value = Manuscripts::text($value,$limits[$field],in_array($field,['title','xtitle','body','cover'],true));
                if ($field==='cover') {
                    $this->operations->requireMedia($value);
                    $field='ico';
                } elseif ($field === 'body') {
                    if (strlen($value)>48000 || strlen($row['content'])>48000 || preg_match('~<(?!/?p>|br\s*/?>)~i', $row['content'])) {
                        throw new HttpException(422, '复杂排版的作品附文需用原编辑器。');
                    }
                    $value = Manuscripts::paragraphs($pdo,$value);
                    $field = 'content';
                }
            }
            if ((string) $row[$field] !== (string) $value) {
                $values[$field] = $value;
            }
        }
        if (!$values) {
            throw new HttpException(422, '未检测到内容变更。');
        }
        $columns = implode('=?,', array_keys($values)) . '=?';
        if ($chapter) {
            $stamp = isset($values['xtitle']) || isset($values['content']) ? ',updated_at=NOW()' : '';
            Op::query($pdo, "UPDATE ay_article SET $columns$stamp WHERE xid=? AND id=?", [...array_values($values),$row['xid'],$row['id']]);
        } else {
            $meta = !$promote && array_diff(array_keys($values),['sorting']);
            $stamp = $meta ? ',update_time=NOW(),update_user=?' : '';
            Op::query($pdo, "UPDATE ay_content SET $columns$stamp WHERE id=?", [...array_values($values),...($meta ? ['v2:'.$actor] : []),$row['id']]);
        }
        return array_keys($values);
    }
}
