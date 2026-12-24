<?php
declare(strict_types=1);

use core\basic\Config;

require_once __DIR__ . '/member-profile-avatar.fun.php';
require_once __DIR__ . '/member/include/member-profile-audit.fun.php';

/** A short, safe-to-display service error with an HTTP status in its code. */
final class ShMemberProfileException extends RuntimeException
{
}

/** @return array{ucode:int,nickname:string,headpic:string} */
function sh_member_profile_get(int $id, int $ucode): array
{
    return sh_member_profile_store()->get($id, $ucode);
}

/**
 * The caller authenticates the session/token and enforces POST and CSRF.
 * Null means unchanged; an avatar is a native, single $_FILES entry.
 *
 * @return array{ucode:int,nickname:string,headpic:string}
 */
function sh_member_profile_update(
    int $id,
    int $ucode,
    ?string $nickname,
    ?array $avatar,
    string $source = 'legacy_member_web'
): array
{
    return sh_member_profile_store()->update($id, $ucode, $nickname, $avatar, $source);
}

function sh_member_profile_store(): ShMemberProfileStore
{
    static $store;
    if ($store !== null) {
        return $store;
    }

    $config = Config::get('database');
    if (!is_array($config) || ($config['prefix'] ?? '') !== 'ay_'
        || !in_array($config['type'] ?? '', ['mysqli', 'pdo_mysql'], true)
        || !extension_loaded('pdo_mysql') || empty($config['dbname']) || !isset($config['user'], $config['passwd'])) {
        throw new ShMemberProfileException('个人资料服务暂不可用。', 503);
    }
    try {
        $endpoint = !empty($config['unix_socket']) ? 'unix_socket=' . $config['unix_socket']
            : sprintf('host=%s;port=%d', $config['host'] ?? '', $config['port'] ?? 3306);
        $db = new PDO(
            'mysql:' . $endpoint . ';dbname=' . $config['dbname'] . ';charset=utf8mb4',
            $config['user'],
            $config['passwd'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            ],
        );
        // Refuse silent truncation on legacy non-strict installations.
        $db->exec("SET SESSION sql_mode=IF(FIND_IN_SET('STRICT_ALL_TABLES',@@SESSION.sql_mode),"
            . "@@SESSION.sql_mode,CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_ALL_TABLES'))");
        return $store = new ShMemberProfileStore($db, defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__));
    } catch (PDOException $error) {
        throw ShMemberProfileStore::unavailable($error);
    }
}

final class ShMemberProfileStore
{
    private const string ACTIVE_MEMBER = "id=? AND CAST(ucode AS BINARY)=? AND status=1 AND CAST(autologin AS BINARY) IN ('','0')";
    private const array NICKNAME_COMPARE_MAP = [
        '＠' => '@', '﹫' => '@',
        '．' => '.', '。' => '.', '｡' => '.', '﹒' => '.', '․' => '.',
        '－' => '-', '﹣' => '-', '−' => '-', '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '―' => '-',
        '＋' => '+', '﹢' => '+', '（' => '(', '）' => ')', '﹙' => '(', '﹚' => ')',
        '　' => ' ', '／' => '/', '⁄' => '/', '∕' => '/',
    ];
    private const int AVATAR_COOLDOWN = 60;
    private const int NICKNAME_COOLDOWN = 10;

    public function __construct(private readonly PDO $db, private readonly string $root)
    {
    }

    public function get(int $id, int $ucode): array
    {
        try {
            return self::publicFields($this->member($id, $ucode));
        } catch (PDOException $error) {
            throw self::unavailable($error);
        }
    }

