<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** Read-only adapter for the legacy Shan tables; it never bypasses legacy write rules. */
final class LegacyReadModel
{
    private array $columnCache = [];

    public function __construct(private ?PDO $db, private Rbac $rbac)
    {
    }

    public function authors(array $user, int $current, int $size, string $keyword): array
    {
        $columns = $this->columns('ay_member');
        if (!$columns) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $select = array_values(array_intersect(['id', 'ucode', 'username', 'nickname', 'status'], $columns));
        if (!in_array('id', $select, true)) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $ids = $this->rbac->resourceValues($user, 'authors');
        $where = $params = [];
        if ($ids !== null) {
            if (!$ids || !in_array('ucode', $columns, true)) {
                return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => true];
            }
            $where[] = self::inCondition('ucode', $ids, $params);
        }
        return $this->page('ay_member', $select, ['username', 'nickname', 'ucode'], $where, $params, $current, $size, $keyword);
    }

    public function books(array $user, int $current, int $size, string $keyword): array
    {
        $columns = $this->columns('ay_content');
        if (!$columns) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $select = array_values(array_intersect(['id', 'title', 'author', 'status', 'uid', 'scode', 'update_time'], $columns));
        if (!in_array('id', $select, true)) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $scope = $this->rbac->resourceScope($user, 'books');
        $where = $params = [];
        if ($scope !== null) {
            $allowed = [];
            if ($scope['ids']) {
                $allowed[] = self::inCondition('id', array_map('intval', $scope['ids']), $params);
            }
            if ($scope['bookOwners'] && in_array('uid', $columns, true)) {
                $allowed[] = self::inCondition('uid', $scope['bookOwners'], $params);
            }
            if (!$allowed) {
                return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => true];
            }
            $where[] = '(' . implode(' OR ', $allowed) . ')';
        }
        return $this->page('ay_content', $select, ['title', 'author'], $where, $params, $current, $size, $keyword);
    }

    private function page(string $table, array $select, array $searchColumns, array $where, array $params, int $current, int $size, string $keyword): array
    {
        $searchColumns = array_values(array_intersect($searchColumns, $select));
        if ($keyword !== '' && $searchColumns) {
            $parts = [];
            foreach ($searchColumns as $index => $column) {
                $key = 'search_' . $index;
                $parts[] = $column . " LIKE :{$key} ESCAPE '!'";
                $params[$key] = self::prefixPattern($keyword);
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->db->prepare('SELECT COUNT(*) FROM ' . $table . $whereSql);
        $offset = ($current - 1) * $size;
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $table . $whereSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset';
        $query = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $count->bindValue(':' . $key, $value, $type);
            $query->bindValue(':' . $key, $value, $type);
        }
        $count->execute();
        $total = (int) $count->fetchColumn();
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
        return ['records' => $query->fetchAll(), 'current' => $current, 'size' => $size, 'total' => $total, 'connected' => true];
    }

    private static function inCondition(string $column, array $values, array &$params): string
    {
        $holders = [];
        foreach ($values as $index => $value) {
            $key = 'scope_' . $column . '_' . $index;
            $holders[] = ':' . $key;
            $params[$key] = $value;
        }
        return $column . ' IN (' . implode(',', $holders) . ')';
    }

    private static function prefixPattern(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function columns(string $table): array
    {
        if (!$this->db || !in_array($table, ['ay_member', 'ay_content'], true)) {
            return [];
        }
        if (isset($this->columnCache[$table])) {
            return $this->columnCache[$table];
        }
        $statement = $this->db->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $statement->execute(['table' => $table]);
        return $this->columnCache[$table] = array_column($statement->fetchAll(), 'COLUMN_NAME');
    }
}
