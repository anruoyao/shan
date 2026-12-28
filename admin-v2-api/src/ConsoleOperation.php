<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use Closure;
use PDO;
use PDOException;
use Throwable;

/** Cross-database writes: never run business code twice for the same action ID.
 * Only internal routing constants and numeric IDs go to the central ledger. */
final class ConsoleOperation
{
    private const MODULES = ['EDITORIAL', 'CLUB', 'CHANNELS', 'ROYALTIES', 'CONTRACTS', 'SITE', 'CATALOG', 'MEMBERS', 'LEGACY_RBAC'];

    public function __construct(private PDO $db, private Rbac $rbac, private Audit $audit)
    {
    }

    public static function ready(string $module): bool
    {
        if (!in_array($module, self::MODULES, true)) {
            return false;
        }
        $key = 'ADMIN_V2_' . $module;
        $user = (string) getenv($key . '_USER');
        $dsn = (string) getenv($key . '_DSN');
        $reserved = [
            'root', getenv('ADMIN_V2_DB_USER'), getenv('ADMIN_V2_LEGACY_DB_USER'),
            getenv('ADMIN_V2_LEGACY_WRITE_DB_USER'), getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DB_USER'),
        ];
        if ($module === 'LEGACY_RBAC') {
            foreach (array_diff(self::MODULES, ['LEGACY_RBAC']) as $other) {
                $reserved[] = getenv('ADMIN_V2_' . $other . '_USER');
            }
        }
        return getenv($key . '_ENABLED') === '1' && $user !== '' && !in_array($user, $reserved, true)
            && str_starts_with($dsn, 'mysql:') && $dsn === getenv('ADMIN_V2_LEGACY_DSN');
    }

    private static function writer(string $module): PDO
    {
        if (!self::ready($module)) {
            throw new HttpException(503, '此模块未开启写入，或专用连接与数据源不匹配。');
        }
        $key = 'ADMIN_V2_' . $module;
        try {
            $pdo = new PDO(getenv($key . '_DSN'), getenv($key . '_USER'), (string) getenv($key . '_PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3,
            ]);
            $pdo->exec("SET SESSION time_zone='+08:00',innodb_lock_wait_timeout=5");
            return $pdo;
        } catch (PDOException) {
            throw new HttpException(503, '无法连接此业务的写入服务。');
        }
    }

    public static function query(PDO $pdo, string $sql, array $params = []): \PDOStatement
    {
        $q = $pdo->prepare($sql);
        $q->execute($params);
        return $q;
    }

    public function requireMedia(string $path): void
    {
        if (!MediaDesk::confirmed($this->db,$path)) throw new HttpException(422, '请使用已发布的图片素材。');
    }

