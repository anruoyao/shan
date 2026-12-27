<?php
declare(strict_types=1);

/** A new inbox row, not a read receipt. Only publish after its business write commits. */
final class ShAuthorNoticeReceipt
{
    private const LABELS = [
        'custom' => '站内信',
        'contract_start' => '签约邀请',
        'contract_approve' => '签约通过通知',
        'contract_reject' => '签约拒绝通知',
        'contract_cancel' => '取消签约通知',
        'placement' => '推荐位变更通知',
        'royalty' => '稿费结算通知',
        'monthly' => '月票通知',
        'recommend' => '推荐票通知',
        'urge' => '催更票通知',
        'tip' => '打赏通知',
        'review' => '书评通知',
        'paragraph' => '段评通知',
    ];

    public function __construct(
        private int $id,
        private string $kind,
        private int $authorUid,
        private int $bookId,
        private int $readerUcode = 0
    ) {
        if ($id < 1 || $authorUid <= 4 || !isset(self::LABELS[$kind])) {
            throw new InvalidArgumentException('站内信回执无效。');
        }
    }

    private function event(): array
    {
        return [
            'action' => $this->kind === 'custom' ? 'author.message.sent' : 'author.notice.' . $this->kind,
            'object_type' => 'author_notice', 'object_id' => (string) $this->id,
            'author_id' => (string) $this->authorUid, 'book_id' => $this->bookId ? (string) $this->bookId : '',
            'result' => 'success', 'description' => self::LABELS[$this->kind] . '已送达作者收件箱。',
        ];
    }

    /** Use the reauthorized operator, including when an editor first makes a review public. */
    public function adminEvent(array $current, string $operationId): array
    {
        return $this->event() + [
            'source' => 'admin_v2', 'actor_type' => 'admin', 'actor_id' => (string) $current['id'],
            'actor_label' => $current['display_name'], 'actor_roles' => $current['roles'],
            'detail' => ['operationId' => $operationId],
        ];
    }

    /** Independent legacy bridge. Never commit the caller's transaction or retry a payment/comment. */
    public function auditReader(object $business, bool $web): void
    {
        try {
            if ($this->readerUcode < 1 || $this->readerUcode === $this->authorUid || $this->bookId < 1
                || !in_array($this->kind, ['monthly','recommend','urge','tip','review','paragraph'], true)) {
                throw new LogicException('读者通知回执无效。');
            }
            $dsn = getenv('ADMIN_V2_AUDIT_DSN');
            $user = getenv('ADMIN_V2_AUDIT_DB_USER');
            if (!$dsn || !$user) throw new RuntimeException('未配置独立审计连接。');
            // The site driver may defer its outer transaction until shutdown. Do not claim delivery then.
            $mode = sh_author_notice_rows($business, 'SELECT @@SESSION.autocommit AS autocommit')[0] ?? [];
            if ((int) ($mode['autocommit'] ?? 0) !== 1 || ($business instanceof PDO && $business->inTransaction())) {
                throw new LogicException('通知事务尚未确认。');
            }
            require_once dirname(__DIR__) . '/admin-v2-api/src/Audit.php';
            $audit = new PDO($dsn, $user, (string) getenv('ADMIN_V2_AUDIT_DB_PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 1,
            ]);
            $audit->exec('SET SESSION innodb_lock_wait_timeout=1');
            (new \Shan\AdminV2\Audit($audit))->append($this->event() + [
                'source' => $web ? 'legacy_member_web' : 'legacy_member_app',
                'actor_type' => 'member', 'actor_id' => (string) $this->readerUcode,
                'actor_label' => '会员#' . $this->readerUcode, 'actor_roles' => ['member'],
            ], false);
        } catch (Throwable $error) {
            error_log('作者通知审计未确认，通知编号 ' . $this->id . '：' . get_class($error) . ' (' . $error->getCode() . ')');
        }
    }
}
