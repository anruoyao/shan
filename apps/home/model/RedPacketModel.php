<?php
declare(strict_types=1);

namespace app\home\model;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** 书籍红包账本。使用同一主库连接完成余额、投票和红包操作。 */
final class RedPacketModel
{
    private const MAX_UINT32 = 4294967295;
    private const MAX_COUNT = 10000;
    private const MAX_AMOUNT = 1000000;
    private const MAX_REFUND_BATCH = 1000;
    private const VOTE_TYPES = ['recommend', 'urge'];
    private PDO $db;

    /** @var array<string,array{name:string,description:string,min_each:int,min_total:int}> */
    private const RULES = [
        'share' => [
            'name' => '分享红包',
            'description' => '发布本书公开荐书帖后可领取。',
            'min_each' => 5,
            'min_total' => 100,
        ],
        'normal' => [
            'name' => '普通红包',
            'description' => '所有登录用户均可领取。',
            'min_each' => 1,
            'min_total' => 50,
        ],
        'recommend' => [
            'name' => '推荐红包',
            'description' => '投一张本书推荐票后可领取。',
            'min_each' => 10,
            'min_total' => 100,
        ],
        'favorite' => [
            'name' => '收藏红包',
            'description' => '收藏本书后可领取。',
            'min_each' => 20,
            'min_total' => 100,
        ],
        'urge' => [
            'name' => '催更红包',
            'description' => '投一张本书推荐票后可领取。',
            'min_each' => 100,
            'min_total' => 500,
        ],
        'fan' => [
            'name' => '粉丝红包',
            'description' => '给本书打赏过金币后可领取。',
            'min_each' => 1,
            'min_total' => 50,
        ],
    ];

    public function __construct(PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db = $db;
    }

    /** @return array<string,array{name:string,description:string,min_each:int,min_total:int}> */
    public static function rules(): array
    {
        return self::RULES;
    }

    /** 只读探测，旧站点未执行迁移时关闭入口。退款不依赖作品和投票表。 */
    public function ready(): bool
    {
        try {
            $this->run('SELECT p.id,p.book_id,p.ucode,p.type,p.message,p.request_id,p.payload_hash,'
                . 'p.total_count,p.total_amount,p.fee,p.remaining_count,p.remaining_amount,p.refunded_amount,'
                . 'p.vote_after_id,p.created_at,p.expires_at,p.refunded_at,'
                . 'c.packet_id,c.ucode,c.amount,c.source_event_id,c.created_at,m.id,m.ucode,m.status,m.autologin,m.jinbi'
                . ' FROM ay_red_packet p,ay_red_packet_claim c,ay_member m LIMIT 0');
            return $this->transactionalTables(['ay_member', 'ay_red_packet', 'ay_red_packet_claim']);
        } catch (RedPacketException $error) {
            return false;
        }
    }

    private function transactionalTables(array $tables): bool
    {
        $row = $this->one("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()"
            . " AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB' AND TABLE_NAME IN (?,?,?)", $tables);
        return (int) $row['n'] === count($tables);
    }

