<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOException;

require_once dirname(__DIR__, 2) . '/include/author-notice-audit.php';

/** The caller owns the business transaction. Message text never enters the audit ledger. */
final class AuthorNotice
{
    public static function text(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]/u', $value)) {
            throw new HttpException(422, '请填写有效的站内信正文。');
        }
        $message = preg_replace('/^[\s\p{Cf}]+|[\s\p{Cf}]+$/u', '', str_replace(["\r\n", "\r"], "\n", $value));
        if (!preg_match('/[^\s\p{Cf}\p{Default_Ignorable_Code_Point}]/u', $message) || mb_strlen($message, 'UTF-8') > 2000) {
            throw new HttpException(422, '请填写 1 至 2000 字的站内信正文。');
        }
        return $message;
    }

    public static function send(PDO $db, array $current, int $authorUid, string $kind, string $operationId,
        string $body, int $bookId = 0, string $bookTitle = ''): ?\ShAuthorNoticeReceipt
    {
        if ($authorUid <= 4) return null; // System-owned works have no author inbox.
        if (!$db->inTransaction()) throw new \LogicException('Missing author notice transaction.');
        $sender = trim((string)($current['_legacy']['name'] ?? $current['username'] ?? ''));
        if ($sender === '') throw new HttpException(409, '请核对后台账号名称。');
        try {
            if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name='ay_author_notice' AND engine='InnoDB'")->fetchColumn()) {
                throw new HttpException(503, '站内信服务尚未就绪，未提交操作。');
            }
            $insert = $db->prepare('INSERT INTO ay_author_notice
                (author_uid,kind,book_id,book_title,sender_name,body,event_key,created_at)
                VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 8 HOUR)');
            $title = html_entity_decode($bookTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $insert->execute([$authorUid, $kind, $bookId, mb_substr($title, 0, 255), $sender, $body, 'v2:'.$operationId]);
            return new \ShAuthorNoticeReceipt((int) $db->lastInsertId(), $kind, $authorUid, $bookId);
        } catch (PDOException) {
            throw new HttpException(503, '站内信发送失败，未提交操作。');
        }
    }
}