    public static function requireInnoDB(PDO $pdo, string ...$tables): void
    {
        $names = implode(',', array_fill(0, count($tables), '?'));
        $count = self::query($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND engine='InnoDB' AND table_name IN ($names)", $tables)->fetchColumn();
        if ((int) $count !== count($tables)) {
            throw new HttpException(503, '当前表结构不支持安全事务，未执行写入。');
        }
    }

    public static function version(array $row): string
    {
        return hash('sha256', serialize($row));
    }

    public static function compare(array $row, mixed $version): void
    {
        if (!is_string($version) || !hash_equals(self::version($row), $version)) {
            throw new HttpException(409, '对象已发生变化，请重新打开核对内容。');
        }
    }

    public function status(array $actor, string $id): array
    {
        $row = self::query($this->db, 'SELECT operation_id AS operationId,action,state,object_type AS objectType,
            object_id AS objectId,created_at AS createdAt,completed_at AS completedAt FROM ay_v2_operations
            WHERE operation_id=? AND actor=?', [$id,$actor['id']])->fetch();
        if (!$row) {
            throw new HttpException(404, '尚未找到当前账号的此操作，请稍后复核。');
        }
        if ($row['state'] === 'pending') {
            $check = self::query($this->db,'SELECT conclusion FROM ay_v2_operation_checks WHERE operation_id=?',[$id])->fetchColumn();
            if ($check) {
                $row['message'] = '人工复核：'.['applied'=>'业务已生效','absent'=>'未落地','repaired'=>'已另行修正'][$check].'。原自动回执缺失。';
                $row['state'] = $check === 'applied' ? 'success' : 'failed';
            }
        }
        return $row;
    }

    /** $write runs with a fresh permission snapshot. It must commit its own domain
     * transaction and return ONLY a non-sensitive allowlist for before/after. A
     * business rejection must be thrown before any irreversible side effect. */
    public function run(string $module, array $actor, array $input, string $action, string $type, string $id,
        string $bookId, array $permissions, Closure $write): array
    {
        $op = $input['operationId'] ?? '';
        if (!is_string($op) || !preg_match('/^[0-9a-f]{32}$/D', $op) || ($input['confirm'] ?? null) !== true) {
            throw new HttpException(422, '须确认操作并提供有效操作编号。');
        }
        foreach ($permissions as $permission) {
            $this->rbac->requirePermission($actor, $permission);
        }
        // Cache invalidation has no legacy SQL side effect and must not require a write account.
        $cache = $module==='CACHE' && $action==='system.cache.refresh' && $permissions===['system.read','system.cache'];
        $writer = $cache ? null : self::writer($module);
        $event = ['actor_type'=>'admin', 'actor_id'=>(string) $actor['id'], 'actor_label'=>$actor['display_name'],
            'actor_roles'=>array_column($this->rbac->rolesFor((int) $actor['id']), 'code'), 'object_type'=>$type,
            'object_id'=>$id, 'book_id'=>$bookId, 'detail'=>['operationId'=>$op]];
        if ($action === 'author.message.sent') $event['author_id'] = $id;
        $this->db->beginTransaction();
        try {
            self::query($this->db, 'INSERT INTO ay_v2_operations(operation_id,actor,action,object_type,object_id,book_id,created_at)
                VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6))', [$op,$actor['id'],$action,$type,$id,$bookId]);
            $this->audit->append($event + ['action'=>$action.'.intent','result'=>'pending','description'=>'操作已登记，待核实提交结果。']);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new HttpException(409, '该操作已登记，请按原操作编号复核，不要重复提交。');
            }
            throw $e;
        }

        $outcome = ['operationId'=>$op, 'state'=>'pending'];
        $rejected = null;
        try {
            $this->db->beginTransaction();
            try {
                $current = $this->rbac->lockActiveWriteActor($actor, ...$permissions);
                $event['actor_roles'] = $current['roles'];
                $change = $write($writer, $current);
                if ($writer?->inTransaction()) {
                    throw new \LogicException('Missing business commit.');
                }
                $event['before'] = $change['before'] ?? null;
                $event['after'] = $change['after'] ?? null;
                // A generated ID is only known after a successful business INSERT. Never rewrite the audit intent.
                if (isset($change['created'])) {
                    if ($id!=='0' || !is_int($change['created']) || $change['created']<=0) {
                        throw new \LogicException('Invalid generated ID');
                    }
                    $event['object_id']=$outcome['objectId']=(string)$change['created'];
                    if ($type==='book') $event['book_id']=$event['object_id'];
                    self::query($this->db,"UPDATE ay_v2_operations SET object_id=?,book_id=? WHERE operation_id=? AND state='pending'",
                        [$event['object_id'],$event['book_id'],$op]);
                }
            } catch (HttpException $e) {
                if ($writer?->inTransaction()) {
                    $writer->rollBack();
                }
                $rejected = $e;
            }
            $state = $rejected ? 'failed' : 'success';
            self::query($this->db, 'UPDATE ay_v2_operations SET state=?,completed_at=UTC_TIMESTAMP(6) WHERE operation_id=?', [$state,$op]);
            // A manual send is itself the operation. Automatic deliveries accompany the business event.
            $delivery = !$rejected && isset($change['notice']) ? $change['notice']->adminEvent($current, $op) : null;
            if ($delivery && $delivery['action'] === $action) $event = $delivery + $event;
            $this->audit->append($event + ['action'=>$action,'result'=>$state,
                'description'=>$rejected ? '拒绝执行，状态码 ' . $rejected->status : '管理操作已提交。']);
            if ($delivery && $delivery['action'] !== $action) $this->audit->append($delivery);
            $this->db->commit();
            $outcome['state'] = $state;
        } catch (Throwable $e) {
            foreach ([$writer, $this->db] as $conn) {
                try {
                    if ($conn?->inTransaction()) {
                        $conn->rollBack();
                    }
                } catch (Throwable) {
                    // Keep the durable intent pending even if the connection is lost.
                }
            }
            error_log('admin-v2 pending ' . $op . ' ' . get_class($e) . ' ' . $e->getCode());
            return $outcome;
        }
        if ($rejected) {
            throw $rejected;
        }
        return $outcome;
    }
}
