<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOStatement;

/** Legacy monthly.php already accepts a PDOStatement for the grouped result.
 * Bind all of its internal reads and writes to the transaction opened by the desk. */
final class MonthlyDriver
{
    public function __construct(private PDO $pdo)
    {
    }

    public function one(string $sql, int $mode): array
    {
        return $this->pdo->query($sql)->fetch() ?: [];
    }

    public function isExist(string $sql): bool
    {
        return (bool) $this->pdo->query($sql)->fetchColumn();
    }

    public function query(string $sql, string $connection): PDOStatement
    {
        return $this->pdo->query($sql);
    }

    public function amd(string $sql, mixed $arg=null, bool $strict=true): int
    {
        return $this->pdo->exec($sql);
    }
}