    public function update(int $id, int $ucode, ?string $nickname, ?array $avatar, string $source): array
    {
        self::requireIdentity($id, $ucode);
        $lock = null;
        try {
            // A separate primary connection serializes this feature's web/App writers.
            // MySQL 5.5 supports one named lock per connection, so acquire only one.
            $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
            $lock = 'sh:profile:' . substr(hash('sha256', $schema), 0, 12) . ':' . $id;
            $acquired = $this->run('SELECT GET_LOCK(?,1)', [$lock])->fetchColumn();
            if ((string) $acquired === '0') {
                $lock = null;
                throw new ShMemberProfileException('资料正在保存，请稍后再试。', 429);
            }
            if ((string) $acquired !== '1') {
                $lock = null;
                throw new ShMemberProfileException('暂时无法保存资料，请稍后再试。', 503);
            }
            return $this->updateLocked($id, $ucode, $nickname, $avatar, $source);
        } catch (PDOException $error) {
            throw self::unavailable($error);
        } finally {
            if ($lock !== null) {
                try {
                    $this->run('SELECT RELEASE_LOCK(?)', [$lock]);
                } catch (PDOException) {
                    error_log('member profile: could not release update lock');
                }
            }
        }
    }

    private function updateLocked(int $id, int $ucode, ?string $nickname, ?array $avatar, string $source): array
    {
        $member = $this->member($id, $ucode);
        if ($nickname !== null) {
            $nickname = self::validatedNickname($nickname, $member);
            if ($nickname === (string) $member['nickname']) {
                $nickname = null;
            }
        }
        $image = ShMemberProfileAvatar::inspect($avatar);
        if ($nickname === null && $image === null) {
            return self::publicFields($member);
        }

        $this->checkCooldown($id, $nickname !== null, $image !== null);
        // Check for an existing profile-rate row and reserve relevant actions
        // atomically before GD decode. Pure size/type failures do not burn cooldown.
        $this->reserveCooldowns($id, $nickname !== null, $image !== null);
        $headpic = null;
        $auditBefore = [];
        $auditAfter = [];
        $auditChangedFields = [];
        if ($nickname !== null) {
            // Legacy private nicknames may equal an account identifier. Never copy those
            // values into the audit chain; the new nickname has already passed validation.
            $auditBefore['nickname'] = !empty($member['private_nickname']) ? '[已隐藏]' : (string) $member['nickname'];
            $auditAfter['nickname'] = $nickname;
            $auditChangedFields[] = 'nickname';
        }
        if ($image !== null) {
            $auditBefore['avatar_changed'] = false;
            $auditChangedFields[] = 'avatar';
        }
        try {
            if ($image !== null) {
                $headpic = ShMemberProfileAvatar::store($this->root, $image);
                $auditAfter['avatar_changed'] = true;
            }
            $this->writeProfile($id, $ucode, $member, $nickname, $headpic);
        } catch (Throwable $error) {
            if ($headpic !== null) {
                $this->discardIfUnused($id, $headpic);
            }
            throw $error;
        }

        $bylineCount = null;
        if ($nickname !== null) {
            $member['nickname'] = $nickname;
            $member['private_nickname'] = 0;
            $bylineCount = $this->updateWorkBylines($id, $ucode, $nickname);
        }
        if ($headpic !== null) {
            $member['headpic'] = $headpic;
        }
        sh_member_profile_audit_append(
            $id,
            $ucode,
            $source,
            'member.profile.update',
            $auditBefore,
            $auditAfter,
            $auditChangedFields,
            $nickname === null
                ? []
                : ($bylineCount === null ? ['byline_sync_failed' => true] : ['byline_count' => $bylineCount]),
        );
        return self::publicFields($member);
    }

    private static function requireIdentity(int $id, int $ucode): void
    {
        if ($id <= 0 || $ucode <= 0) {
            throw new ShMemberProfileException('请先登录。', 401);
        }
    }

    private function member(int $id, int $ucode): array
    {
        self::requireIdentity($id, $ucode);
        $member = $this->run('SELECT ucode,username,useremail,usermobile,nickname,headpic FROM ay_member'
            . ' WHERE ' . self::ACTIVE_MEMBER, [$id, (string) $ucode])->fetch();
        if ($member === false) {
            throw new ShMemberProfileException('此账号不可编辑公开资料。', 403);
        }
        $member['private_nickname'] = self::isPrivateNickname((string) $member['nickname'], $member);
        return $member;
    }

