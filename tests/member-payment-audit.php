<?php
declare(strict_types=1);

// Exercise the production epay_settle body with in-memory DB/function stubs only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class PaymentAuditFixtureResult
{
    private ?array $row;

    public function __construct(?array $row = null)
    {
        $this->row = $row;
    }

    public function fetch_assoc(): ?array
    {
        return $this->row;
    }
}

final class PaymentAuditFixtureDb
{
    public array $order;
    public array $member;
    public array $meta;
    public int $affected_rows = 0;
    public bool $transactionActive = false;
    public int $commitCount = 0;
    public int $rollbackCount = 0;
    public bool $failMemberWrite = false;
    private ?array $snapshot = null;

    public function __construct()
    {
        $this->order = [
            'idx' => 815,
            'uid' => 6001,
            'ding' => '20261225000000000001',
            'status' => 1,
            'pay' => '0',
            'lx' => 2,
            'je' => '10.00',
            'jb' => 100,
        ];
        $this->member = ['ucode' => 6001, 'jinbi' => 50, 'mka' => 0, 'mka_date' => '0,0'];
        $this->meta = [
            'trade_no' => null,
            'card_id' => 0,
            'card_days' => 0,
            'promotion_id' => 0,
            'referrer_uid' => 0,
            'reward' => 0,
        ];
    }

    public function begin(): void
    {
        if ($this->transactionActive) {
            throw new LogicException('Fixture transaction already active.');
        }
        $this->snapshot = [$this->order, $this->member, $this->meta];
        $this->transactionActive = true;
    }

    public function commit(): void
    {
        if (!$this->transactionActive) {
            throw new LogicException('Fixture commit without transaction.');
        }
        $this->snapshot = null;
        $this->transactionActive = false;
        $this->commitCount++;
    }

    public function rollback(): void
    {
        if ($this->transactionActive && $this->snapshot !== null) {
            [$this->order, $this->member, $this->meta] = $this->snapshot;
        }
        $this->snapshot = null;
        $this->transactionActive = false;
        $this->rollbackCount++;
    }
}

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "ok - {$message}\n";
};

