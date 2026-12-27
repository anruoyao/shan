<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** Adapt only the original contract library to a caller-owned PDO transaction.
 * BEGIN/COMMIT are logical markers: the caller has already locked the author,
 * book and contract, and validates the final state before the real commit. */
final class ContractDriver
{
    private string $stage='initial';

    public function __construct(private PDO $db)
    {
    }

    public function one(string $sql, int $mode): array
    {
        return $this->db->query($sql)->fetch() ?: [];
    }

    public function amd(string $sql): int
    {
        if (!$this->db->inTransaction() || !in_array($this->stage,['initial','open'],true)) {
            throw new \LogicException('Contract operation outside caller transaction');
        }
        return $this->db->exec($sql);
    }

    public function query(string $sql): bool|object
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Contract transaction closed');
        }
        if (in_array($sql,['START TRANSACTION','COMMIT','ROLLBACK'],true)) {
            $expected=$sql==='START TRANSACTION'?'initial':'open';
            if ($this->stage!==$expected) {
                throw new \LogicException('Unexpected nested contract transaction');
            }
            $this->stage=$sql==='START TRANSACTION'?'open':$sql;
            return true;
        }
        return new class($this->db->query($sql)) {
            public function __construct(private \PDOStatement $rows) {}
            public function fetch_assoc(): array|false { return $this->rows->fetch(PDO::FETCH_ASSOC); }
            public function free(): void { $this->rows->closeCursor(); }
        };
    }

    public function accepted(bool $manual): bool
    {
        return $this->stage===($manual?'initial':'COMMIT');
    }

    public function call(\Closure $fn): mixed
    {
        $previous=$GLOBALS['dsql'] ?? null;
        $tz=date_default_timezone_get();
        try {
            $GLOBALS['dsql']=$this;
            date_default_timezone_set('Asia/Shanghai');
            return $fn();
        } finally {
            if ($previous===null) {
                unset($GLOBALS['dsql']);
            } else {
                $GLOBALS['dsql']=$previous;
            }
            date_default_timezone_set($tz);
        }
    }
}