    private function requireTicketTables(string $type): void
    {
        if (!in_array($type, self::VOTE_TYPES, true)) {
            return;
        }
        if (!$this->transactionalTables(['ay_score_ticket_lock', 'ay_score_ticket_member', 'ay_score_ticket_event'])) {
            throw new RedPacketException('推荐票服务暂不可用。', 503);
        }
        $this->run('SELECT l.ucode,l.updated_at,m.ucode,m.tickets_recommend,m.updated_at,e.id,e.ucode,'
            . 'e.request_id,e.action,e.payload_hash,e.ticket_type,e.book_id,e.score_delta,e.ticket_delta,e.created_at'
            . ' FROM ay_score_ticket_lock l,ay_score_ticket_member m,ay_score_ticket_event e LIMIT 0');
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input 原始 POST 字段
     * @return array{packet_id:int,fee:int,paid:int,balance:int}
     */
    public function send(array $user, array $input): array
    {
        $this->requireReady();
        $actor = $this->actor($user);
        $payload = $this->sendInput($input);
        $rule = self::RULES[$payload['type']];
        if ($payload['amount'] < $rule['min_total']) {
            throw new RedPacketException('红包总额不能低于' . $rule['min_total'] . '币。', 422);
        }
        if ($payload['amount'] < $payload['count'] * $rule['min_each']) {
            throw new RedPacketException('红包总额不足以保证每份最低金额。', 422);
        }
        $fee = intdiv($payload['amount'] + 4, 5);
        $paid = $payload['amount'] + $fee;
        $payloadHash = $this->payloadHash($payload);
        $this->requireTicketTables($payload['type']);
        // 仅探测本次发包依赖的旧表，避免扣款后才发现站点未安装对应功能。
        if ($payload['type'] === 'favorite') {
            $this->run('SELECT uid,id FROM ay_member_stow LIMIT 0');
        } elseif ($payload['type'] === 'fan') {
            $this->run('SELECT ucode,book_id,coins FROM ay_reader_tip_event LIMIT 0');
        }

        return $this->transaction(function () use ($actor, $payload, $payloadHash, $fee, $paid): array {
            // 同一会员的发包串行；加锁后才做第一次一致性读，避免锁不存在的幂等键。
            $balance = $this->lockWallet($actor);
            $previous = $this->one(
                'SELECT id,total_amount,fee,payload_hash'
                . ' FROM ay_red_packet WHERE ucode=? AND request_id=?',
                [$actor['ucode'], $payload['request_id']],
            );
            if ($previous !== null) {
                if (!hash_equals((string) $previous['payload_hash'], $payloadHash)) {
                    throw new RedPacketException('提交编号已用于其他红包。', 409);
                }
                return [
                    'packet_id' => (int) $previous['id'],
                    'fee' => (int) $previous['fee'],
                    'paid' => (int) $previous['total_amount'] + (int) $previous['fee'],
                    'balance' => $balance,
                ];
            }

            $this->requireBook($payload['book_id']);
            $debited = $this->run(
                'UPDATE ay_member SET jinbi=jinbi-? WHERE id=? AND ucode=? AND status=1 AND jinbi>=?',
                [$paid, $actor['id'], (string) $actor['ucode'], $paid],
            );
            if ($debited->rowCount() !== 1) {
                throw new RedPacketException('金币余额不足。', 409);
            }
            // 旧投票流水只精确到秒；在发包前取最新主键水位，排除同一秒的旧票。
            $voteAfter = 0;
            if (in_array($payload['type'], self::VOTE_TYPES, true)) {
                $latest = $this->one('SELECT id FROM ay_score_ticket_event ORDER BY id DESC LIMIT 1 FOR SHARE');
                $voteAfter = (int) ($latest['id'] ?? 0);
            }
            $this->run(
                'INSERT INTO ay_red_packet'
                . ' (book_id,ucode,type,message,request_id,payload_hash,total_count,total_amount,fee,'
                . 'remaining_count,remaining_amount,vote_after_id,created_at,expires_at)'
                . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP(6),TIMESTAMPADD(HOUR,48,CURRENT_TIMESTAMP(6)))',
                [
                    $payload['book_id'], $actor['ucode'], $payload['type'], $payload['message'],
                    $payload['request_id'], $payloadHash, $payload['count'], $payload['amount'], $fee,
                    $payload['count'], $payload['amount'], $voteAfter,
                ],
            );
            return [
                'packet_id' => $this->insertedId(),
                'fee' => $fee,
                'paid' => $paid,
                'balance' => $balance - $paid,
            ];
        });
    }

