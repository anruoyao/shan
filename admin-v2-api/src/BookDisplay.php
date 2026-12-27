<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/** The three display flags use the legacy batch setter's single-column behavior. */
final class BookDisplay
{
    public const PERMISSION = 'books.display.manage';
    private const FLAGS = [
        'pinned' => ['istop', 'book.top_changed', '置顶'],
        'recommended' => ['isrecommend', 'book.recommendation_changed', '推荐'],
        'headline' => ['isheadline', 'book.headline_changed', '头条'],
    ];
    private const INTEGER = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const NOT_FOUND = '作品不存在或无权管理。';
    private const OP_NOT_FOUND = '操作记录不存在或无权查看。';
    private const UNAVAILABLE = '作品展示写入需要 InnoDB、可用的作品编号唯一键及兼容字段。';
    private array $columns = [];
    private string $editorFilter = '1=1';

    public function __construct(private PDO $db, private Rbac $rbac, private Audit $audit, private ?PDO $writer = null)
    {
    }

    public function configured(): bool
    {
        return $this->writer !== null || Database::bookDisplayWriterConfigured();
    }

    public function settings(array $actor, string $bookId): array
    {
        self::validateBookId($bookId);
        return $this->transaction(function () use ($actor, $bookId): array {
            $current = $this->authorized($actor);
            $row = $this->book($bookId);
            if ($row === null || !$this->inScope($current, $bookId, $row['ownerId'])) {
                throw new HttpException(404, self::NOT_FOUND);
            }
            return $row;
        });
    }

    public function change(array $actor, string $bookId, array $input): array
    {
        self::validateBookId($bookId);
        $id = $input['operationId'] ?? null;
        $owner = $input['ownerId'] ?? null;
        $flag = $input['flag'] ?? null;
        $expected = $input['expected'] ?? null;
        $target = $input['value'] ?? null;
        if (array_diff(array_keys($input), ['operationId', 'ownerId', 'flag', 'expected', 'value'])
            || !is_string($id) || !self::operationId($id) || !is_string($owner) || !self::number($owner, true)
            || !is_string($flag) || !isset(self::FLAGS[$flag]) || !in_array($expected, [0, 1], true)
            || !in_array($target, [0, 1], true) || $expected === $target) {
            throw new HttpException(422, '请提供操作编号、原作者编号和有效的展示设置；原值与目标值必须是不同的整数 0 或 1。');
        }

        return $this->withBookLock($bookId, function () use ($actor, $bookId, $id, $owner, $flag, $expected, $target): array {
            [$operation, $fresh] = $this->transaction(function () use ($actor, $bookId, $id, $owner, $flag, $expected, $target): array {
                $current = $this->authorized($actor);
                $operation = $this->operation($id, lock: true);
                if ($operation !== null) {
                    $this->authorizeOperation($current, $bookId, $operation);
                    if ((string) $operation['owner_id'] !== $owner || $operation['display_flag'] !== $flag
                        || (int) $operation['expected_value'] !== $expected || (int) $operation['target_value'] !== $target) {
                        throw new HttpException(409, '操作编号已用于其他请求，请复核原操作。');
                    }
                    return [$operation, false];
                }

                $row = $this->book($bookId);
                if ($row === null || !$this->inScope($current, $bookId, $row['ownerId'])) {
                    throw new HttpException(404, self::NOT_FOUND);
                }
                if ($row['ownerId'] !== $owner || $row['flags'][$flag] !== $expected) {
                    throw new HttpException(409, '作品归属或展示标记已变化，请刷新后再试。');
                }
                return [$this->recordIntent($current, $id, $bookId, $owner, $flag, $expected, $target), true];
            });

            return self::terminal($operation) ? self::dto($operation) : $this->finish($actor, $operation, $fresh);
        });
    }

    public function inspect(array $actor, string $bookId, string $operationId): array
    {
        return self::dto($this->readExisting($actor, $bookId, $operationId));
    }

