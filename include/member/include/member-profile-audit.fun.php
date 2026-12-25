<?php
declare(strict_types=1);

/** Best-effort append to the Admin V2 audit chain using its isolated connection. */
function sh_member_profile_audit_append(
    int $memberId,
    int $ucode,
    string $source,
    string $action,
    array $before,
    array $after,
    array $changedFields = [],
    array $detail = []
): bool {
    try {
        if ($memberId <= 0 || $ucode <= 0
            || !in_array($source, ['legacy_member_web', 'legacy_member_app'], true)
            || !in_array($action, ['member.profile.update', 'member.security.update'], true)) {
            throw new RuntimeException('会员审计事件参数无效。');
        }

        $dsn = getenv('ADMIN_V2_AUDIT_DSN');
        $user = getenv('ADMIN_V2_AUDIT_DB_USER');
        $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
            throw new RuntimeException('未配置独立 ADMIN_V2_AUDIT_DSN / ADMIN_V2_AUDIT_DB_USER。');
        }

        $allowedChangedFields = [
            'nickname', 'avatar', 'useremail', 'usermobile', 'password',
            'identity_card', 'legal_name', 'payout_card', 'payout_name', 'bank', 'phone', 'email', 'wechat_code', 'bio', 'qq',
        ];
        $changedFields = array_values(array_unique(array_filter(
            $changedFields,
            static fn ($field): bool => is_string($field) && in_array($field, $allowedChangedFields, true)
        )));
        $safeDetail = [
            'changed_fields' => $changedFields,
            'password_changed' => in_array('password', $changedFields, true),
        ];
        if (isset($detail['byline_count']) && is_int($detail['byline_count']) && $detail['byline_count'] >= 0) {
            $safeDetail['byline_count'] = $detail['byline_count'];
        }
        if (($detail['byline_sync_failed'] ?? false) === true) {
            $safeDetail['byline_sync_failed'] = true;
        }
        $fields = [
            'event_id' => bin2hex(random_bytes(16)),
            'occurred_at' => '',
            'actor_type' => 'member',
            'actor_id' => (string) $ucode,
            // Never use the member's username, email, or mobile as an audit label.
            'actor_label' => '会员#' . $ucode,
            'actor_roles' => json_encode(['member'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'action' => $action,
            'object_type' => 'member',
            'object_id' => (string) $memberId,
            'object_label' => '会员#' . $ucode,
            'author_id' => '',
            'author_label' => '',
            'book_id' => '',
            'book_label' => '',
            'source' => $source,
            'result' => 'success',
            'description' => $action === 'member.profile.update' ? '会员修改公开资料。' : '会员修改安全设置。',
            'before_json' => sh_member_profile_audit_json($before),
            'after_json' => sh_member_profile_audit_json($after),
            'detail_json' => json_encode($safeDetail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip_address' => filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ? (string) $_SERVER['REMOTE_ADDR'] : '',
            // Request headers are user-controlled and may contain secrets; omit them.
            'user_agent' => '',
            'request_id' => sh_member_profile_audit_request_id(),
        ];

        $db = new PDO($dsn, $user, is_string($password) ? $password : '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $db->beginTransaction();
        try {
            $chain = $db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
            if (!$chain) {
                throw new RuntimeException('审计链状态行缺失。');
            }
            $fields['occurred_at'] = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
            $previousHash = (string) $chain['last_hash'];
            $fields['previous_hash'] = $previousHash;
            $canonical = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($canonical)) {
                throw new RuntimeException('审计事件无法序列化。');
            }
            $fields['event_hash'] = hash('sha256', $previousHash . "\n" . $canonical);
            $columns = implode(', ', array_keys($fields));
            $placeholders = ':' . implode(', :', array_keys($fields));
            $insert = $db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
            $insert->execute($fields);
            $eventId = (int) $db->lastInsertId();
            if ($eventId <= 0) {
                throw new RuntimeException('审计事件没有获得有效编号。');
            }
            $head = $db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');
            $head->execute(['id' => $eventId, 'hash' => $fields['event_hash']]);
            if ($head->rowCount() !== 1) {
                throw new RuntimeException('审计链状态行未能更新。');
            }
            $db->commit();
            return true;
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    } catch (Throwable $error) {
        // Do not put submitted values or database connection details in error logs.
        error_log('会员审计写入失败：' . get_class($error) . ' (' . $error->getCode() . ')');
        return false;
    }
}

/** Only permit public profile values and security-state booleans in audit JSON. */
function sh_member_profile_audit_json(array $snapshot): string
{
    $safe = [];
    foreach (['nickname'] as $field) {
        if (isset($snapshot[$field]) && is_string($snapshot[$field])) {
            $safe[$field] = sh_member_profile_audit_text($snapshot[$field], 25);
        }
    }
    foreach ([
        'avatar_changed', 'useremail_configured', 'usermobile_configured', 'password_changed',
        'identity_card_configured', 'legal_name_configured', 'payout_card_configured', 'payout_name_configured', 'bank_configured',
        'phone_configured', 'email_configured', 'wechat_code_configured', 'bio_configured', 'qq_configured',
    ] as $field) {
        if (array_key_exists($field, $snapshot) && is_bool($snapshot[$field])) {
            $safe[$field] = $snapshot[$field];
        }
    }
    $encoded = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($encoded) ? $encoded : '{}';
}

function sh_member_profile_audit_text($value, int $max): string
{
    $text = trim((string) $value);
    return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
}

function sh_member_profile_audit_request_id(): string
{
    $requestId = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    return preg_match('/\A[a-fA-F0-9]{32}\z/D', $requestId) === 1 ? strtolower($requestId) : bin2hex(random_bytes(16));
}
