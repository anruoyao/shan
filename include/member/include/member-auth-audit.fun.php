<?php
declare(strict_types=1);

/** Best-effort append of a safe member authentication event to the Admin V2 chain. */
function sh_member_auth_audit_append(
    string $source,
    string $action,
    string $result,
    int $memberId = 0,
    int $ucode = 0,
    array $detail = []
): bool {
    try {
        if (!in_array($source, ['legacy_member_web', 'legacy_member_app'], true)
            || !in_array($action, [
                'auth.login.succeeded',
                'auth.logout.succeeded',
                'auth.login.denied',
                'member.registered',
            ], true)
            || !in_array($result, ['success', 'denied', 'failed'], true)
            || $memberId < 0 || $ucode < 0
            || ($memberId === 0) !== ($ucode === 0)) {
            throw new RuntimeException('会员认证审计事件参数无效。');
        }
        if ($result === 'success' && ($memberId <= 0 || $ucode <= 0)) {
            throw new RuntimeException('成功认证审计事件缺少会员身份。');
        }

        $safeDetail = sh_member_auth_audit_detail($detail);
        $isMember = $memberId > 0 && $ucode > 0;
        $actorId = $isMember ? (string) $ucode : '';
        $actorLabel = $isMember ? '会员#' . $ucode : '匿名用户';
        $objectType = $isMember ? 'member' : '';
        $objectId = $isMember ? (string) $memberId : '';
        $objectLabel = $isMember ? '会员#' . $ucode : '';
        $description = [
            'auth.login.succeeded' => '会员登录成功。',
            'auth.logout.succeeded' => '会员退出登录。',
            'auth.login.denied' => '会员登录被拒绝。',
            'member.registered' => '会员注册成功。',
        ][$action];
        $dsn = getenv('ADMIN_V2_AUDIT_DSN');
        $user = getenv('ADMIN_V2_AUDIT_DB_USER');
        $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
            throw new RuntimeException('未配置独立 ADMIN_V2_AUDIT_DSN / ADMIN_V2_AUDIT_DB_USER。');
        }

        $fields = [
            'event_id' => bin2hex(random_bytes(16)),
            'occurred_at' => '',
            'actor_type' => $isMember ? 'member' : 'anonymous',
            'actor_id' => $actorId,
            'actor_label' => $actorLabel,
            'actor_roles' => json_encode($isMember ? ['member'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'object_label' => $objectLabel,
            'author_id' => '',
            'author_label' => '',
            'book_id' => '',
            'book_label' => '',
            'source' => $source,
            'result' => $result,
            'description' => $description,
            'before_json' => null,
            'after_json' => null,
            'detail_json' => json_encode($safeDetail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip_address' => filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ? (string) $_SERVER['REMOTE_ADDR'] : '',
            'user_agent' => '',
            'request_id' => sh_member_auth_audit_request_id(),
        ];
        if (!is_string($fields['actor_roles']) || !is_string($fields['detail_json'])) {
            throw new RuntimeException('认证审计事件无法序列化。');
        }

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
                throw new RuntimeException('认证审计事件无法序列化。');
            }
            $fields['event_hash'] = hash('sha256', $previousHash . "\n" . $canonical);
            $columns = implode(', ', array_keys($fields));
            $placeholders = ':' . implode(', :', array_keys($fields));
            $insert = $db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
            $insert->execute($fields);
            $eventId = (int) $db->lastInsertId();
            if ($eventId <= 0) {
                throw new RuntimeException('认证审计事件没有获得有效编号。');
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
        error_log('会员认证审计写入失败：' . get_class($error) . ' (' . $error->getCode() . ')');
        return false;
    }
}

/** Keep auth detail to fixed, non-identifying state categories. */
function sh_member_auth_audit_detail(array $detail): array
{
    $safe = [];
    if (array_key_exists('approval_pending', $detail) && is_bool($detail['approval_pending'])) {
        $safe['approval_pending'] = $detail['approval_pending'];
    }
    $allowedReasons = [
        'login_disabled', 'captcha_missing', 'captcha_invalid', 'username_missing', 'password_missing',
        'account_missing', 'bad_password', 'inactive', 'write_failed', 'token_invalid',
    ];
    if (isset($detail['reason']) && is_string($detail['reason']) && in_array($detail['reason'], $allowedReasons, true)) {
        $safe['reason'] = $detail['reason'];
    }
    return $safe;
}

function sh_member_auth_audit_request_id(): string
{
    $requestId = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    return preg_match('/\A[a-fA-F0-9]{32}\z/D', $requestId) === 1 ? strtolower($requestId) : bin2hex(random_bytes(16));
}
