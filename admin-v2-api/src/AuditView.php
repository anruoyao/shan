<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** The dashboard, list and total must use the same event boundary. */
final class AuditView
{
    public readonly bool $super;
    public readonly bool $site;
    public readonly bool $fields;
    private int $actor;

    public function __construct(private Rbac $rbac, private ?PDO $legacy, private array $user)
    {
        $this->actor = (int) $user['id'];
        $this->super = $rbac->isSuperAdmin($this->actor);
        $this->site = $this->super || $rbac->allows($this->actor, 'audit.site.read');
        $this->fields = $this->super || $rbac->allows($this->actor, 'audit.fields.read');
    }

    public function where(array &$params, string $book = ''): string
    {
        if ($this->super) return 'channel_class IN (0,1,2)';
        if ($this->site) return 'channel_class=0';
        $params['me'] = (string) $this->actor;
        // Even if the same numeric ID occurs in the legacy DB or as a reader,
        // that identity must never be confused with this V2 administrator.
        $own = "(source='admin_v2' AND actor_type='admin' AND actor_id=:me)";
        $scope = [$own];
        if ($this->legacy && $this->rbac->allows($this->actor,'audit.books.read') && $this->rbac->allows($this->actor,'books.read')) {
            $types = ['book'=>[]];
            if ($this->rbac->allows($this->actor,'chapters.read')) $types['chapter'] = ['chapters.read'];
            foreach ($types as $type=>$extra) {
                $args = [];
                $where = BookAccess::where($this->rbac,$this->user,$args,'audit.books.read',...$extra);
                if (ctype_digit($book)) {
                    $where .= ' AND b.id=?';
                    $args[] = $book;
                }
                $ids = ConsoleOperation::query($this->legacy,"SELECT b.id FROM ay_content b WHERE $where LIMIT 2001",$args)
                    ->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) continue;
                if (count($ids)>2000) {
                    throw new HttpException(422,'审计对象过多，请按作品编号查询。');
                }
                $holders = [];
                foreach ($ids as $index=>$id) {
                    $key = 'permitted_'.$type.$index;
                    $holders[] = ':'.$key;
                    $params[$key] = (string) $id;
                }
                $scope[] = "(object_type='$type' AND book_id IN (" . implode(',',$holders) . '))';
            }
        }
        return 'channel_class=0 AND ('.implode(' OR ',$scope).')';
    }

    public function columns(): string
    {
        $columns = 'id,event_id,occurred_at,actor_type,actor_id,actor_roles,action,object_type,object_id,author_id,book_id,source,result,request_id';
        if ($this->super) {
            return $columns.',actor_label,author_label,book_label,object_label,description,before_json,after_json,detail_json,ip_address';
        }
        // Do not expose legacy free text, personal identifiers in labels or network data.
        return $columns . ($this->fields ? ',before_json,after_json,detail_json' : '');
    }

    public function project(array $record): array
    {
        $record['actor_roles'] = json_decode($record['actor_roles'],true) ?: [];
        if (!$this->super) {
            $record['actor_label'] = $record['actor_type'].' #'.$record['actor_id'];
            $record['object_label'] = $record['object_type'].' #'.$record['object_id'];
            $record['book_label'] = $record['book_id'] ? '作品 #'.$record['book_id'] : '';
        }
        if ($this->fields) {
            foreach (['before_json','after_json','detail_json'] as $key) {
                $values = json_decode((string)$record[$key], true);
                $record[$key] = is_array($values) ? $values : [];
                if ($this->super) continue;
                $safe = [];
                foreach (['status','active','version','is_pinned','is_featured','sorting','observedStatus','expectedStatus'] as $name) {
                    if (isset($record[$key][$name]) && is_scalar($record[$key][$name])
                        && preg_match('/^[0-9]{1,10}$/D',(string)$record[$key][$name])) $safe[$name]=$record[$key][$name];
                }
                $operation = $record[$key]['operationId'] ?? $record[$key]['operation_id'] ?? null;
                if (is_string($operation) && preg_match('/^[a-f0-9]{32}$/D',$operation)) $safe['operationId']=$operation;
                $record[$key] = $safe;
            }
        }
        return $record;
    }
}
