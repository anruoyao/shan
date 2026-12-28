<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

require_once dirname(__DIR__, 2) . '/include/gf/monthly.php';
require_once dirname(__DIR__, 2) . '/include/author-points.fun.php';
if (!function_exists('escape_string')) {
    require_once dirname(__DIR__, 2) . '/core/function/handle.php';
}

/** Monthly estimates and formal royalty entries are never merged or paid here. */
final class RoyaltyDesk
{
    private const LEDGER = ['add','edit','delete'];
    private const FIELDS = ['yf','mc','je','dy','qd','pt','update_time'];
    private const STAT = 's.idx,s.author_uid,s.gross_rmb,s.dy_calculated_fen,s.dy_fen,s.dy_manual,s.qd_fen,s.qd_manual,s.channel_enabled,s.formula_version,s.update_time';

    public function __construct(private PDO $db, private Rbac $rbac, private Op $operations)
    {
    }

    private static function period(mixed $input): string
    {
        if (!is_string($input) || strlen($input)!==7 || !gf_monthly_valid_period($input) || (int)$input<1000 || (int)$input>=9999) {
            throw new HttpException(422,'请选择有效月份（YYYY-MM）。');
        }
        return $input;
    }

    private static function amounts(array $row): array
    {
        foreach (['dy_calculated_fen'=>'calculated','dy_fen'=>'dy','qd_fen'=>'qd'] as $field=>$key) {
            $row[$key]=$row[$field]===null?null:gf_monthly_fen_text($row[$field]);
            unset($row[$field]);
        }
        return $row;
    }

