<?php
declare(strict_types=1);

require_once __DIR__ . '/public-profile.fun.php';
require_once __DIR__ . '/author-notice-audit.php';

/** Read from the same primary as the event, including a not-yet-committed comment. */
function sh_author_notice_rows(object $db, string $sql): array
{
    if ($db instanceof PDO) return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $result = $db->query($sql, 'master', null, true);
    if (!$result) throw new RuntimeException('Notice query failed.');
    try {
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally {
        $result->free();
    }
}

/** Reviews may be published, hidden and approved again. Their immutable source ID, not
 * a moderation operation ID, owns delivery. Never copy review text or login details. */
function sh_author_notice_reader(object $db, string $kind, int $bookId, int $readerUcode, string $eventKey,
    int $coins = 0, int $expectedAuthorUid = 0, bool $strict = false): ?ShAuthorNoticeReceipt
{
    $body = match ($kind) {
        'recommend' => '投了 1 张推荐票。',
        'monthly' => '投了 1 张月票。',
        'urge' => '投了 1 张催更票。',
        'tip' => $coins > 0 ? "打赏了 $coins 金币。" : '',
        'review' => '发表了一条新书评。',
        'paragraph' => '发表了一条新段评。',
        default => '',
    };
    if ($body === '' || $bookId <= 0 || $readerUcode <= 0 || !preg_match('/^[a-z0-9:]{1,96}$/D', $eventKey)) return null;
    try {
        $nickname = sh_public_nickname_sql('r');
        $book = sh_author_notice_rows($db, "SELECT b.uid, b.title, $nickname AS nickname FROM ay_content b
            JOIN ay_member r ON r.ucode=$readerUcode WHERE b.id=$bookId AND b.mcode=18 AND b.status=1
            AND b.uid>4 AND b.uid<>$readerUcode LIMIT 1")[0] ?? null;
        if (!$book || ($expectedAuthorUid && (int)$book['uid'] !== $expectedAuthorUid)) return null;
        $uid = (int)$book['uid'];
        $title = mb_substr(html_entity_decode((string)$book['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 255);
        $reader = mb_substr(sh_public_nickname($book['nickname']), 0, 255);
        // Old mysqli connections can still be utf8mb3. Hex literals carry only data, including emoji.
        $values = implode(',', array_map(static fn(string $s): string => "X'".bin2hex($s)."'",
            [$kind, $title, $reader, $body, $eventKey]));
        $sql = "INSERT IGNORE INTO ay_author_notice (author_uid,book_id,kind,book_title,sender_name,body,event_key,created_at)
            VALUES ($uid,$bookId,$values,UTC_TIMESTAMP()+INTERVAL 8 HOUR)";
        $inserted = $db instanceof PDO ? $db->exec($sql) : $db->amd($sql, null, true);
        if ($inserted !== 1) return null; // INSERT IGNORE on a previously delivered event has no new receipt.
        $noticeId = $db instanceof PDO ? $db->lastInsertId() : $db->insertId();
        return new ShAuthorNoticeReceipt((int) $noticeId, $kind, $uid, $bookId, $readerUcode);
    } catch (Throwable $e) {
        if ($strict) throw $e;
        // Legacy comment tables may be non-transactional. Never prompt a reader to post twice.
        error_log('Author notice unavailable: '.$kind.' '.get_class($e));
        return null;
    }
}