    public function reconcile(array $actor, string $bookId, string $operationId): array
    {
        self::validateBookId($bookId);
        return $this->withBookLock($bookId, function () use ($actor, $bookId, $operationId): array {
            $operation = $this->readExisting($actor, $bookId, $operationId);
            return self::terminal($operation) ? self::dto($operation) : $this->finish($actor, $operation, false);
        });
    }

    private function recordIntent(array $actor, string $id, string $book, string $owner, string $flag, int $expected, int $target): array
    {
        $statement = $this->db->prepare(
            "INSERT INTO ay_v2_book_display_operations
             (operation_id, actor_id, book_id, owner_id, display_flag, expected_value, target_value, state, created_at, updated_at)
             VALUES (:operation_id, :actor_id, :book_id, :owner_id, :display_flag, :expected_value, :target_value, 'pending', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        try {
            $statement->execute(['operation_id' => $id, 'actor_id' => $actor['id'], 'book_id' => $book, 'owner_id' => $owner,
                'display_flag' => $flag, 'expected_value' => $expected, 'target_value' => $target]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new HttpException(409, '操作编号已用于其他请求，请复核原操作。');
            }
            throw $error;
        }
        $operation = $this->operation($id, lock: true);
        $event = $this->append($actor, $operation, 'requested', null);
        $update = $this->db->prepare('UPDATE ay_v2_book_display_operations SET intent_event_id=:event WHERE operation_id=:id');
        $update->execute(['event' => $event, 'id' => $id]);
        return $operation;
    }

    /** A replay can inspect the durable intent, never issue the legacy UPDATE again. */
    private function finish(array $actor, array $operation, bool $fresh): array
    {
        try {
            return $this->transaction(function () use ($actor, $operation, $fresh): array {
                $current = $this->authorized($actor);
                $book = (string) $operation['book_id'];
                $operation = $this->operation($operation['operation_id'], lock: true);
                $this->authorizeOperation($current, $book, $operation);
                if (self::terminal($operation)) {
                    return self::dto($operation);
                }
                if ($operation['intent_event_id'] === null) {
                    throw new HttpException(503, '该操作缺少审计登记，无法执行或复核。');
                }
                $owner = (string) $operation['owner_id'];
                $flag = $operation['display_flag'];
                $target = (int) $operation['target_value'];
                $changed = null;
                if ($fresh) {
                    try {
                        [$changed, $notice] = $this->write($current, $operation);
                    } catch (PDOException $error) {
                        error_log('admin-v2 book display write unconfirmed ' . (string) $error->getCode());
                        return $this->persistOutcome($current, $operation, 'uncertain', null);
                    }
                    // Reconciliation observes a flag, not a new delivery. Only the original commit has a receipt.
                    if ($notice) $this->audit->append($notice->adminEvent($current, $operation['operation_id']));
                }
                // Observe a flag only while the book still belongs to the owner recorded at intent time.
                $observed = $this->book($book, $owner)['flags'][$flag] ?? null;
                $state = match ($changed) {
                    true => $observed === $target ? 'applied' : 'uncertain',
                    false => 'conflict',
                    null => $observed === $target ? 'reconciled' : 'uncertain',
                };
                if ($operation['state'] === $state && self::binary($operation['observed_value']) === $observed) {
                    return self::dto($operation);
                }
                return $this->persistOutcome($current, $operation, $state, $observed);
            });
        } catch (HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            error_log('admin-v2 book display outcome pending ' . get_class($error));
            return self::dto($operation);
        }
    }

    private function persistOutcome(array $actor, array $operation, string $state, ?int $observed): array
    {
        $event = $this->append($actor, $operation, $state, $observed);
        $statement = $this->db->prepare(
            'UPDATE ay_v2_book_display_operations SET state=:state, observed_value=:observed,
             outcome_event_id=:event, updated_at=UTC_TIMESTAMP(6) WHERE operation_id=:id'
        );
        $statement->execute(['state' => $state, 'observed' => $observed, 'event' => $event, 'id' => $operation['operation_id']]);
        return self::dto($this->operation($operation['operation_id']));
    }

    private function append(array $actor, array $operation, string $state, ?int $observed): int
    {
        $id = (string) $operation['book_id'];
        $owner = (string) $operation['owner_id'];
        $flag = $operation['display_flag'];
        [$action, $result, $description] = match ($state) {
            'requested' => ['book.display_change.requested', 'success', '已登记作品展示设置变更请求。'],
            'applied' => [self::FLAGS[$flag][1], 'success', '修改了作品的站内展示标记。'],
            'conflict' => ['book.display_change.conflicted', 'failed', '原作品或标记发生变化，此请求未写入。'],
            'uncertain' => ['book.display_change.uncertain', 'unknown', '展示标记写入结果待核实。'],
            'reconciled' => ['book.display_change.reconciled', 'success', '复核到标记已达目标，原始写入归属仍未知。'],
        };
        return $this->audit->append([
            'actor_type' => 'admin', 'actor_id' => (string) $actor['id'], 'actor_label' => $actor['display_name'],
            'actor_roles' => $actor['roles'], 'action' => $action, 'source' => 'admin_v2', 'result' => $result,
            'object_type' => 'book', 'object_id' => $id, 'object_label' => '作品#' . $id, 'book_id' => $id,
            'author_id' => $owner !== '0' ? $owner : '', 'description' => $description,
            'before' => $state === 'applied' ? [$flag => (int) $operation['expected_value']] : null,
            'after' => $observed !== null ? [$flag => $observed] : null,
            'detail' => ['operation_id' => $operation['operation_id'], 'requested_by' => (string) $operation['actor_id'],
                'flag' => $flag, 'expected' => (int) $operation['expected_value'], 'target' => (int) $operation['target_value']],
        ]);
    }

    private function readExisting(array $actor, string $book, string $id): array
    {
        self::validateBookId($book);
        if (!self::operationId($id)) {
            throw new HttpException(404, self::OP_NOT_FOUND);
        }
        return $this->transaction(function () use ($actor, $book, $id): array {
            $current = $this->authorized($actor);
            $operation = $this->operation($id);
            $this->authorizeOperation($current, $book, $operation);
            return $operation;
        });
    }

    private function authorized(array $actor): array
    {
        $current = $this->rbac->lockActiveWriteActor($actor, 'books.read', self::PERMISSION);
        $this->editorFilter = isset($current['_legacy']) ? BookAccess::editor($current, '', true) : '1=1';
        return $current;
    }

    private function inScope(array $actor, string $book, string $owner): bool
    {
        foreach (['books.read', self::PERMISSION] as $permission) {
            $scope = $this->rbac->resourceScope($actor, 'books', $permission);
            if ($scope !== null && !in_array($book, $scope['ids'], true) && !in_array($owner, $scope['bookOwners'], true)) {
                return false;
            }
        }
        return true;
    }

    private function authorizeOperation(array $actor, string $book, ?array $operation): void
    {
        // Historical details remain readable by the requester (or super admin) only, under current grants.
        if ($operation === null || (string) $operation['book_id'] !== $book
            || ((int) $operation['actor_id'] !== (int) $actor['id'] && !in_array('super_admin', $actor['roles'], true))
            || !$this->inScope($actor, $book, (string) $operation['owner_id'])
            || (isset($actor['_legacy']) && !$this->book($book, (string) $operation['owner_id']))) {
            throw new HttpException(404, self::OP_NOT_FOUND);
        }
    }

    private function operation(string $id, bool $lock = false): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM ay_v2_book_display_operations WHERE operation_id=:id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['id' => $id]);
        return $statement->fetch() ?: null;
    }

