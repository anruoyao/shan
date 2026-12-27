<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** Single-statement legacy writes with a durable, separately committed audit intent. */
final class AuthorStatus
{
    private const AUTHOR_WRITE = 'authors.status.manage';
    private const INTEGERS = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const CHARACTERS = ['char', 'varchar'];
    private bool $schemaChecked = false;
    private bool $textCode = false;
    private bool $textStatus = false;

    public function __construct(private PDO $db, private Rbac $rbac, private Audit $audit, private ?PDO $writer = null)
    {
    }

    public function configured(): bool
    {
        return $this->writer !== null || Database::legacyWriterConfigured();
    }

    public function change(array $actor, string $ucode, array $input): array
    {
        self::validateCode($ucode);
        $operationId = $input['operationId'] ?? null;
        $member = $input['memberId'] ?? null;
        $expected = $input['expectedStatus'] ?? null;
        $target = $input['status'] ?? null;
        if (!is_string($operationId) || !preg_match('/\A[a-f0-9]{32}\z/D', $operationId)
            || !is_string($member) || !self::positiveInt($member)
            || !is_int($expected) || !is_int($target) || !in_array($expected, [0, 1], true)
            || !in_array($target, [0, 1], true) || $expected === $target) {
            throw new HttpException(422, '请提供操作编号、账号记录编号、当前状态和不同的目标状态，状态仅接受整数 0 或 1。');
        }

        return $this->withAuthorLock($ucode, function () use ($actor, $ucode, $member, $operationId, $expected, $target): array {
            [$operation, $fresh] = $this->transaction(function () use ($actor, $ucode, $member, $operationId, $expected, $target): array {
                $current = $this->authorizedActor($actor, $ucode);
                $operation = $this->operation($operationId, true);
                if ($operation !== null) {
                    $this->checkOwner($operation, $current);
                    if ($operation['author_ucode'] !== $ucode || (string) $operation['legacy_member_id'] !== $member
                        || (int) $operation['expected_status'] !== $expected
                        || (int) $operation['target_status'] !== $target) {
                        throw new HttpException(409, '操作编号已用于其他请求，请使用原请求核对结果。');
                    }
                    return [$operation, false];
                }
                return [$this->recordIntent($current, $ucode, $member, $operationId, $expected, $target), true];
            });
            return self::terminal($operation) ? self::result($operation) : $this->applyOrObserve($actor, $operation, $fresh);
        });
    }

    public function inspect(array $actor, string $ucode, string $operationId): array
    {
        self::validateCode($ucode);
        return self::result($this->readExisting($actor, $ucode, $operationId));
    }

    /** A reconciliation request can never create an intent or update the legacy account. */
    public function reconcile(array $actor, string $ucode, string $operationId): array
    {
        self::validateCode($ucode);
        return $this->withAuthorLock($ucode, function () use ($actor, $ucode, $operationId): array {
            $operation = $this->readExisting($actor, $ucode, $operationId);
            return self::terminal($operation) ? self::result($operation) : $this->applyOrObserve($actor, $operation, false);
        });
    }

