<?php
declare(strict_types=1);

/** Receive committed model events through the independent append-only audit connection. */
function sh_club_audit_observer(string $source): Closure
{
    if (!in_array($source, ['legacy_member_web', 'legacy_member_app'], true)) {
        throw new InvalidArgumentException('社团审计来源无效。');
    }

    return static function (array $event) use ($source): void {
        try {
            $safe = sh_club_audit_event($event, $source);
            $dsn = getenv('ADMIN_V2_AUDIT_DSN');
            $user = getenv('ADMIN_V2_AUDIT_DB_USER');
            $password = getenv('ADMIN_V2_AUDIT_DB_PASSWORD');
            if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '') {
                throw new RuntimeException('未配置独立社团审计连接。');
            }
            require_once dirname(__DIR__) . '/admin-v2-api/src/Audit.php';
            $db = new PDO($dsn, $user, is_string($password) ? $password : '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 1,
            ]);
            $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
            (new \Shan\AdminV2\Audit($db))->append($safe, false);
        } catch (Throwable $error) {
            error_log('社团审计写入失败：' . get_class($error) . ' (' . $error->getCode() . ')');
        }
    };
}

/** Permit only identifiers, fixed actions and state snapshots from the model. */
function sh_club_audit_event(array $event, string $source): array
{
    $descriptions = [
        'club.content.created' => '会员发布社团内容。',
        'club.content.updated' => '会员编辑社团内容。',
        'club.content.deleted' => '会员删除社团内容。',
        'club.content.like_changed' => '会员变更社团点赞状态。',
        'club.content.reported' => '会员提交社团举报。',
        'club.content.moderated' => '旧后台处置社团内容。',
        'club.content.notifications_read' => '会员将书友圈消息标为已读。',
    ];
    $action = $event['action'] ?? null;
    $type = $event['object_type'] ?? null;
    $actorType = $event['actor_type'] ?? null;
    $actorId = $event['actor_id'] ?? null;
    $objectId = $event['object_id'] ?? null;
    if (!in_array($source, ['legacy_member_web', 'legacy_member_app'], true)
        || !is_string($action) || !isset($descriptions[$action])
        || !in_array($type, ['topic', 'reply', 'repost', 'repost_reply', 'report', 'inbox'], true)
        || ($type==='inbox') !== ($action==='club.content.notifications_read')
        || !in_array($actorType, ['member', 'legacy_admin'], true)
        || (!is_int($actorId) && !is_string($actorId))
        || (!is_int($objectId) && !is_string($objectId))
        || preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $actorId) !== 1
        || preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $objectId) !== 1
        || ($actorType === 'legacy_admin') !== ($action === 'club.content.moderated')) {
        throw new InvalidArgumentException('社团审计事件无效。');
    }
    $admin = $actorType === 'legacy_admin';
    $detail = [];
    $providedDetail = is_array($event['detail'] ?? null) ? $event['detail'] : [];
    foreach (['actor_member_id', 'topic_id', 'repost_id', 'report_id'] as $key) {
        if (isset($providedDetail[$key]) && is_int($providedDetail[$key]) && $providedDetail[$key] > 0) {
            $detail[$key] = $providedDetail[$key];
        }
    }
    if (in_array($providedDetail['moderation_action'] ?? null, [
        'hide', 'restore', 'pin', 'unpin', 'feature', 'unfeature', 'resolve', 'dismiss',
    ], true)) {
        $detail['moderation_action'] = $providedDetail['moderation_action'];
    }
    if ($type==='inbox') {
        $changed=$providedDetail['changed'] ?? null;
        if (!is_int($changed) || $changed<1 || (string)($detail['actor_member_id'] ?? '')!==(string)$objectId) {
            throw new InvalidArgumentException('书友圈消息回执无效。');
        }
        $detail=['changed'=>$changed];
    }
    return [
        'actor_type' => $actorType,
        'actor_id' => (string) $actorId,
        'actor_label' => ($admin ? '旧后台账号#' : '会员#') . $actorId,
        'actor_roles' => [$admin ? 'legacy_admin' : 'member'],
        'action' => $action,
        'object_type' => 'club_' . $type,
        'object_id' => (string) $objectId,
        'object_label' => '社团对象#' . $objectId,
        'source' => $admin ? 'legacy_admin' : $source,
        'result' => 'success',
        'description' => $descriptions[$action],
        'before' => sh_club_audit_snapshot($event['before'] ?? null),
        'after' => sh_club_audit_snapshot($event['after'] ?? null),
        'detail' => $detail,
    ];
}

function sh_club_audit_snapshot(mixed $snapshot): array
{
    if (!is_array($snapshot)) {
        return [];
    }
    $safe = [];
    foreach (['status', 'report_status'] as $key) {
        if (isset($snapshot[$key]) && in_array($snapshot[$key], [
            'visible', 'hidden', 'deleted', 'open', 'resolved', 'dismissed',
        ], true)) {
            $safe[$key] = $snapshot[$key];
        }
    }
    if (isset($snapshot['version']) && is_int($snapshot['version']) && $snapshot['version'] > 0) {
        $safe['version'] = $snapshot['version'];
    }
    foreach (['is_pinned', 'is_featured'] as $key) {
        if (isset($snapshot[$key]) && in_array($snapshot[$key], [0, 1], true)) {
            $safe[$key] = $snapshot[$key];
        }
    }
    if (isset($snapshot['liked']) && is_bool($snapshot['liked'])) {
        $safe['liked'] = $snapshot['liked'];
    }
    return $safe;
}