    private function book(string $book, ?string $owner = null): ?array
    {
        $writer = $this->connection();
        $statement = $writer->prepare('SELECT id, uid, istop, isrecommend, isheadline FROM ay_content WHERE id=:id AND mcode=18 AND ' . $this->editorFilter
            . ($owner !== null ? ' AND ' . $this->comparison('uid') . '=:owner' : ''));
        $statement->bindValue(':id', (int) $book, PDO::PARAM_INT);
        if ($owner !== null) {
            $statement->bindValue(':owner', $this->integer('uid') ? (int) $owner : $owner,
                $this->integer('uid') ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        $row = $statement->fetch();
        if (!is_array($row) || (string) $row['id'] !== $book || !self::number((string) $row['uid'], true)) {
            return null;
        }
        $flags = [];
        foreach (self::FLAGS as $flag => [$column]) {
            $flags[$flag] = self::binary($row[$column]);
        }
        return ['bookId' => $book, 'ownerId' => (string) $row['uid'], 'flags' => $flags];
    }

    /** @return array{bool, ?\ShAuthorNoticeReceipt} */
    private function write(array $current, array $operation): array
    {
        $writer = $this->connection();
        $book = (int) $operation['book_id'];
        $owner = (string) $operation['owner_id'];
        $expected = (int) $operation['expected_value'];
        $target = (int) $operation['target_value'];
        [$column, , $label] = self::FLAGS[$operation['display_flag']];
        $ownerField = $this->comparison('uid');
        $valueField = $this->comparison($column);
        $statement = $writer->prepare("UPDATE ay_content SET $column=:target WHERE id=:id AND mcode=18 AND $ownerField=:owner AND $valueField=:expected AND $this->editorFilter LIMIT 1");
        $statement->bindValue(':id', $book, PDO::PARAM_INT);
        $statement->bindValue(':owner', $this->integer('uid') ? (int) $owner : $owner,
            $this->integer('uid') ? PDO::PARAM_INT : PDO::PARAM_STR);
        foreach ([':expected' => $expected, ':target' => $target] as $key => $value) {
            $statement->bindValue($key, $this->integer($column) ? $value : (string) $value,
                $this->integer($column) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if (!$writer->beginTransaction()) {
            throw new \RuntimeException('无法开启作品展示写入事务。');
        }
        try {
            $statement->execute();
            if ($statement->rowCount() !== 1) {
                return [false, null];
            }
            // Snapshot the title while the successful CAS still locks this author's book.
            $snapshot = $writer->prepare("SELECT uid, title, $column FROM ay_content WHERE id=:id AND mcode=18 AND $this->editorFilter");
            $snapshot->bindValue(':id', $book, PDO::PARAM_INT);
            $snapshot->execute();
            $row = $snapshot->fetch();
            if (!$row || (string) $row['uid'] !== $owner || self::binary($row[$column]) !== $target) {
                return [false, null];
            }
            $notice = AuthorNotice::send($writer, $current, (int) $owner, 'placement', $operation['operation_id'],
                ($target === 1 ? '已开启' : '已撤销') . '「' . $label . '」。', $book, (string) $row['title']);
            if (!$writer->commit()) {
                throw new \RuntimeException('无法确认作品展示写入已提交。');
            }
            return [true, $notice];
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollBack();
            }
        }
    }

    private function integer(string $column): bool
    {
        return in_array($this->columns[$column] ?? null, self::INTEGER, true);
    }

    private function comparison(string $column): string
    {
        return $this->integer($column) ? $column : 'CAST(' . $column . ' AS BINARY)';
    }

    private function connection(): PDO
    {
        $this->writer ??= Database::connectBookDisplayWriter();
        if ($this->columns !== []) {
            return $this->writer;
        }
        $writer = $this->writer;
        if ($writer === $this->db || $writer->inTransaction() || (int) $writer->query('SELECT @@SESSION.autocommit')->fetchColumn() !== 1) {
            throw new HttpException(503, '作品展示写入需要独立的自动提交会话。');
        }
        $writer->exec('SET SESSION innodb_lock_wait_timeout=3, lock_wait_timeout=3');
        $engine = $writer->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_content' AND TABLE_TYPE='BASE TABLE'")->fetchColumn();
        $columns = $writer->query("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ay_content'")->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($engine !== 'InnoDB' || !in_array($columns['id'] ?? null, self::INTEGER, true)
            || !in_array($columns['mcode'] ?? null, self::INTEGER, true)) {
            throw new HttpException(503, self::UNAVAILABLE);
        }
        $types = array_merge(self::INTEGER, ['char', 'varchar']);
        foreach (['uid', 'istop', 'isrecommend', 'isheadline'] as $name) {
            if (!in_array($columns[$name] ?? null, $types, true)) {
                throw new HttpException(503, self::UNAVAILABLE);
            }
        }
        $indexes = [];
        foreach ($writer->query("SELECT * FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='ay_content' AND NON_UNIQUE=0")->fetchAll() as $part) {
            $indexes[$part['INDEX_NAME']][] = $part;
        }
        foreach ($indexes as $parts) {
            $part = $parts[0];
            if (count($parts) === 1 && $part['COLUMN_NAME'] === 'id' && $part['SUB_PART'] === null
                && ($part['IS_VISIBLE'] ?? 'YES') === 'YES' && ($part['IGNORED'] ?? 'NO') === 'NO' && $part['INDEX_TYPE'] === 'BTREE') {
                $this->columns = $columns;
                return $writer;
            }
        }
        throw new HttpException(503, self::UNAVAILABLE);
    }

    private function withBookLock(string $book, Closure $work): array
    {
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $name = 'shan-book-' . substr(hash('sha256', $schema . "\0" . $book), 0, 48);
        $statement = $this->db->prepare('SELECT GET_LOCK(:lock_name, 1)');
        $statement->execute(['lock_name' => $name]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new HttpException(423, '该作品正在处理展示设置，请稍后复核。');
        }
        try {
            return $work();
        } finally {
            try {
                $statement = $this->db->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $statement->execute(['lock_name' => $name]);
            } catch (Throwable $error) {
                error_log('admin-v2 book display lock release failed ' . get_class($error));
            }
        }
    }

    private function transaction(Closure $work): array
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('作品展示服务需要独立的后台事务。');
        }
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if (!$this->db->beginTransaction()) {
            throw new \RuntimeException('无法开启展示设置事务。');
        }
        try {
            $result = $work();
            if (!$this->db->commit()) {
                throw new \RuntimeException('无法确认展示设置事务已提交。');
            }
            return $result;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    private static function validateBookId(string $book): void
    {
        if (!self::number($book)) {
            throw new HttpException(404, self::NOT_FOUND);
        }
    }

    private static function number(string $value, bool $zero = false): bool
    {
        return ($zero && $value === '0')
            || (preg_match('/\A[1-9][0-9]{0,18}\z/D', $value) === 1 && (string) (int) $value === $value);
    }

    private static function operationId(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1;
    }

    private static function binary(mixed $value): ?int
    {
        return in_array($value, [0, 1, '0', '1'], true) ? (int) $value : null;
    }

    private static function terminal(array $operation): bool
    {
        return in_array($operation['state'], ['applied', 'conflict', 'reconciled'], true);
    }

    private static function dto(array $operation): array
    {
        $message = match ($operation['state']) {
            'pending' => '已保留操作编号，写入结果尚未确认，请复核。',
            'applied' => '作品展示设置已更新。',
            'conflict' => '作品归属或展示标记已变化，此请求未写入。',
            'uncertain' => '原写入结果待核实，复核不重复写入。',
            'reconciled' => '当前标记已达目标值，原始写入归属仍未知。',
        };
        return [
            'operationId' => $operation['operation_id'], 'bookId' => (string) $operation['book_id'], 'ownerId' => (string) $operation['owner_id'],
            'flag' => $operation['display_flag'], 'expected' => (int) $operation['expected_value'], 'value' => (int) $operation['target_value'],
            'state' => $operation['state'], 'observedValue' => self::binary($operation['observed_value']), 'message' => $message,
            'updatedAt' => (new DateTimeImmutable($operation['updated_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