    public function page(array $actor, array $input): array
    {
        $period=self::period(($input['period'] ?? '') ?: gf_monthly_previous_period());
        $filter=$input['view'] ?? 'monthly';
        $args=[$period];
        $where=BookAccess::where($this->rbac,$actor,$args,'royalties.read').Distribution::search($input,$args);
        $where.=match ($filter) {
            'monthly'=>' AND s.idx IS NOT NULL',
            'pending'=>' AND s.channel_enabled=1 AND s.qd_fen IS NULL',
            'books'=>' AND b.uid>0',
            'manual'=>' AND s.dy_manual=1',
            default=>throw new HttpException(422,'不支持的稿费筛选条件。'),
        };
        // Match the current holder, not a previous owner's stat or someone else's statement.
        $from=" FROM ay_content b LEFT JOIN ay_gf_monthly_stat s ON s.book_id=b.id AND s.author_uid=b.uid AND s.period=? WHERE $where";
        $summary=Op::query($this->db,'SELECT COUNT(*) AS total,COUNT(s.idx) AS calculatedCount,
            COALESCE(SUM(s.dy_fen),0) AS dy,COALESCE(SUM(IF(s.channel_enabled=1,s.qd_fen,0)),0) AS qd,
            COUNT(IF(s.channel_enabled=1 AND s.qd_fen IS NULL,1,NULL)) AS pending'.$from,$args)->fetch();
        $summary['dy']=gf_monthly_fen_text($summary['dy']);
        $summary['qd']=gf_monthly_fen_text($summary['qd']);
        $page=max(1,min(100000,(int)($input['current'] ?? 1)));
        $offset=($page-1)*20;
        $rows=Op::query($this->db,'SELECT b.id,b.title,b.author,b.uid,'.self::STAT.$from." ORDER BY s.dy_fen DESC,b.id LIMIT 20 OFFSET $offset",$args)->fetchAll();
        return ['summary'=>$summary,'period'=>$period,'total'=>(int)$summary['total'],'current'=>$page,'size'=>20,
            'records'=>array_map(self::amounts(...),$rows)];
    }

    private function snapshot(PDO $pdo, array $actor, int $book, string $period, ?string $write=null): array
    {
        $args=[$book];
        $where=BookAccess::where($this->rbac,$actor,$args,'royalties.read',...($write ? [$write] : []));
        $driver=new MonthlyDriver($pdo);
        $fields=gf_monthly_channel_fields($driver);
        $select=$fields?',b.'.implode(',b.',$fields):'';
        $lock=$write?' FOR UPDATE':'';
        $row=Op::query($pdo,"SELECT b.id,b.title,b.author,b.uid,b.ucode,b.acode$select FROM ay_content b WHERE b.id=? AND $where$lock",$args)->fetch();
        if (!$row || (int)$row['uid']<=0) {
            throw new HttpException(404,'作品不存在、未绑定作者或不在授权范围内。');
        }
        $stat=Op::query($pdo,'SELECT '.self::STAT.' FROM ay_gf_monthly_stat s WHERE s.book_id=? AND s.author_uid=? AND s.period=?'.$lock,[$book,$row['uid'],$period])->fetch();
        $records=Op::query($pdo,'SELECT idx,author_uid,yf,mc,je,dy,qd,pt,update_time FROM ay_gf WHERE id=? AND author_uid=? ORDER BY idx DESC LIMIT 201',[$book,$row['uid']])->fetchAll();
        return ['book'=>$row,'period'=>$period,'channel'=>gf_monthly_channel_enabled($row,$fields),'stat'=>$stat?:null,'records'=>$records];
    }

    private function writable(array $actor, int $book, string $permission): bool
    {
        if (!isset($actor['_legacy']) || !Op::ready('ROYALTIES') || !$this->rbac->allows((int)$actor['id'],$permission)) {
            return false;
        }
        $params=[$book];
        $where=BookAccess::where($this->rbac,$actor,$params,'royalties.read',$permission);
        return (bool) Op::query($this->db,"SELECT 1 FROM ay_content b WHERE b.id=? AND $where",$params)->fetchColumn();
    }

    public function detail(array $actor,int $book,string $month): array
    {
        $row=$this->snapshot($this->db,$actor,$book,self::period($month));
        $row['version']=Op::version($row);
        $row['book']=array_intersect_key($row['book'],array_flip(['id','title','author','uid']));
        $row['stat']=$row['stat']?self::amounts($row['stat']):null;
        $row['truncated']=count($row['records'])>200;
        $row['records']=array_slice($row['records'],0,200);
        $row['monthlyWrite']=$this->writable($actor,$book,'royalties.manage');
        $row['ledgerWrite']=$this->writable($actor,$book,'royalties.ledger.manage') && getenv('ADMIN_V2_ROYALTIES_LEDGER_ENABLED')==='1';
        $row['canCalculate']=$row['monthlyWrite'] && self::coinRate()!==null && (int)$row['book']['uid']>4;
        return $row;
    }

    private static function coinRate(): ?string
    {
        $rate=(string)getenv('ADMIN_V2_ROYALTIES_COIN_RATE');
        return preg_match('/^\d{1,8}(?:\.\d{1,6})?$/D',$rate) && (float)$rate>0 ? $rate:null;
    }

    private static function fen(mixed $value, bool $optional=false): ?int
    {
        if ($optional && $value==='') {
            return null;
        }
        if (!is_string($value) || ($amount=gf_monthly_parse_money_fen($value))===false) {
            throw new HttpException(422, '金额必须为非负数，最多两位小数。');
        }
        return $amount;
    }

    public function submit(array $actor,int $book,array $input): array
    {
        $month=self::period($input['period'] ?? null);
        $action=$input['action'] ?? '';
        $ledger=in_array($action,self::LEDGER,true);
        $permission=$ledger?'royalties.ledger.manage':'royalties.manage';
        if (!$this->writable($actor,$book,$permission) || ($ledger && getenv('ADMIN_V2_ROYALTIES_LEDGER_ENABLED')!=='1')) {
            throw new HttpException(403,'该稿费操作未启用或当前账号未获授权。');
        }
        $allowed=match ($action) {
            'save'=>['dy','qd'],'save_qd'=>['qd'],'calculate','reset_dy'=>[],
            'add'=>['record'],'edit'=>['record','idx'],'delete'=>['idx'],
            default=>throw new HttpException(422,'请选择有效操作。'),
        };
        if (array_diff(array_keys($input),['period','action','operationId','confirm','version',...$allowed]) || array_diff($allowed,array_keys($input))) {
            throw new HttpException(422,'请核对稿费变更字段。');
        }
        return $this->operations->run('ROYALTIES',$actor,$input,($ledger?'royalty.legacy.':'royalty.monthly.').$action,'book',(string)$book,(string)$book,
            ['books.read','royalties.read',$permission],function(PDO $pdo,array $current) use ($book,$input,$month,$action,$ledger,$permission) {
                if (!isset($current['_legacy'])) {
                    throw new HttpException(403,'请从旧后台进入。');
                }
                Op::requireInnoDB($pdo,'ay_content','ay_gf_monthly_stat','ay_gf_subscription_event');
                $pdo->beginTransaction();
                $row=$this->snapshot($pdo,$current,$book,$month,$permission);
                Op::compare($row,$input['version'] ?? null);
                if ($ledger) {
                    $change=$this->ledger($pdo,$current,$row,$input);
                } else {
                    $oldTimezone=date_default_timezone_get();
                    try {
                        date_default_timezone_set('Asia/Shanghai');
                        $change=$this->monthly($pdo,$current,$row,$input);
                    } finally {
                        date_default_timezone_set($oldTimezone);
                    }
                }
                $pdo->commit();
                return $change;
            });
    }

    private function monthly(PDO $pdo,array $user,array $row,array $input): array
    {
        $period=$row['period'];
        $id=(int)$row['book']['id'];
        $driver=new MonthlyDriver($pdo);
        $actor='v2:'.$user['id'];
        $stat=$row['stat'];
        $action=$input['action'];
        if (!$stat && $action!=='calculate') {
            throw new HttpException(409,'该月尚未统计。');
        }
        $count=1;
        if ($action==='calculate') {
            $rate=self::coinRate();
            if ($rate===null || (int)$row['book']['uid']<=4) {
                throw new HttpException(409,'请核对站点金币比例和实际作者。');
            }
            // Generate through the unmodified production formula, including tips, votes,
            // author snapshots, manual overrides, channel exclusions and legacy backfill.
            $count=gf_monthly_generate($driver,$period,$rate,$id);
        } elseif ($action==='save') {
            $dy=self::fen($input['dy']);
            $qd=self::fen($input['qd'],true);
            if (!$row['channel'] && $qd!==null) {
                throw new HttpException(409,'当前无渠道授权，历史手填账单只能保留。');
            }
            gf_monthly_save_stat($driver,$id,$period,$dy,$qd,$actor);
        } elseif ($action==='save_qd') {
            if (!$row['channel']) {
                throw new HttpException(409,'当前未开启渠道授权。');
            }
            gf_monthly_save_qd($driver,$id,$period,self::fen($input['qd'],true),$actor);
        } else {
            gf_monthly_reset_dy($driver,$id,$period,$actor);
        }
        $after=gf_monthly_get_stat($driver,$id,$period);
        if (!$after || !$count) {
            throw new HttpException(409,'未生成当前作者的月度记录。');
        }
        $flags=array_flip(['idx','dy_manual','qd_manual','channel_enabled','formula_version']);
        return ['before'=>$stat ? array_intersect_key($stat,$flags) : null,
            'after'=>array_intersect_key($after,$flags)+['period'=>$period,'affected'=>$count]];
    }

    /** Legacy ay_gf can be MyISAM. Use a single conditional statement, never a
     * delete/reinsert pair. All possible business rejections precede the write. */
    private function ledger(PDO $pdo,array $user,array $row,array $input): array
    {
        if (!LegacyIdentity::fullAccess($user['_legacy'])) {
            $roles=Op::query($pdo,'SELECT rcode FROM ay_user_role WHERE ucode=?',[$user['legacyUcode']])->fetchAll(PDO::FETCH_COLUMN);
            if ($roles!==['R103']) {
                throw new HttpException(403,'正式稿费单限旧站单一 R103 或核准总管理员。');
            }
        }
        $action=$input['action'];
        $book=$row['book']['id'];
        $uid=$row['book']['uid'];
        $record=$input['record'] ?? [];
        $values=[];
        if ($action!=='delete') {
            if (!is_array($record) || array_diff(array_keys($record),self::FIELDS)) {
                throw new HttpException(422,'请检查稿费单字段。');
            }
            foreach (self::FIELDS as $field) {
                $v=$record[$field] ?? null;
                if (!is_string($v) || mb_strlen($v)>255 || preg_match('/[<>\x00-\x1f]/u',$v)) {
                    throw new HttpException(422,'正式稿费单包含无效内容。');
                }
                $v=trim($v);
                if (in_array($field,['je','dy','qd','pt'],true)) {
                    $fen=self::fen($v,$field!=='je');
                    $v=$fen===null?'':gf_monthly_fen_text($fen);
                } elseif ($field==='update_time') {
                    $date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,new \DateTimeZone('Asia/Shanghai'));
                    if (!$date || $date->format('Y-m-d H:i:s')!==$v || (int)$v<1000) {
                        throw new HttpException(422,'结算时间无效。');
                    }
                } elseif ($field==='yf' && $v==='') {
                    throw new HttpException(422,'月份不能为空。');
                }
                $values[]=$v;
            }
        }
        $idx=$input['idx'] ?? null;
        if ($action==='add') {
            // Stage the notice first: a non-transactional legacy ledger must remain the final write.
            $notice=AuthorNotice::send($pdo,$user,(int)$uid,'royalty',$input['operationId'],
                '您的 '.$values[0].' 稿费结算单已生成，请前往稿费收入核对明细。',(int)$book,$row['book']['title']);
            $change=Op::query($pdo,'INSERT INTO ay_gf (id,author_uid,yf,mc,je,dy,qd,pt,update_time)
                SELECT id,uid,?,?,?,?,?,?,? FROM ay_content WHERE id=? AND uid=? AND uid>0 LIMIT 1',[...$values,$book,$uid]);
            $idx=(int)$pdo->lastInsertId();
        } else {
            $record=is_int($idx)?(array_column($row['records'],null,'idx')[$idx] ?? null):null;
            if (!$record) {
                throw new HttpException(409,'未找到对应作者的稿费记录。');
            }
            $where=' WHERE idx=? AND id=? AND author_uid=?';
            $args=[$idx,$book,$uid];
            foreach (self::FIELDS as $field) {
                $where.=" AND CAST($field AS BINARY)=CAST(? AS BINARY)";
                $args[]=$record[$field];
            }
            $sql=$action==='delete'?'DELETE FROM ay_gf':'UPDATE ay_gf SET yf=?,mc=?,je=?,dy=?,qd=?,pt=?,update_time=?';
            $change=Op::query($pdo,$sql.$where.' LIMIT 1',[...$values,...$args]);
        }
        if ($change->rowCount()!==1) {
            throw new HttpException(409,'未更新，可能内容相同或已被他人修改。');
        }
        return ['notice'=>$notice ?? null,'before'=>['recordId'=>$idx,'exists'=>$action!=='add'],
            'after'=>['recordId'=>$idx,'exists'=>$action!=='delete']];
    }
}