    private static function publicFields(array $member): array
    {
        $nickname = '';
        if (!$member['private_nickname']) {
            try {
                $nickname = self::validatedNickname((string) $member['nickname'], $member);
            } catch (ShMemberProfileException) {
                // Unsafe legacy values are intentionally blank in the edit form.
            }
        }
        return [
            'ucode' => (int) $member['ucode'],
            'nickname' => $nickname,
            'headpic' => (string) $member['headpic'],
        ];
    }

    private static function isPrivateNickname(string $nickname, array $member): bool
    {
        $folded = self::foldNickname($nickname);
        if ($folded === '') {
            return true;
        }
        foreach (['username', 'useremail', 'usermobile'] as $field) {
            if ($folded === self::foldNickname((string) ($member[$field] ?? '')) && $folded !== '') {
                return true;
            }
        }
        return self::looksLikeEmail($folded) || self::looksLikePhone($folded);
    }

    private static function validatedNickname(string $nickname, array $member): string
    {
        if (strlen($nickname) > 512 || !mb_check_encoding($nickname, 'UTF-8')) {
            throw new ShMemberProfileException('公开昵称需为 1–25 个有效字符。', 422);
        }
        // The production nickname/byline columns are utf8mb3. Reject supplementary
        // code points before MySQL conversion rather than silently losing characters.
        if (preg_match('~[\x{10000}-\x{10FFFF}]~u', $nickname) === 1) {
            throw new ShMemberProfileException('当前昵称字段不支持 Emoji 等扩展字符，请改用常见字符。', 422);
        }
        if (preg_match('~[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>&"\'\x{5C}]~u', $nickname) === 1) {
            throw new ShMemberProfileException('公开昵称不能包含控制字符或标记。', 422);
        }
        $nickname = preg_replace('~\A[\s\p{Z}]+|[\s\p{Z}]+\z~u', '', $nickname) ?? '';
        if ($nickname === '' || mb_strlen($nickname, 'UTF-8') > 25
            || preg_match('~[^\p{M}\p{Z}]~u', $nickname) !== 1) {
            throw new ShMemberProfileException('公开昵称需为 1–25 个有效字符。', 422);
        }

        $folded = self::foldNickname($nickname);
        if (self::looksLikeEmail($folded) || self::looksLikePhone($folded)) {
            throw new ShMemberProfileException('公开昵称不能使用登录账号、邮箱或手机号码。', 422);
        }
        foreach (['username', 'useremail', 'usermobile'] as $field) {
            $identity = self::foldNickname((string) ($member[$field] ?? ''));
            if ($identity !== '' && $folded === $identity) {
                throw new ShMemberProfileException('公开昵称不能使用登录账号、邮箱或手机号码。', 422);
            }
        }
        return $nickname;
    }

    private static function foldNickname(string $value): string
    {
        $value = preg_replace('~\A[\s\p{Z}]+|[\s\p{Z}]+\z~u', '', $value) ?? '';
        $value = strtr($value, self::NICKNAME_COMPARE_MAP);
        $value = mb_convert_kana($value, 'as', 'UTF-8');
        return mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
    }

    private static function looksLikeEmail(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            || preg_match('~\A[^\s@]+@[^\s@]+\.[^\s@]+\z~u', $value) === 1;
    }

    private static function looksLikePhone(string $value): bool
    {
        $digits = preg_replace('~[\s\p{Z}().+\p{Pd}]~u', '', mb_convert_kana($value, 'n', 'UTF-8'));
        return is_string($digits) && preg_match('~\A[0-9]{7,15}\z~D', $digits) === 1;
    }

    private function checkCooldown(int $id, bool $nickname, bool $avatar): void
    {
        $rate = $this->run('SELECT nickname_after>UNIX_TIMESTAMP() AS nickname_wait,'
            . 'avatar_after>UNIX_TIMESTAMP() AS avatar_wait FROM ay_member_profile_rate WHERE member_id=?', [$id])->fetch();
        if ($avatar && !empty($rate['avatar_wait'])) {
            throw new ShMemberProfileException('头像更换太频繁，请稍后再试。', 429);
        }
        if ($nickname && !empty($rate['nickname_wait'])) {
            throw new ShMemberProfileException('昵称修改太频繁，请稍后再试。', 429);
        }
    }

