<?php
declare(strict_types=1);

namespace Shan\AdminV2;

/** Used with ay_content b. Union roles for one permission, intersect different actions. */
final class BookAccess
{
    public static function where(Rbac $rbac, array $user, array &$params, string ...$required): string
    {
        return self::filter($rbac, $user, $params, false, ...$required);
    }

    /** A caller in the review desk must also verify the specific operation and manuscript state under lock. */
    public static function reviewWhere(Rbac $rbac, array $user, array &$params, string ...$required): string
    {
        return self::filter($rbac, $user, $params, ($user['_legacy']['sharedReview'] ?? false), ...$required);
    }

    private static function filter(Rbac $rbac, array $user, array &$params, bool $shared, string ...$required): string
    {
        // ay_content also holds CMS pages. A book grant must never include those rows.
        $conditions = ['b.mcode=18', self::editor($user, 'b.', !$shared && (bool) array_filter($required,
            static fn(string $permission): bool => !str_ends_with($permission, '.read') && !in_array($permission, ['chapters.read.body','comments.replies'], true)))];
        foreach (array_unique(['books.read', ...$required]) as $permission) {
            $rbac->requirePermission($user, $permission);
            $scope = $rbac->resourceScope($user, 'books', $permission);
            if ($scope === null) {
                continue;
            }
            $alternatives = [];
            foreach (['ids' => 'b.id', 'bookOwners' => 'b.uid'] as $key => $field) {
                if ($scope[$key]) {
                    $alternatives[] = $field . ' IN (' . implode(',', array_fill(0, count($scope[$key]), '?')) . ')';
                    array_push($params, ...array_values($scope[$key]));
                }
            }
            $conditions[] = $alternatives ? '(' . implode(' OR ', $alternatives) . ')' : '0=1';
        }
        return implode(' AND ', $conditions);
    }

    public static function constrainAuthor(array $user): bool
    {
        $p = $user['_legacy'] ?? null;
        return $p && (!LegacyIdentity::fullAccess($p) || isset($p['selectedArea']));
    }

    /** Also used with named parameters and legacy compare-and-set statements.
     * Only canonical numeric editor codes and literal, allowlisted area codes enter this fragment. */
    public static function editor(array $user, string $prefix = '', bool $write = false): string
    {
        $p = $user['_legacy'] ?? null;
        if (!$p) {
            return '1=1';
        }
        if (!in_array($prefix, ['', 'b.'], true) || !$p['areas'] || !preg_match('/^[1-9][0-9]{0,17}$/D', $p['code'])) {
            return '0=1';
        }
        foreach ($p['areas'] as $area) {
            if (!is_string($area) || !preg_match('/^[a-zA-Z0-9_-]{1,20}$/D', $area)) {
                return '0=1';
            }
        }
        $sql = $prefix . "acode IN ('" . implode("','", $p['areas']) . "')";
        if (!LegacyIdentity::fullAccess($p)) {
            $sql .= ' AND ' . $prefix . 'ucode IN (' . $p['code'] . ($write ? ')' : ',0)');
        }
        return '(' . $sql . ')';
    }
}
