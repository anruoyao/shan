<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** Receives only server-issued page context. No client-supplied identity, book ID or clock. */
final class ReaderPulse
{
    public function __construct(private PDO $db, private string $key)
    {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('统计密钥未就绪。');
        }
    }

    public static function connect(): self
    {
        $dsn = (string) getenv('SH_PULSE_DSN');
        $user = (string) getenv('SH_PULSE_USER');
        if (getenv('SH_PULSE_ENABLED') !== '1' || !str_starts_with($dsn, 'mysql:') || $user === '') {
            throw new \RuntimeException('统计未启用。');
        }
        $db = new PDO($dsn, $user, (string) getenv('SH_PULSE_PASSWORD'), [
            PDO::ATTR_TIMEOUT => 1, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        $db->exec('SET SESSION innodb_lock_wait_timeout=1');
        return new self($db, (string) getenv('SH_PULSE_KEY'));
    }

    /** Context is constructed by a trusted Web or App adapter, never decoded from the event. */
    public function record(array $context, string $nonce, int $seq, int $seconds, int $now): bool
    {
        $surface = $context['surface'];
        $book = (int) $context['book'];
        $chapter = (int) $context['chapter'];
        $member = (int) $context['member'];
        $guest = (string) $context['guest'];
        if (!in_array($surface, ['pc','wap','app'], true) || $seq < 1 || $seq > 10000
            || $seconds < 0 || $seconds > 30 || $member < 0 || $book < 0 || $chapter < 0 || ($chapter && !$book)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $nonce) || (!$member && !preg_match('/\A[a-f0-9]{32}\z/D', $guest))
            || $now < $context['issued'] || $now - $context['issued'] > 14400) {
            return false;
        }
        $subject = hash_hmac('sha256', $member ? 'member:' . $member : 'guest:' . $guest, $this->key, true);
        $view = hash_hmac('sha256', 'view:' . $nonce, $this->key, true);
        $hint = $member ? substr((string) $member, -min(4, max(1, strlen((string) $member) - 2))) : '';
        $this->db->beginTransaction();
        try {
            $this->execute('INSERT IGNORE INTO ay_v2_pulse_live(subject_key) VALUES (?)', [$subject]);
            $live = $this->one('SELECT * FROM ay_v2_pulse_live WHERE subject_key=? FOR UPDATE', [$subject]);
            $minute = intdiv($now, 60);
            $requests = (int) $live['minute_id'] === $minute ? (int) $live['requests'] + 1 : 1;
            $page = $this->one('SELECT * FROM ay_v2_pulse_views WHERE view_key=? FOR UPDATE', [$view]);
            if ($requests > 40 || (int) $live['last_seen'] > $now || ($page && ($page['subject_key'] !== $subject
                || $seq <= (int) $page['sequence_no'] || $now - (int) $page['last_seen'] < 5))) {
                $this->db->rollBack();
                return false;
            }
            $visits = (int) !$page;
            $elapsed = $page ? $now - (int) $page['last_seen'] : 0;
            $credit = $chapter && $elapsed <= 45 ? min($seconds, $elapsed, $now - (int) $live['credited_until']) : 0;
            $this->execute('INSERT INTO ay_v2_pulse_views(view_key,subject_key,sequence_no,last_seen) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE sequence_no=?,last_seen=?', [$view, $subject, $seq, $now, $seq, $now]);
            $this->execute('UPDATE ay_v2_pulse_live SET last_seen=?,credited_until=?,minute_id=?,requests=? WHERE subject_key=?',
                [$now, $credit > 0 ? $now : $live['credited_until'], $minute, $requests, $subject]);
            $open = $read = $prior = 0;
            if ($book) {
                $target = [$subject, $book, $chapter];
                $previous = $this->one('SELECT * FROM ay_v2_pulse_titles WHERE subject_key=? AND book_id=? AND chapter_id=? FOR UPDATE', $target);
                $last = (int) ($previous['last_open'] ?? 0);
                $open = (int) ($visits && $now - $last >= 60);
                $prior = $previous && $now - $previous['last_seen'] < 1800 ? (int) $previous['session_seconds'] : 0;
                $read = (int) ($prior < 30 && $prior + $credit >= 30);
                $values = [$open ? $now : $last, $now, $prior + $credit];
                $this->execute('INSERT INTO ay_v2_pulse_titles(subject_key,book_id,chapter_id,last_open,last_seen,session_seconds)
                    VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE last_open=?,last_seen=?,session_seconds=?',
                    array_merge($target, $values, $values));
            }
            // Credit elapsed time to the hours actually read, even across Beijing midnight.
            $carry = max(0, $credit - ($now % 3600));
            if ($carry) {
                $this->aggregate($now - $credit, $surface, $subject, $hint, $book, [0,0,0,0,$carry,(int) ($prior + $carry >= 30)]);
            }
            $this->aggregate($now, $surface, $subject, $hint, $book, [$visits, $chapter ? 0 : $open, $chapter ? $open : 0,
                $read, $credit - $carry, (int) ($credit > 0 && $prior + $credit >= 30)]);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function aggregate(int $now, string $surface, string $subject, string $hint, int $book, array $deltas): void
    {
        $bucket = gmdate('Y-m-d H:00:00', $now + 28800);
        $this->execute('INSERT INTO ay_v2_pulse_hours
          (bucket,surface,subject_key,member_hint,book_id,last_seen,visits,book_opens,chapter_opens,effective_reads,seconds_read,engaged)
          VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE last_seen=GREATEST(last_seen,?),visits=visits+?,
          book_opens=book_opens+?,chapter_opens=chapter_opens+?,effective_reads=effective_reads+?,seconds_read=seconds_read+?,engaged=GREATEST(engaged,?)',
          array_merge([$bucket,$surface,$subject,$hint,$book,$now], $deltas, [$now], $deltas));
    }

    private function one(string $sql, array $params): array|false
    {
        return $this->execute($sql, $params)->fetch(PDO::FETCH_ASSOC);
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}