    private function reserveCooldowns(int $id, bool $nickname, bool $avatar): void
    {
        if (!$nickname && !$avatar) {
            return;
        }
        $this->run('INSERT INTO ay_member_profile_rate (member_id,avatar_after,nickname_after)'
            . ' VALUES (?,IF(?,UNIX_TIMESTAMP()+60,0),IF(?,UNIX_TIMESTAMP()+10,0))'
            . ' ON DUPLICATE KEY UPDATE avatar_after=IF(?,UNIX_TIMESTAMP()+60,avatar_after),'
            . 'nickname_after=IF(?,UNIX_TIMESTAMP()+10,nickname_after)',
            [$id, $avatar ? 1 : 0, $nickname ? 1 : 0, $avatar ? 1 : 0, $nickname ? 1 : 0]);
    }

    private function writeProfile(int $id, int $ucode, array $member, ?string $nickname, ?string $headpic): void
    {
        $set = [];
        $values = [];
        $where = [];
        $expected = [];
        if ($nickname !== null) {
            $set[] = 'nickname=?';
            $values[] = $nickname;
            $where[] = 'CAST(CONVERT(nickname USING utf8mb4) AS BINARY)<=>CAST(? AS BINARY)';
            $expected[] = $member['nickname'];
        }
        if ($headpic !== null) {
            $set[] = 'headpic=?';
            $values[] = $headpic;
            $where[] = 'CAST(CONVERT(headpic USING utf8mb4) AS BINARY)<=>CAST(? AS BINARY)';
            $expected[] = $member['headpic'];
        }
        try {
            $count = $this->run('UPDATE ay_member SET ' . implode(',', $set) . ' WHERE ' . self::ACTIVE_MEMBER
                . ' AND ' . implode(' AND ', $where), [...$values, $id, (string) $ucode, ...$expected])->rowCount();
        } catch (PDOException $error) {
            if ($nickname !== null && in_array((int) ($error->errorInfo[1] ?? 0), [1366, 1406], true)) {
                throw new ShMemberProfileException('当前昵称超出数据库支持范围。', 422, $error);
            }
            throw $error;
        }
        if ($count !== 1) {
            $this->member($id, $ucode);
            throw new ShMemberProfileException('资料已有变动，请刷新后重试。', 409);
        }
    }

    private function updateWorkBylines(int $id, int $ucode, string $nickname): ?int
    {
        try {
            // Preserve legacy behavior for this account's gtype=4 works only.
            // ay_content is MyISAM: the profile update is already committed, and
            // this optional follow-up must never masquerade as a cross-table transaction.
            return $this->run('UPDATE ay_content SET author=? WHERE uid=? AND gtype=4 AND EXISTS ('
                . 'SELECT 1 FROM ay_member WHERE ' . self::ACTIVE_MEMBER
                . ' AND CAST(CONVERT(nickname USING utf8mb4) AS BINARY)=CAST(? AS BINARY))',
                [$nickname, (string) $ucode, $id, (string) $ucode, $nickname])->rowCount();
        } catch (PDOException $error) {
            error_log('member profile: optional byline sync failed (SQLSTATE ' . $error->getCode() . ')');
            return null;
        }
    }

    private function discardIfUnused(int $id, string $newPath): void
    {
        try {
            $saved = $this->run('SELECT headpic FROM ay_member WHERE id=?', [$id])->fetchColumn();
            if ($saved !== $newPath) {
                ShMemberProfileAvatar::discard($this->root, $newPath);
            }
        } catch (PDOException) {
            // Keep the unique image if the DB outcome is uncertain; never break a saved avatar.
            error_log('member profile: retained new avatar after uncertain write');
        }
    }

    private function run(string $sql, array $parameters): PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($parameters);
        return $query;
    }

    public static function unavailable(PDOException $error): ShMemberProfileException
    {
        error_log('member profile: database unavailable (SQLSTATE ' . $error->getCode() . ')');
        return new ShMemberProfileException('个人资料服务暂不可用，请稍后再试。', 503, $error);
    }
}