    private function recordIntent(array $actor, string $ucode, string $member, string $operationId, int $expected, int $target): array
    {
        $row = $this->author($ucode);
        if ($row === null) {
            throw new HttpException(404, '作者不存在或无权管理。');
        }
        if ((string) $row['id'] !== $member || self::binaryStatus($row) !== $expected) {
            throw new HttpException(409, '作者账号记录或状态已变化，请刷新列表后核对。');
        }
        $insert = $this->db->prepare(
            "INSERT INTO ay_v2_author_status_operations
             (operation_id, actor_id, author_ucode, legacy_member_id, expected_status, target_status, state, created_at, updated_at)
             VALUES (:operation, :actor, :ucode, :member, :expected, :target, 'pending', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        try {
            $insert->execute(['operation' => $operationId, 'actor' => $actor['id'], 'ucode' => $ucode,
                'member' => $member, 'expected' => $expected, 'target' => $target]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new HttpException(409, '操作编号已用于其他请求，请使用原请求核对结果。');
            }
            throw $error;
        }
        $operation = $this->operation($operationId, true);
        $eventId = $this->auditEvent($actor, $operation, 'author.status_change.requested', 'success',
            '已登记作者会员账号的状态变更请求。', null);
        $statement = $this->db->prepare('UPDATE ay_v2_author_status_operations SET intent_event_id=:event WHERE operation_id=:operation');
        $statement->execute(['event' => $eventId, 'operation' => $operationId]);
        return $operation;
    }

    private function readExisting(array $actor, string $ucode, string $operationId): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $operationId)) {
            throw new HttpException(404, '操作记录不存在或无权查看。');
        }
        return $this->transaction(function () use ($actor, $ucode, $operationId): array {
            $current = $this->authorizedActor($actor, $ucode);
            $operation = $this->operation($operationId);
            if ($operation === null || $operation['author_ucode'] !== $ucode) {
                throw new HttpException(404, '操作记录不存在或无权查看。');
            }
            $this->checkOwner($operation, $current);
            return $operation;
        });
    }

    private function applyOrObserve(array $actor, array $operation, bool $fresh): array
    {
        try {
            return $this->transaction(function () use ($actor, $operation, $fresh): array {
                $ucode = $operation['author_ucode'];
                $current = $this->authorizedActor($actor, $ucode);
                $operation = $this->operation($operation['operation_id'], true);
                $this->checkOwner($operation, $current);
                if (self::terminal($operation)) {
                    return self::result($operation);
                }
                if ($operation['intent_event_id'] === null) {
                    throw new HttpException(503, '该操作缺少审计登记，无法执行或复核。');
                }
                $member = (int) $operation['legacy_member_id'];
                $target = (int) $operation['target_status'];
                if ($fresh) {
                    try {
                        $changed = $this->compareAndSet($ucode, $member, (int) $operation['expected_status'], $target, $current);
                    } catch (PDOException $error) {
                        error_log('admin-v2 legacy author status result uncertain ' . (string) $error->getCode());
                        return $this->complete($current, $operation, 'uncertain', null);
                    }
                    $observed = self::binaryStatus($this->author($ucode, $member));
                    $state = !$changed ? 'conflict' : ($observed === $target ? 'applied' : 'uncertain');
                    return $this->complete($current, $operation, $state, $observed);
                }
                // A previous process may have committed the legacy CAS. A retry only observes.
                $observed = self::binaryStatus($this->author($ucode, $member));
                $state = $observed === $target ? 'reconciled' : 'uncertain';
                return $operation['state'] === $state && self::observedStatus($operation) === $observed
                    ? self::result($operation)
                    : $this->complete($current, $operation, $state, $observed);
            });
        } catch (HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            error_log('admin-v2 author status outcome pending ' . get_class($error));
            // The durable intent remains available even if the outcome transaction failed.
            $operation['state'] = 'pending';
            $operation['observed_status'] = null;
            return self::result($operation);
        }
    }

    private function complete(array $actor, array $operation, string $state, ?int $observed): array
    {
        $messages = [
            'applied' => ['author.status_changed', 'success', '修改了作者会员账号的启用状态。'],
            'conflict' => ['author.status_change.conflicted', 'failed', '作者账号状态发生并发变化，此请求未完成状态写入。'],
            'uncertain' => ['author.status_change.uncertain', 'unknown', '作者账号状态写入结果待核实，已保留操作记录。'],
            'reconciled' => ['author.status_change.reconciled', 'success', '复核到作者账号已达目标状态，原始写入归属仍未知。'],
        ];
        [$action, $result, $description] = $messages[$state];
        $eventId = $this->auditEvent($actor, $operation, $action, $result, $description, $observed);
        $statement = $this->db->prepare(
            'UPDATE ay_v2_author_status_operations SET state=:state, observed_status=:observed,
             outcome_event_id=:event, updated_at=UTC_TIMESTAMP(6) WHERE operation_id=:operation'
        );
        $statement->execute(['state' => $state, 'observed' => $observed, 'event' => $eventId, 'operation' => $operation['operation_id']]);
        return self::result($this->operation($operation['operation_id']));
    }

    private function auditEvent(array $actor, array $operation, string $action, string $result, string $description, ?int $observed): int
    {
        return $this->audit->append([
            'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
            'actor_roles' => $actor['roles'], 'action' => $action, 'source' => 'admin_v2', 'result' => $result,
            'object_type' => 'author', 'object_id' => $operation['author_ucode'], 'object_label' => '作者#' . $operation['author_ucode'],
            'author_id' => $operation['author_ucode'], 'description' => $description,
            'before' => $action === 'author.status_changed' ? ['status' => (int) $operation['expected_status']] : null,
            'after' => $observed === null ? null : ['status' => $observed],
            'detail' => ['operation_id' => $operation['operation_id'], 'requested_by' => (string) $operation['actor_id'],
                'legacy_member_id' => (string) $operation['legacy_member_id'],
                'expected_status' => (int) $operation['expected_status'], 'target_status' => (int) $operation['target_status']],
        ]);
    }

    private function authorizedActor(array $actor, string $ucode): array
    {
        $current = $this->rbac->lockActiveWriteActor($actor, 'authors.read', self::AUTHOR_WRITE);
        $readScope = $this->rbac->resourceValues($current, 'authors');
        $manageScope = $this->rbac->resourceValues($current, 'authors', self::AUTHOR_WRITE);
        $allowed = match (true) {
            $readScope === null => $manageScope,
            $manageScope === null => $readScope,
            default => array_values(array_intersect($readScope, $manageScope)),
        };
        if ($allowed !== null && !in_array($ucode, array_map('strval', $allowed), true)) {
            throw new HttpException(404, '作者不存在或无权管理。');
        }
        if (BookAccess::constrainAuthor($current)) {
            $books = Database::connectLegacy();
            $check = $books?->prepare('SELECT 1 FROM ay_content b WHERE b.mcode=18 AND b.uid=? AND ' . BookAccess::editor($current, 'b.', true) . ' LIMIT 1');
            $check?->execute([$ucode]);
            if (!$check?->fetchColumn()) {
                throw new HttpException(404, '作者不存在或无权管理。');
            }
        }
        return $current;
    }

    private function checkOwner(array $operation, array $actor): void
    {
        if ((int) $operation['actor_id'] !== (int) $actor['id'] && !in_array('super_admin', $actor['roles'], true)) {
            throw new HttpException(404, '操作记录不存在或无权查看。');
        }
    }

    private function operation(string $operationId, bool $lock = false): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM ay_v2_author_status_operations WHERE operation_id=:id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['id' => $operationId]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    private function author(string $ucode, ?int $memberId = null): ?array
    {
        $statement = $this->connection()->prepare('SELECT id, ucode, status FROM ay_member WHERE ucode=:ucode AND sign<>0'
            . ($memberId === null ? '' : ' AND id=:member_id') . ' LIMIT 1');
        $this->bindCode($statement, $ucode);
        if ($memberId !== null) {
            $statement->bindValue(':member_id', $memberId, PDO::PARAM_INT);
        }
        $statement->execute();
        $row = $statement->fetch();
        return is_array($row) && (string) $row['ucode'] === $ucode ? $row : null;
    }

    private function compareAndSet(string $ucode, int $memberId, int $expected, int $target, array $actor): bool
    {
        $writer = $this->connection();
        $codeField = $this->textCode ? 'CAST(ucode AS BINARY)' : 'ucode';
        $statusField = $this->textStatus ? 'CAST(status AS BINARY)' : 'status';
        $scope = BookAccess::constrainAuthor($actor)
            ? ' AND EXISTS(SELECT 1 FROM ay_content b WHERE b.mcode=18 AND b.uid=ay_member.ucode AND '.BookAccess::editor($actor,'b.',true).')'
            : '';
        $statement = $writer->prepare(
            "UPDATE ay_member SET status=:target WHERE id=:member_id AND $codeField=:ucode AND sign<>0 AND $statusField=:expected$scope LIMIT 1"
        );
        $statement->bindValue(':member_id', $memberId, PDO::PARAM_INT);
        $statement->bindValue(':target', $target, PDO::PARAM_INT);
        $statement->bindValue(':expected', $this->textStatus ? (string) $expected : $expected, $this->textStatus ? PDO::PARAM_STR : PDO::PARAM_INT);
        $this->bindCode($statement, $ucode);
        $statement->execute();
        return $statement->rowCount() === 1;
    }

    private function bindCode(PDOStatement $statement, string $ucode): void
    {
        $statement->bindValue(':ucode', $this->textCode ? $ucode : (int) $ucode, $this->textCode ? PDO::PARAM_STR : PDO::PARAM_INT);
    }

    private function connection(): PDO
    {
        $this->writer ??= Database::connectLegacyWriter();
        if (!$this->schemaChecked) {
            if ($this->writer->inTransaction() || !$this->writer->getAttribute(PDO::ATTR_AUTOCOMMIT)) {
                throw new HttpException(503, '作者状态连接需要独立的自动提交会话。');
            }
            $this->writer->exec('SET SESSION innodb_lock_wait_timeout=3, lock_wait_timeout=3');
            $engine = $this->writer->query(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_member' AND TABLE_TYPE='BASE TABLE'"
            )->fetchColumn();
            $columns = $this->writer->query(
                "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_member'"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $keys = $this->writer->query(
                "SELECT MAX(COLUMN_NAME) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_member' AND NON_UNIQUE=0
                 GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND SUM(SUB_PART IS NULL)=1"
            )->fetchAll(PDO::FETCH_COLUMN);
            $types = array_merge(self::INTEGERS, self::CHARACTERS);
            if ($engine !== 'InnoDB' || array_diff(['id', 'ucode'], $keys)
                || !in_array($columns['id'] ?? '', self::INTEGERS, true)
                || !in_array($columns['ucode'] ?? '', $types, true) || !in_array($columns['status'] ?? '', $types, true)
                || !in_array($columns['sign'] ?? '', $types, true)) {
                throw new HttpException(503, '作者写入仅支持 InnoDB；作者表字段或编号唯一索引也必须符合要求。');
            }
            $this->textCode = in_array($columns['ucode'], self::CHARACTERS, true);
            $this->textStatus = in_array($columns['status'], self::CHARACTERS, true);
            $this->schemaChecked = true;
        }
        return $this->writer;
    }

    private function withAuthorLock(string $ucode, Closure $handler): array
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('作者状态服务需要独立事务。');
        }
        $database = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $name = 'shan-author-' . substr(hash('sha256', $database . "\0" . $ucode), 0, 48);
        $statement = $this->db->prepare('SELECT GET_LOCK(:name, 1)');
        $statement->execute(['name' => $name]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new HttpException(423, '该作者正在处理另一项状态操作，请稍后重试。');
        }
        try {
            return $handler();
        } finally {
            try {
                $release = $this->db->prepare('SELECT RELEASE_LOCK(:name)');
                $release->execute(['name' => $name]);
            } catch (Throwable $error) {
                error_log('admin-v2 author lock release failed ' . get_class($error));
            }
        }
    }

    private function transaction(Closure $handler): array
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('作者状态服务需要独立事务。');
        }
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if (!$this->db->beginTransaction()) {
            throw new \RuntimeException('无法开启作者状态事务。');
        }
        try {
            $result = $handler();
            if (!$this->db->commit()) {
                throw new \RuntimeException('无法确认作者状态事务已提交。');
            }
            return $result;
        } finally {
            $this->rollback();
        }
    }

    private function rollback(): void
    {
        try {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        } catch (Throwable $error) {
            error_log('admin-v2 author status rollback failed ' . get_class($error));
        }
    }

    private static function validateCode(string $ucode): void
    {
        if (!self::positiveInt($ucode)) {
            throw new HttpException(404, '作者不存在或无权管理。');
        }
    }

    private static function positiveInt(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,18}\z/D', $value) === 1 && (string) (int) $value === $value;
    }

    private static function terminal(array $operation): bool
    {
        return in_array($operation['state'], ['applied', 'conflict', 'reconciled'], true);
    }

    private static function binaryStatus(?array $row): ?int
    {
        return $row !== null && in_array((string) $row['status'], ['0', '1'], true) ? (int) $row['status'] : null;
    }

    private static function observedStatus(array $operation): ?int
    {
        return $operation['observed_status'] === null ? null : (int) $operation['observed_status'];
    }

    private static function result(array $operation): array
    {
        $messages = [
            'pending' => '操作结果尚未确认，请保留操作编号并复核。',
            'applied' => '作者会员账号状态已更新。',
            'conflict' => '作者账号状态已变化，此请求未完成写入，请刷新后核对。',
            'uncertain' => '原始写入结果待核实，复核仅查询当前状态。',
            'reconciled' => '当前账号已达目标状态，原始写入归属仍未知。',
        ];
        return [
            'operationId' => $operation['operation_id'], 'authorUcode' => $operation['author_ucode'],
            'memberId' => (string) $operation['legacy_member_id'],
            'expectedStatus' => (int) $operation['expected_status'], 'status' => (int) $operation['target_status'],
            'state' => $operation['state'], 'observedStatus' => self::observedStatus($operation),
            'message' => $messages[$operation['state']],
            'updatedAt' => (new DateTimeImmutable($operation['updated_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