    /**
     * @param array<string,mixed> $user
     * @return array{amount:int,balance:int}
     */
    public function claim(array $user, int $packetId, bool $vote = false): array
    {
        $this->requireReady();
        $actor = $this->actor($user);
        if ($packetId < 1) {
            throw new RedPacketException('红包编号无效。', 422);
        }

        $type = $this->one('SELECT type FROM ay_red_packet WHERE id=?', [$packetId]);
        if ($type === null) {
            throw new RedPacketException('红包不存在。', 404);
        }
        $this->requireTicketTables($type['type']);
        return $this->transaction(function () use ($actor, $packetId, $vote, $type): array {
            $packet = $this->one(
                'SELECT id,book_id,type,vote_after_id,remaining_count,remaining_amount,'
                . 'created_at,refunded_at,(expires_at<=CURRENT_TIMESTAMP(6)) AS expired'
                . ' FROM ay_red_packet WHERE id=? FOR UPDATE',
                [$packetId],
            );
            if ($packet === null || $packet['type'] !== $type['type']) {
                throw new RedPacketException('红包不存在。', 404);
            }
            // 与既有兑换、打赏和投票保持相同锁序：票券互斥行在会员钱包之前。
            if (in_array($packet['type'], self::VOTE_TYPES, true)) {
                $this->run('INSERT INTO ay_score_ticket_lock (ucode,updated_at) VALUES (?,CURRENT_TIMESTAMP)'
                    . ' ON DUPLICATE KEY UPDATE updated_at=CURRENT_TIMESTAMP', [$actor['ucode']]);
            }
            $balance = $this->lockWallet($actor);
            $oldClaim = $this->one(
                'SELECT amount FROM ay_red_packet_claim WHERE packet_id=? AND ucode=?',
                [$packetId, $actor['ucode']],
            );
            if ($oldClaim !== null) {
                return ['amount' => (int) $oldClaim['amount'], 'balance' => $balance];
            }
            if ($packet['refunded_at'] !== null || (int) $packet['expired'] === 1) {
                throw new RedPacketException('红包已过期。', 410, null, 'expired');
            }
            if ((int) $packet['remaining_count'] < 1 || (int) $packet['remaining_amount'] < 1) {
                throw new RedPacketException('红包已领完。', 409, null, 'empty');
            }

            $this->requireBook((int) $packet['book_id']);
            $sourceEventId = $this->claimEligibility($packet, $actor, $vote);
            $minEach = self::RULES[(string) $packet['type']]['min_each'];
            $remainingCount = (int) $packet['remaining_count'];
            $remainingAmount = (int) $packet['remaining_amount'];
            if ($remainingAmount < $minEach * $remainingCount) {
                throw new RedPacketException('红包份额数据异常。', 503);
            }
            // 既给后续每份留足保底，也避免首位几乎拿走全部；最后一份结清本金。
            $max = min($remainingAmount - $minEach * ($remainingCount - 1), intdiv(2 * $remainingAmount, $remainingCount));
            $amount = $remainingCount === 1 ? $remainingAmount : random_int($minEach, $max);
            // 等待其他行锁可能跨过截止时间，扣减瞬间再次校验，过期则连同投票一起回滚。
            $updatedPacket = $this->run(
                'UPDATE ay_red_packet SET remaining_count=remaining_count-1,remaining_amount=remaining_amount-?'
                . ' WHERE id=? AND remaining_count>0 AND remaining_amount>=? AND expires_at>CURRENT_TIMESTAMP(6)',
                [$amount, $packetId, $amount],
            );
            if ($updatedPacket->rowCount() !== 1) {
                throw new RedPacketException('红包已过期。', 410, null, 'expired');
            }
            $this->run(
                'INSERT INTO ay_red_packet_claim (packet_id,ucode,amount,source_event_id,created_at)'
                . ' VALUES (?,?,?,?,CURRENT_TIMESTAMP(6))',
                [$packetId, $actor['ucode'], $amount, $sourceEventId],
            );
            $this->credit($actor, $amount);
            return ['amount' => $amount, 'balance' => $balance + $amount];
        });
    }

