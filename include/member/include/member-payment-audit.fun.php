<?php
declare(strict_types=1);

/** Build a safe, fixed-shape event for a purchase already committed by the caller. */
function sh_member_payment_audit_content_purchase_event(
    string $source,
    int $memberUcode,
    int $bookId,
    int $chapterId,
    string $currency
): ?array {
    if (!in_array($source, ['legacy_member_web', 'legacy_member_app'], true)
        || $memberUcode <= 0 || $bookId <= 0 || $chapterId < 0
        || !in_array($currency, ['coins', 'score'], true)) {
        return null;
    }

    return [
        'action' => 'member.content.purchase.succeeded',
        'member_ucode' => $memberUcode,
        'book_id' => $bookId,
        'chapter_id' => $chapterId,
        'currency' => $currency,
    ];
}

/** Build a safe, fixed-shape event for a newly settled payment order. */
function sh_member_payment_audit_order_paid_event(int $memberUcode, int $orderId): ?array
{
    if ($memberUcode <= 0 || $orderId <= 0) {
        return null;
    }

    return [
        'action' => 'payment.order.paid',
        'member_ucode' => $memberUcode,
        'order_id' => $orderId,
    ];
}

function sh_member_payment_audit_record_content_purchase(
    string $source,
    int $memberUcode,
    int $bookId,
    int $chapterId,
    string $currency
): bool {
    $event = sh_member_payment_audit_content_purchase_event($source, $memberUcode, $bookId, $chapterId, $currency);
    return $event !== null && sh_member_payment_audit_append($source, $event);
}

function sh_member_payment_audit_record_order_paid(int $memberUcode, int $orderId): bool
{
    $event = sh_member_payment_audit_order_paid_event($memberUcode, $orderId);
    return $event !== null && sh_member_payment_audit_append('legacy_payment_provider', $event);
}

/** Normalize only fixed safe fields; submitted or unexpected event keys are discarded. */
function sh_member_payment_audit_normalize_event(string $source, array $event): ?array
{
    $action = $event['action'] ?? '';
    $memberUcode = $event['member_ucode'] ?? 0;
    if (!is_int($memberUcode) || $memberUcode <= 0) {
        return null;
    }

    if ($action === 'member.content.purchase.succeeded'
        && in_array($source, ['legacy_member_web', 'legacy_member_app'], true)) {
        $bookId = $event['book_id'] ?? 0;
        $chapterId = $event['chapter_id'] ?? -1;
        $currency = $event['currency'] ?? '';
        if (!is_int($bookId) || $bookId <= 0 || !is_int($chapterId) || $chapterId < 0
            || !is_string($currency) || !in_array($currency, ['coins', 'score'], true)) {
            return null;
        }
        return [
            'member_ucode' => $memberUcode,
            'action' => $action,
            'actor_type' => 'member',
            'actor_id' => (string) $memberUcode,
            'actor_label' => '会员#' . $memberUcode,
            'actor_roles' => '["member"]',
            'object_type' => 'content',
            'object_id' => (string) $bookId,
            'object_label' => '作品#' . $bookId,
            'book_id' => (string) $bookId,
            'before' => ['purchase_status' => 'not_purchased'],
            'after' => ['purchase_status' => 'purchased'],
            'detail' => [
                'chapter_id' => $chapterId,
                'currency' => $currency,
                'amount_changed' => true,
            ],
            'description' => '会员订阅内容成功。',
        ];
    }

    if ($action === 'payment.order.paid' && $source === 'legacy_payment_provider') {
        $orderId = $event['order_id'] ?? 0;
        if (!is_int($orderId) || $orderId <= 0) {
            return null;
        }
        return [
            'member_ucode' => $memberUcode,
            'action' => $action,
            'actor_type' => 'system',
            'actor_id' => 'payment_settlement',
            'actor_label' => '支付结算服务',
            'actor_roles' => '["system"]',
            'object_type' => 'payment_order',
            'object_id' => (string) $orderId,
            'object_label' => '支付订单#' . $orderId,
            'book_id' => '',
            'before' => ['payment_status' => 'unpaid'],
            'after' => ['payment_status' => 'paid'],
            'detail' => [
                'member_ucode' => $memberUcode,
                'amount_changed' => true,
            ],
            'description' => '会员支付订单入账成功。',
        ];
    }

    return null;
}

/** Best-effort append to the Admin V2 hash chain using only a validated direct peer IP. */
function sh_member_payment_audit_append(string $source, array $event): bool
{
    try {
        $normalized = sh_member_payment_audit_normalize_event($source, $event);
        if ($normalized === null) {
            throw new RuntimeException('支付审计事件参数无效。');
        }
        $dsn = getenv('ADMIN_V2_AUDIT_DSN');
        $user = getenv('ADMIN_V2_AUDIT_DB_USER');
        $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
            throw new RuntimeException('未配置独立 ADMIN_V2_AUDIT_DSN / ADMIN_V2_AUDIT_DB_USER。');
        }

        $fields = [
            'event_id' => bin2hex(random_bytes(16)),
            'occurred_at' => '',
            'actor_type' => $normalized['actor_type'],
            'actor_id' => $normalized['actor_id'],
            'actor_label' => $normalized['actor_label'],
            'actor_roles' => $normalized['actor_roles'],
            'action' => $normalized['action'],
            'object_type' => $normalized['object_type'],
            'object_id' => $normalized['object_id'],
            'object_label' => $normalized['object_label'],
            'author_id' => '',
            'author_label' => '',
            'book_id' => $normalized['book_id'],
            'book_label' => '',
            'source' => $source,
            'result' => 'success',
            'description' => $normalized['description'],
            'before_json' => sh_member_payment_audit_json($normalized['before']),
            'after_json' => sh_member_payment_audit_json($normalized['after']),
            'detail_json' => sh_member_payment_audit_json($normalized['detail']),
            'ip_address' => sh_member_payment_audit_peer_ip(),
            'user_agent' => '',
            'request_id' => bin2hex(random_bytes(16)),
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
                throw new RuntimeException('支付审计事件无法序列化。');
            }
            $fields['event_hash'] = hash('sha256', $previousHash . "\n" . $canonical);
            $columns = implode(', ', array_keys($fields));
            $placeholders = ':' . implode(', :', array_keys($fields));
            $insert = $db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
            $insert->execute($fields);
            $eventId = (int) $db->lastInsertId();
            if ($eventId <= 0) {
                throw new RuntimeException('支付审计事件没有获得有效编号。');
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
        error_log('支付审计写入失败：' . get_class($error) . ' (' . $error->getCode() . ')');
        return false;
    }
}

function sh_member_payment_audit_peer_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return '';
    }
    try {
        return inet_pton($ip) === false ? '' : $ip;
    } catch (Throwable $error) {
        return '';
    }
}

function sh_member_payment_audit_json(array $value): string
{
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($encoded) ? $encoded : '{}';
}
