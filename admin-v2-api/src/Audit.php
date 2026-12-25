<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class Audit
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Append a tamper-evident event. Callers must provide a real, server-derived actor.
     * This method participates in an existing PDO transaction when one is active.
     * Legacy observers may disable header capture; scheduled jobs can also omit peer IP.
     */
    public function append(array $event, bool $captureRequestHeaders = true, bool $capturePeerAddress = true): int
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $chain = $this->db->query('SELECT last_hash FROM ay_v2_audit_chain WHERE id = 1 FOR UPDATE')->fetch();
            if (!$chain) {
                throw new \RuntimeException('审计链状态行缺失。');
            }
            $previousHash = (string) $chain['last_hash'];
            $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
            $eventId = bin2hex(random_bytes(16));
            $requestId = $captureRequestHeaders ? self::requestId() : bin2hex(random_bytes(16));
            $before = self::safeJson($event['before'] ?? null);
            $after = self::safeJson($event['after'] ?? null);
            $detail = self::safeJson($event['detail'] ?? []);
            $roles = self::safeJson($event['actor_roles'] ?? []);
            $fields = [
                'event_id' => $eventId,
                'occurred_at' => $occurredAt,
                'actor_type' => self::text($event['actor_type'] ?? 'system', 24),
                'actor_id' => self::text($event['actor_id'] ?? '', 64),
                'actor_label' => self::text($event['actor_label'] ?? '系统', 160),
                'actor_roles' => $roles,
                'action' => self::text($event['action'] ?? 'unknown', 100),
                'object_type' => self::text($event['object_type'] ?? '', 64),
                'object_id' => self::text($event['object_id'] ?? '', 100),
                'object_label' => self::text($event['object_label'] ?? '', 255),
                'author_id' => self::text($event['author_id'] ?? '', 100),
                'author_label' => self::text($event['author_label'] ?? '', 160),
                'book_id' => self::text($event['book_id'] ?? '', 100),
                'book_label' => self::text($event['book_label'] ?? '', 255),
                'source' => self::text($event['source'] ?? 'admin_v2', 32),
                'result' => self::text($event['result'] ?? 'success', 16),
                'description' => self::text($event['description'] ?? '', 1000),
                'before_json' => $before,
                'after_json' => $after,
                'detail_json' => $detail,
                'ip_address' => $capturePeerAddress ? self::clientIp() : '',
                'user_agent' => $captureRequestHeaders ? self::text($_SERVER['HTTP_USER_AGENT'] ?? '', 500) : '',
                'request_id' => $requestId,
                'previous_hash' => $previousHash,
            ];
            $canonical = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $eventHash = hash('sha256', $previousHash . "\n" . $canonical);
            $fields['event_hash'] = $eventHash;

            $columns = implode(', ', array_keys($fields));
            $placeholders = ':' . implode(', :', array_keys($fields));
            $insert = $this->db->prepare("INSERT INTO ay_v2_audit_events ($columns) VALUES ($placeholders)");
            $insert->execute($fields);
            $id = (int) $this->db->lastInsertId();
            $head = $this->db->prepare('UPDATE ay_v2_audit_chain SET last_event_id = :id, last_hash = :hash, updated_at = UTC_TIMESTAMP(6) WHERE id = 1');
            $head->execute(['id' => $id, 'hash' => $eventHash]);

            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private static function safeJson(mixed $value): string
    {
        $value = self::redact($value);
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return '{}';
        }
        if (strlen($encoded) > 65536) {
            return json_encode(['truncated' => true, 'sha256' => hash('sha256', $encoded), 'bytes' => strlen($encoded)], JSON_UNESCAPED_SLASHES);
        }
        return $encoded;
    }

    private static function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return '[已省略]';
        }
        if (!is_array($value)) {
            if (is_string($value) && strlen($value) > 2000) {
                return ['bytes' => strlen($value), 'sha256' => hash('sha256', $value), 'preview' => mb_substr($value, 0, 160, 'UTF-8') . '…'];
            }
            return $value;
        }
        $safe = [];
        foreach ($value as $key => $item) {
            $name = (string) $key;
            if (preg_match('/password|passwd|token|cookie|secret|captcha|verification|authorization|private.?key/i', $name)) {
                $safe[$key] = '[已脱敏]';
            } else {
                $safe[$key] = self::redact($item, $depth + 1);
            }
        }
        return $safe;
    }

    private static function text(mixed $value, int $max): string
    {
        $text = trim((string) $value);
        return mb_substr($text, 0, $max, 'UTF-8');
    }

    private static function requestId(): string
    {
        $incoming = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        return preg_match('/\A[a-zA-Z0-9_-]{8,32}\z/D', $incoming) ? $incoming : bin2hex(random_bytes(16));
    }

    private static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
}