    /** 仅退到期未领本金；逐笔事务，已领取完或已退款的红包不占批次额度。 */
    public function refundExpired(int $limit = 100): int
    {
        $this->requireReady();
        if ($limit < 1 || $limit > self::MAX_REFUND_BATCH) {
            throw new RedPacketException('退款批次大小无效。', 422);
        }
        $rows = $this->run('SELECT id FROM ay_red_packet WHERE refunded_at IS NULL AND remaining_amount>0'
            . ' AND expires_at<=CURRENT_TIMESTAMP(6) ORDER BY expires_at,id LIMIT ?', [$limit])->fetchAll(PDO::FETCH_COLUMN);
        $refunded = 0;
        $failed = 0;
        foreach ($rows as $id) {
            try {
                $refunded += (int) $this->transaction(fn (): bool => $this->refundOne((int) $id));
            } catch (RedPacketException $error) {
                // 保留失败账本待重试，同批其他会员仍可退款；不输出账号、留言或底层异常。
                error_log('红包退款失败，红包编号：' . (int) $id);
                $failed++;
            }
        }
        if ($failed > 0) {
            throw new RedPacketException('本批有 ' . $failed . ' 笔红包退款失败，请检查后重试。', 503);
        }
        return $refunded;
    }

    private function refundOne(int $id): bool
    {
        $packet = $this->one(
            'SELECT ucode,remaining_amount FROM ay_red_packet WHERE id=? AND refunded_at IS NULL'
            . ' AND remaining_amount>0 AND expires_at<=CURRENT_TIMESTAMP(6) FOR UPDATE', [$id]
        );
        if ($packet === null) {
            return false;
        }
        $member = $this->one('SELECT id,ucode FROM ay_member WHERE ucode=? FOR UPDATE', [(string) $packet['ucode']]);
        if ($member === null) {
            throw new RedPacketException('发包账号不存在，无法退款。', 503);
        }
        $this->credit($member, (int) $packet['remaining_amount']);
        $this->run('UPDATE ay_red_packet SET refunded_amount=?,remaining_count=0,remaining_amount=0,'
            . 'refunded_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$packet['remaining_amount'], $id]);
        return true;
    }

    private function requireBook(int $bookId): void
    {
        if (!$this->one('SELECT id FROM ay_content WHERE id=? AND status=1 FOR SHARE', [$bookId])) {
            throw new RedPacketException('作品不存在。', 404);
        }
    }

    private function lockWallet(array $actor): int
    {
        $member = $this->one("SELECT jinbi FROM ay_member WHERE id=? AND ucode=? AND status=1"
            . " AND CAST(autologin AS BINARY) IN ('','0') FOR UPDATE", [$actor['id'], (string) $actor['ucode']]);
        if ($member === null) {
            throw new RedPacketException('请先登录。', 401);
        }
        return (int) $member['jinbi'];
    }

    /** 会员行已锁定；即使旧库未启用严格模式，也不允许余额被截断。 */
    private function credit(array $member, int $amount): void
    {
        $updated = $this->run('UPDATE ay_member SET jinbi=jinbi+? WHERE id=? AND ucode=? AND jinbi<=?',
            [$amount, $member['id'], (string) $member['ucode'], 2147483647 - $amount]);
        if ($updated->rowCount() !== 1) {
            throw new RedPacketException('金币入账暂时失败，请重试。', 503);
        }
    }

    /** @param array<string,mixed> $packet @param array{id:int,ucode:int} $actor */
    private function claimEligibility(array $packet, array $actor, bool $vote): ?int
    {
        $type = (string) $packet['type'];
        $bookId = (int) $packet['book_id'];
        $ucode = (int) $actor['ucode'];
        if ($type === 'normal') {
            return null;
        }
        if ($type === 'share') {
            $topic = $this->one(
                "SELECT t.id FROM ay_club_topic t
                 INNER JOIN ay_club_topic_book b ON b.topic_id=t.id AND b.book_id=?
                 WHERE t.type='recommendation' AND t.status='visible' AND t.author_id=?
                   AND t.created_at>? AND t.created_at<=CURRENT_TIMESTAMP(6) LIMIT 1",
                [$bookId, $actor['id'], (string) $packet['created_at']],
            );
            if ($topic === null) {
                throw new RedPacketException('请先发布本书公开荐书帖。', 412);
            }
            return null;
        }
        if ($type === 'favorite') {
            if ($this->one('SELECT id FROM ay_member_stow WHERE uid=? AND id=? LIMIT 1', [$ucode, $bookId]) === null) {
                throw new RedPacketException('收藏本书后才可领取。', 403);
            }
            return null;
        }
        if ($type === 'fan') {
            $tip = $this->one(
                'SELECT COALESCE(SUM(coins),0) AS total FROM ay_reader_tip_event WHERE ucode=? AND book_id=?',
                [$ucode, $bookId],
            );
            if ($tip === null || (int) $tip['total'] <= 0) {
                throw new RedPacketException('给本书打赏后才可领取。', 403);
            }
            return null;
        }
        if (in_array($type, self::VOTE_TYPES, true)) {
            // 该会员的票券锁已持有：无需对全书的历史投票范围加间隙锁。
            $event = $this->one(
                "SELECT e.id FROM ay_score_ticket_event e
                 WHERE e.ucode=? AND e.book_id=? AND e.action='vote' AND e.ticket_type='recommend'
                   AND e.id>? AND e.created_at>=? AND e.created_at<=CURRENT_TIMESTAMP
                   AND NOT EXISTS (SELECT 1 FROM ay_red_packet_claim c WHERE c.source_event_id=e.id)
                 ORDER BY e.id LIMIT 1",
                [$ucode, $bookId, $packet['vote_after_id'], substr($packet['created_at'], 0, 19)],
            );
            if ($event !== null) {
                return (int) $event['id'];
            }
            if (!$vote) {
                throw new RedPacketException('请先投一张本书推荐票。', 428);
            }
            return $this->consumeRecommendationTicket($ucode, $bookId);
        }
        throw new RedPacketException('红包类型无效。', 422);
    }

    /** 两类票包均扣一张推荐票，沿用站内投票流水格式，与领取同一事务。 */
    private function consumeRecommendationTicket(int $ucode, int $bookId): int
    {
        $consumed = $this->run(
            'UPDATE ay_score_ticket_member SET tickets_recommend=tickets_recommend-1,updated_at=CURRENT_TIMESTAMP'
            . ' WHERE ucode=? AND tickets_recommend>0',
            [$ucode],
        );
        if ($consumed->rowCount() !== 1) {
            throw new RedPacketException('推荐票不足。', 409);
        }
        $payloadHash = hash('sha256', json_encode(['vote', 'recommend', $bookId], JSON_UNESCAPED_SLASHES));
        $this->run(
            'INSERT INTO ay_score_ticket_event'
            . ' (ucode,request_id,action,payload_hash,ticket_type,book_id,score_delta,ticket_delta,created_at)'
            . " VALUES (?,?,'vote',?,'recommend',?,0,-1,CURRENT_TIMESTAMP)",
            [$ucode, bin2hex(random_bytes(16)), $payloadHash, $bookId],
        );
        return $this->insertedId();
    }

    /** @param array<string,mixed> $input @return array{book_id:int,type:string,count:int,amount:int,message:string,request_id:string} */
    private function sendInput(array $input): array
    {
        foreach (['book_id', 'type', 'count', 'amount', 'message', 'request_id'] as $name) {
            if (!array_key_exists($name, $input)) {
                throw new RedPacketException('缺少红包参数。', 422);
            }
        }
        $bookId = $this->rawInt($input['book_id'], '作品编号', 1, self::MAX_UINT32);
        $count = $this->rawInt($input['count'], '红包份数', 1, self::MAX_COUNT);
        $amount = $this->rawInt($input['amount'], '红包金额', 1, self::MAX_AMOUNT);
        $type = $input['type'];
        if (!is_string($type) || !isset(self::RULES[$type])) {
            throw new RedPacketException('红包类型无效。', 422);
        }
        $message = $input['message'];
        if (!is_string($message) || strlen($message) > 240 || !mb_check_encoding($message, 'UTF-8')
            || preg_match('/\p{Cc}/u', $message) === 1) {
            throw new RedPacketException('红包留言包含无效字符。', 422);
        }
        $message = trim($message);
        if (preg_match('/[^\s\p{Z}\p{Cf}]/u', $message) !== 1 || mb_strlen($message, 'UTF-8') > 60) {
            throw new RedPacketException('红包留言须为 1～60 字。', 422);
        }
        $requestId = $input['request_id'];
        if (!is_string($requestId) || preg_match('/\A[0-9a-f]{32}\z/D', $requestId) !== 1) {
            throw new RedPacketException('提交编号无效。', 422);
        }
        return [
            'book_id' => $bookId,
            'type' => $type,
            'count' => $count,
            'amount' => $amount,
            'message' => $message,
            'request_id' => $requestId,
        ];
    }

    /** @param array<string,mixed> $payload */
    private function payloadHash(array $payload): string
    {
        return hash('sha256', json_encode([
            $payload['book_id'], $payload['type'], $payload['count'], $payload['amount'], $payload['message'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string,mixed> $user @return array{id:int,ucode:int} */
    private function actor(array $user): array
    {
        $id = $this->scalarInt($user['id'] ?? null);
        $ucode = $this->scalarInt($user['ucode'] ?? null);
        if ($id < 1 || $id > self::MAX_UINT32 || $ucode < 1 || $ucode > self::MAX_UINT32) {
            throw new RedPacketException('请先登录。', 401);
        }
        return ['id' => $id, 'ucode' => $ucode];
    }

    private function requireReady(): void
    {
        if (!$this->ready()) {
            throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
        }
    }

    private function rawInt($value, string $label, int $min, int $max): int
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1) {
            throw new RedPacketException($label . '必须是整数。', 422);
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            throw new RedPacketException($label . '超出范围。', 422);
        }
        return (int) $number;
    }

    private function scalarInt($value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]*\z/D', $value) === 1) {
            $number = filter_var($value, FILTER_VALIDATE_INT);
            return $number === false ? 0 : (int) $number;
        }
        return 0;
    }

    private function insertedId(): int
    {
        $id = filter_var($this->db->lastInsertId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
        }
        return (int) $id;
    }

    /** @template T @param callable():T $operation @return T */
    private function transaction(callable $operation)
    {
        if ($this->db->inTransaction()) {
            throw new RedPacketException('红包事务状态异常。', 503);
        }
        $started = false;
        try {
            if (!$this->db->beginTransaction()) {
                throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
            }
            $started = true;
            $result = $operation();
            if (!$this->db->commit()) {
                throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
            }
            return $result;
        } catch (Throwable $error) {
            if ($started) {
                try {
                    if ($this->db->inTransaction() && !$this->db->rollBack()) {
                        throw new RedPacketException('红包操作未完成。', 503);
                    }
                } catch (PDOException $rollbackError) {
                    throw new RedPacketException('红包操作未完成。', 503, $rollbackError);
                }
            }
            throw $error instanceof RedPacketException ? $error
                : new RedPacketException('红包服务暂不可用，请稍后重试。', 503, $error);
        }
    }

    /** @param array<int,mixed> $params */
    private function one(string $sql, array $params = []): ?array
    {
        $rows = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);
        return $rows === false ? null : $rows;
    }

    /** @param array<int,mixed> $params */
    private function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $statement = $this->db->prepare($sql);
            if ($statement === false) {
                throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
            }
            foreach ($params as $index => $value) {
                $type = $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
                if (!$statement->bindValue($index + 1, $value, $type)) {
                    throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
                }
            }
            if (!$statement->execute()) {
                throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503);
            }
            return $statement;
        } catch (PDOException $error) {
            throw new RedPacketException('红包服务暂不可用，请稍后重试。', 503, $error);
        }
    }
}
