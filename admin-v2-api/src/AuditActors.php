<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOException;

/** Resolve current account names only AFTER the event ACL and pagination. Never modify a signed event. */
final class AuditActors
{
    public function __construct(private PDO $db, private ?PDO $legacy, private Rbac $rbac, private array $user)
    {
    }

    public function labelPage(array $rows): array
    {
        if (!$rows) return [];
        $me = (int) $this->user['id'];
        $super = $this->rbac->isSuperAdmin($me);
        $staff = $super || $this->rbac->allows($me, 'accounts.read');
        $groups = [];
        foreach ($rows as $i => $row) {
            // The historical raw label is neither proof of identity nor always safe to display.
            if (isset($row['actor_label'])) $rows[$i]['actor_label'] = self::safe($row['actor_label']);
            if (isset($row['object_label']) && in_array($row['object_type'], ['admin_account','legacy_admin_account','author','member'], true)) {
                $rows[$i]['object_label'] = self::safe($row['object_label']);
            }
            if (isset($row['author_label'])) $rows[$i]['author_label'] = self::safe($row['author_label']);
            $id = (string) $row['actor_id'];
            if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id)) continue;
            $kind = match ([$row['source'], $row['actor_type']]) {
                ['admin_v2', 'admin'], ['admin_v2_cli', 'admin'] => $staff || $id === (string) $me ? 'console' : null,
                ['legacy_admin', 'admin'], ['legacy_admin', 'legacy_admin'] =>
                    $staff || $id === (string) ($this->user['legacyUserId'] ?? '') ? 'staff' : null,
                ['legacy_author', 'author'], ['legacy_app', 'author'] => 'author',
                ['legacy_member_web', 'member'], ['legacy_member_app', 'member'] => 'member',
                default => null,
            };
            if ($kind) $groups[$kind][$id][] = $i;
        }

        // Batch by identity kind. Never look up a different user for every row.
        $links = $this->lookup($this->db, 'SELECT user_id,legacy_id,legacy_ucode,legacy_created,linked_at
            FROM ay_v2_admin_links WHERE user_id IN (%s)', $groups['console'] ?? []);
        $admins = $groups['staff'] ?? [];
        foreach ($links as $link) $admins[$link['legacy_id']] ??= [];
        $directory = array_column($this->lookup($this->legacy,
            'SELECT id,ucode,username,create_time FROM ay_user WHERE id IN (%s)', $admins), null, 'id');
        foreach ($links as $link) {
            $account = $directory[$link['legacy_id']] ?? null;
            if (!$account || (string) $account['ucode'] !== $link['legacy_ucode']
                || $account['create_time'] !== $link['legacy_created']) continue;
            foreach ($groups['console'][$link['user_id']] as $i) {
                if ($link['linked_at'] <= $rows[$i]['occurred_at']) $admins[$account['id']][] = $i;
            }
        }
        foreach ($directory as $id => $account) {
            self::assign($rows, $admins[$id], $account['create_time'], $account['username']);
        }

        $authors = $groups['author'] ?? [];
        $members = $groups['member'] ?? [];
        if ($authors && $this->rbac->allows($me, 'authors.read')) {
            $scope = $this->rbac->resourceValues($this->user, 'authors');
            if ($scope !== null) $authors = array_intersect_key($authors, array_flip($scope));
            $where = $super ? '' : ' AND sign<>0';
            if (BookAccess::constrainAuthor($this->user)) {
                $where .= ' AND EXISTS (SELECT 1 FROM ay_content b WHERE b.uid=ay_member.ucode AND b.mcode=18 AND '
                    . BookAccess::editor($this->user, 'b.') . ')';
            }
            $this->readers($rows, $authors, $where, true);
        }
        if ($members && $this->rbac->allows($me, 'members.read')) {
            // A normal member directory exposes nicknames, not the underlying login address.
            $this->readers($rows, $members, $super ? '' : ' AND sign=0', $super);
        }
        return $rows;
    }

    private function readers(array &$rows, array $ids, string $where, bool $login): void
    {
        $fields = $login ? 'username,nickname' : 'nickname';
        foreach ($this->lookup($this->legacy, "SELECT ucode,register_time,$fields FROM ay_member WHERE ucode IN (%s)$where", $ids) as $account) {
            self::assign($rows, $ids[$account['ucode']], $account['register_time'], $account['username'] ?? '', $account['nickname']);
        }
    }

    private function lookup(?PDO $pdo, string $sql, array $ids): array
    {
        if (!$pdo || !$ids) return [];
        try {
            $query = $pdo->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
            $query->execute(array_keys($ids));
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            // A missing read grant should not make the underlying audit log unavailable.
            error_log('审计操作人目录暂不可用，已回退为编号。');
            return [];
        }
    }

    private static function assign(array &$rows, array $indices, ?string $created, ?string $login, ?string $nickname = null): void
    {
        // The original site's DATETIMEs are Beijing time; the audit chain stores UTC.
        if (!$created || str_starts_with($created, '0000-') || ($start = strtotime($created . ' +0800')) === false) return;
        $name = self::safe($login);
        $display = $name !== '' ? $name : self::safe($nickname);
        if ($display === '') return;
        foreach ($indices as $i) {
            if ($rows[$i]['occurred_at'] < gmdate('Y-m-d H:i:s', $start)) continue;
            $rows[$i]['actor_name'] = $display;
            $rows[$i]['actor_name_kind'] = $name !== '' ? 'account' : 'nickname';
        }
    }

    private static function safe(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '' || preg_match('/[@＠\p{C}]|(?:\p{Nd}[\p{Z}\s.()（）+_-]*){7}/u', $value) !== 0) return '';
        return mb_substr($value, 0, 80, 'UTF-8');
    }
}