function epay_amount_cents($amount): ?int
{
    if ((!is_string($amount) && !is_int($amount))
        || !preg_match('/\A([0-9]{0,8})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts)) {
        return null;
    }
    return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
}

function epay_order_number($number): bool
{
    return (is_string($number) || is_int($number)) && preg_match('/\A[0-9]{1,20}\z/', (string) $number) === 1;
}

function epay_db(): PaymentAuditFixtureDb
{
    return $GLOBALS['paymentAuditFixtureDb'];
}

function epay_require_transactional_tables($db): void
{
    if (!$db instanceof PaymentAuditFixtureDb) {
        throw new LogicException('Unexpected settlement fixture connection.');
    }
}

function epay_order($ding, $uid = 0, $lock = false): ?array
{
    $db = epay_db();
    if (!$lock || $ding !== $db->order['ding'] || ($uid && (int) $db->order['uid'] !== (int) $uid)) {
        return null;
    }
    return $db->order;
}

function epay_legacy_card($order): int
{
    return 0;
}

function epay_cards(): array
{
    return [];
}

function get_datetime(): string
{
    return '2030-01-01 00:00:00';
}

function epay_sql($db, string $sql): PaymentAuditFixtureResult
{
    if (!$db instanceof PaymentAuditFixtureDb) {
        throw new LogicException('Unexpected settlement fixture connection.');
    }
    if ($sql === 'START TRANSACTION') {
        $db->begin();
        return new PaymentAuditFixtureResult();
    }
    if ($sql === 'COMMIT') {
        $db->commit();
        return new PaymentAuditFixtureResult();
    }
    if ($sql === 'ROLLBACK') {
        $db->rollback();
        return new PaymentAuditFixtureResult();
    }
    if (str_starts_with($sql, 'SELECT trade_no,card_id,card_days,promotion_id,referrer_uid,reward FROM ay_epay_order')) {
        return new PaymentAuditFixtureResult($db->meta);
    }
    if (str_starts_with($sql, 'UPDATE ay_epay_order SET trade_no=')) {
        if (preg_match("/SET trade_no='([^']+)'/", $sql, $match) !== 1) {
            throw new LogicException('Could not read fixture gateway trace.');
        }
        $db->meta['trade_no'] = $match[1];
        $db->affected_rows = 1;
        return new PaymentAuditFixtureResult();
    }
    if (str_starts_with($sql, 'SELECT mka,mka_date FROM ay_member')) {
        return new PaymentAuditFixtureResult($db->member);
    }
    if (str_starts_with($sql, 'UPDATE ay_member SET jinbi=jinbi+')) {
        if ($db->failMemberWrite) {
            throw new RuntimeException('Synthetic member-write failure.', 9001);
        }
        if (preg_match('/jinbi=jinbi\+([0-9]+)/', $sql, $match) !== 1) {
            throw new LogicException('Could not read fixture credit.');
        }
        $db->member['jinbi'] += (int) $match[1];
        $db->affected_rows = 1;
        return new PaymentAuditFixtureResult();
    }
    if (str_starts_with($sql, "UPDATE ay_member_money SET status=1,pay='1'")) {
        $db->order['status'] = 1;
        $db->order['pay'] = '1';
        $db->affected_rows = 1;
        return new PaymentAuditFixtureResult();
    }
    throw new LogicException('Unexpected settlement SQL in fake fixture.');
}

function sh_member_payment_audit_record_order_paid(int $memberUcode, int $orderId): bool
{
    $db = epay_db();
    $GLOBALS['paymentAuditCalls'][] = [
        'member_ucode' => $memberUcode,
        'order_id' => $orderId,
        'after_commit' => !$db->transactionActive && $db->commitCount > 0,
    ];
    return $GLOBALS['paymentAuditReturn'];
}

$root = dirname(__DIR__);
$ordersSource = file_get_contents($root . '/pay/epay/orders.php');
if (!is_string($ordersSource)
    || preg_match('/^function epay_settle\(\$payment\)\s*\n\{.*?^\}/ms', $ordersSource, $match) !== 1) {
    throw new RuntimeException('Could not extract the production epay_settle function body.');
}
eval($match[0]);

$pay_appid = '123';
$payment = [
    'pid' => '123',
    'out_trade_no' => '20261225000000000001',
    'trade_no' => 'fixture-trace-01',
    'money' => '10.00',
    'type' => 'alipay',
    'trade_status' => 'TRADE_SUCCESS',
];

$paymentAuditFixtureDb = new PaymentAuditFixtureDb();
$paymentAuditCalls = [];
$paymentAuditReturn = false; // A best-effort audit failure must not change payment success.
$first = epay_settle($payment);
$check($first === 'paid', 'First confirmed payment settles successfully when the audit helper returns false.');
$check(
    $paymentAuditFixtureDb->member['jinbi'] === 150
        && $paymentAuditFixtureDb->order['pay'] === '1'
        && $paymentAuditFixtureDb->commitCount === 1
        && $paymentAuditFixtureDb->rollbackCount === 0,
    'First settlement commits the balance and order state before auditing.'
);
$check(
    count($paymentAuditCalls) === 1
        && $paymentAuditCalls[0] === ['member_ucode' => 6001, 'order_id' => 815, 'after_commit' => true],
    'First settlement emits exactly one audit call with safe internal IDs after commit.'
);

$replay = epay_settle($payment);
$check($replay === 'paid', 'Paid replay retains the existing provider success response.');
$check(
    $paymentAuditFixtureDb->member['jinbi'] === 150
        && $paymentAuditFixtureDb->commitCount === 2
        && count($paymentAuditCalls) === 1,
    'Paid replay performs no second credit and emits no second success audit.'
);

$paymentAuditFixtureDb = new PaymentAuditFixtureDb();
$paymentAuditFixtureDb->failMemberWrite = true;
$paymentAuditCalls = [];
$paymentAuditReturn = true;
$failed = false;
try {
    epay_settle($payment);
} catch (RuntimeException $error) {
    $failed = $error->getCode() === 9001;
}
$check($failed, 'Synthetic transaction write failure remains an error.');
$check(
    $paymentAuditFixtureDb->member['jinbi'] === 50
        && $paymentAuditFixtureDb->order['pay'] === '0'
        && $paymentAuditFixtureDb->meta['trade_no'] === null
        && $paymentAuditFixtureDb->commitCount === 0
        && $paymentAuditFixtureDb->rollbackCount === 1
        && $paymentAuditCalls === [],
    'Failed settlement rolls back all fixture state and never invokes the success audit.'
);

fwrite(STDOUT, "PASS: member payment audit settlement fixture\n");
