<?php
declare(strict_types=1);

namespace core\basic {
    class Model
    {
        public static $insertResult = true;
        public static $insertId = 0;
        public static $lastTable = '';
        public static $lastData = [];
        public static $insertCount = 0;

        final public function table($table)
        {
            self::$lastTable = $table;
            return $this;
        }

        final public function insert(array $data = [], $batch = true)
        {
            self::$lastData = $data;
            self::$insertCount++;
            return self::$insertResult;
        }

        final public function insertGetId(array $data = [], $batch = true)
        {
            if ($this->insert($data, $batch)) {
                return self::$insertId;
            }
            return false;
        }
    }
}

namespace {
    use app\home\model\MemberModel;
    use core\basic\Model as StubModel;

    final class MemberRegistrationAuditFakeResult
    {
        public $row;
        public $freed = false;

        public function __construct($row)
        {
            $this->row = $row;
        }

        public function fetch_assoc()
        {
            return $this->row;
        }

        public function free(): void
        {
            $this->freed = true;
        }
    }

    final class MemberRegistrationAuditFakeDsql
    {
        public $row;
        public $mode;
        public $calls = [];
        public $lastResult = null;

        public function __construct($row, string $mode)
        {
            $this->row = $row;
            $this->mode = $mode;
        }

        public function query($sql, $type, $dbname, $throwOnWriteError)
        {
            $this->calls[] = [
                'sql' => $sql,
                'type' => $type,
                'dbname' => $dbname,
                'throw' => $throwOnWriteError,
            ];
            if ($this->mode === 'throw') {
                throw new RuntimeException('synthetic primary read failure');
            }
            if ($this->mode === 'false') {
                return false;
            }
            $this->lastResult = new MemberRegistrationAuditFakeResult($this->row);
            return $this->lastResult;
        }
    }

    function sh_member_auth_audit_append($source, $action, $result, $memberId = 0, $ucode = 0, array $detail = []): bool
    {
        $GLOBALS['memberRegistrationAuditEvents'][] = [
            'source' => $source,
            'action' => $action,
            'result' => $result,
            'member_id' => $memberId,
            'ucode' => $ucode,
            'detail' => $detail,
        ];
        return true;
    }

    function memberRegistrationAuditTokenText($token): string
    {
        return is_array($token) ? $token[1] : $token;
    }

    function memberRegistrationAuditNextSignificant(array $tokens, int $index): int
    {
        while ($index < count($tokens)) {
            $token = $tokens[$index];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $index++;
                continue;
            }
            break;
        }
        return $index;
    }

    function memberRegistrationAuditMatchingBrace(array $tokens, int $openIndex): int
    {
        $depth = 0;
        for ($index = $openIndex; $index < count($tokens); $index++) {
            $text = memberRegistrationAuditTokenText($tokens[$index]);
            if ($text === '{') {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    return $index;
                }
            }
        }
        throw new RuntimeException('Could not find the registration audit branch closing brace.');
    }

    function memberRegistrationAuditExtractCreatedIdBranch(string $source): string
    {
        $tokens = token_get_all($source, TOKEN_PARSE);
        foreach ($tokens as $start => $token) {
            if (!is_array($token) || $token[0] !== T_IF) {
                continue;
            }
            $conditionOpen = memberRegistrationAuditNextSignificant($tokens, $start + 1);
            if (memberRegistrationAuditTokenText($tokens[$conditionOpen]) !== '(') {
                continue;
            }

            $condition = '';
            $depth = 0;
            $conditionEnd = false;
            for ($index = $conditionOpen; $index < count($tokens); $index++) {
                $current = $tokens[$index];
                $text = memberRegistrationAuditTokenText($current);
                if (!(is_array($current) && in_array($current[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                    $condition .= $text;
                }
                if ($text === '(') {
                    $depth++;
                } elseif ($text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $conditionEnd = $index;
                        break;
                    }
                }
            }
            if ($condition !== '($createdMemberId>0)' || $conditionEnd === false) {
                continue;
            }

            $bodyOpen = memberRegistrationAuditNextSignificant($tokens, $conditionEnd + 1);
            if (memberRegistrationAuditTokenText($tokens[$bodyOpen]) !== '{') {
                continue;
            }
            $end = memberRegistrationAuditMatchingBrace($tokens, $bodyOpen);
            $elseToken = memberRegistrationAuditNextSignificant($tokens, $end + 1);
            if (is_array($tokens[$elseToken]) && $tokens[$elseToken][0] === T_ELSE) {
                $elseBody = memberRegistrationAuditNextSignificant($tokens, $elseToken + 1);
                if (memberRegistrationAuditTokenText($tokens[$elseBody]) !== '{') {
                    throw new RuntimeException('Registration audit else branch is not a block.');
                }
                $end = memberRegistrationAuditMatchingBrace($tokens, $elseBody);
            }

            $branch = '';
            for ($index = $start; $index <= $end; $index++) {
                $branch .= memberRegistrationAuditTokenText($tokens[$index]);
            }
            return $branch;
        }
        throw new RuntimeException('Could not extract the real created-member-ID audit branch.');
    }

    function memberRegistrationAuditEvaluateBranch(string $branch, int $createdMemberId, $row, string $mode = 'row', int $legacyStatus = 1): array
    {
        $dsql = new MemberRegistrationAuditFakeDsql($row, $mode);
        $GLOBALS['memberRegistrationAuditEvents'] = [];
        $ucode = 1900000001;
        $status = $legacyStatus;
        $data = [
            'ucode' => '1900000001',
            'status' => (string) $legacyStatus,
            'nickname' => 'synthetic-only',
            'password' => 'must-not-be-audit-input',
        ];
        $previousErrorLog = ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            eval($branch);
        } finally {
            if (is_string($previousErrorLog)) {
                ini_set('error_log', $previousErrorLog);
            }
        }
        return [
            'events' => $GLOBALS['memberRegistrationAuditEvents'],
            'queries' => $dsql->calls,
            'result_freed' => $dsql->lastResult instanceof MemberRegistrationAuditFakeResult && $dsql->lastResult->freed,
        ];
    }

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    $root = dirname(__DIR__);
    require $root . '/apps/home/model/MemberModel.php';

    $check = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
        fwrite(STDOUT, "ok - {$message}\n");
    };

    $memberModel = new MemberModel();
    $extendedRegistrationData = [
        'ucode' => '1900000042',
        'status' => '0',
        'nickname' => 'synthetic-registration',
        'password' => 'synthetic-hash-only',
        'custom_field' => 'synthetic-extension-value',
    ];

    StubModel::$insertResult = true;
    StubModel::$insertId = 731004;
    StubModel::$insertCount = 0;
    $legacyResult = $memberModel->register($extendedRegistrationData);
    $check(
        $legacyResult === true && StubModel::$lastTable === 'ay_member'
            && StubModel::$lastData === $extendedRegistrationData && StubModel::$insertCount === 1,
        'Legacy one-argument registration retains boolean success and inserts the final extended data once.'
    );

    StubModel::$insertResult = true;
    StubModel::$insertId = 731005;
    $createdMemberId = 999999;
    $insertResult = $memberModel->register($extendedRegistrationData, $createdMemberId);
    $check(
        $insertResult === true && $createdMemberId === 731005,
        'Successful registration returns the real insertGetId value through the optional by-reference output.'
    );

    StubModel::$insertResult = false;
    StubModel::$insertId = 731006;
    $createdMemberId = 999999;
    $insertResult = $memberModel->register($extendedRegistrationData, $createdMemberId);
    $check(
        $insertResult === false && $createdMemberId === 0,
        'Failed registration preserves false and clears any stale created ID.'
    );

    StubModel::$insertResult = true;
    StubModel::$insertId = 0;
    $createdMemberId = 999999;
    $insertResult = $memberModel->register($extendedRegistrationData, $createdMemberId);
    $check(
        $insertResult === true && $createdMemberId === 0,
        'Successful insertion without a usable generated ID preserves success but never guesses an ID.'
    );

    $controllerSource = file_get_contents($root . '/apps/home/controller/MemberController.php');
    $check(is_string($controllerSource), 'Web member controller source is available for DB-free contract checks.');
    $registerStart = strpos($controllerSource, 'public function register()');
    $registerEnd = strpos($controllerSource, '// 个人中心（读者）', $registerStart === false ? 0 : $registerStart);
    $registerBlock = $registerStart !== false && $registerEnd !== false
        ? substr($controllerSource, $registerStart, $registerEnd - $registerStart)
        : '';

    $insertCall = strpos($registerBlock, '$this->model->register($data, $createdMemberId)');
    $idGuard = strpos($registerBlock, 'if ($createdMemberId > 0)');
    $validdateUpdate = strpos($registerBlock, '$dsql->amd("update ay_member set validdate=');
    $identityRead = strpos(
        $registerBlock,
        "'select id,ucode,status from ay_member where id=' . (int) \$createdMemberId . ' limit 1'"
    );
    $auditCallStart = strpos($registerBlock, 'sh_member_auth_audit_append(');
    $auditCallEnd = $auditCallStart === false ? false : strpos($registerBlock, ');', $auditCallStart);
    $successResponse = $auditCallEnd === false ? false : strpos($registerBlock, 'success($x,$url,3);', $auditCallEnd);
    $check(
        $insertCall !== false && $idGuard !== false && $validdateUpdate !== false
            && $identityRead !== false && $auditCallStart !== false && $auditCallEnd !== false
            && $successResponse !== false && $insertCall < $validdateUpdate && $validdateUpdate < $idGuard
            && $idGuard < $identityRead && $identityRead < $auditCallStart && $auditCallStart < $successResponse,
        'Registration audit follows a successful insert and validdate update, reads by the real inserted ID, and precedes the existing success response.'
    );

    $auditCall = substr($registerBlock, $auditCallStart, $auditCallEnd - $auditCallStart + 2);
    $failedBranch = strpos($registerBlock, '会员注册失败！', $auditCallEnd);
    $check(
        strpos($auditCall, "'legacy_member_web'") !== false
            && strpos($auditCall, "'member.registered'") !== false
            && strpos($auditCall, "'success'") !== false
            && strpos($auditCall, '$insertedId') !== false
            && strpos($auditCall, '$insertedUcode') !== false
            && strpos($auditCall, "'approval_pending'") !== false
            && strpos($auditCall, '$insertedStatus') !== false
            && !preg_match('/\$(?:data|ucode|status|username|nickname|password|rpassword|useremail|usermobile)\b/', $auditCall)
            && $failedBranch !== false && strpos($registerBlock, "'member.registered'", $failedBranch) === false,
        'Registration audit uses only the fetched persisted ID, ucode, and status; failure and submitted PII are excluded.'
    );
    $check(
        strpos($registerBlock, 'catch (\\Throwable $exception)') !== false
            && strpos($registerBlock, "error_log('会员注册审计身份读取失败。');") !== false,
        'Identity lookup failures use a fixed diagnostic and leave the registration response path intact.'
    );

    $identityBranch = memberRegistrationAuditExtractCreatedIdBranch($controllerSource);
    $check(
        strpos($identityBranch, 'select id,ucode,status from ay_member where id=') !== false
            && strpos($identityBranch, "'master'") !== false
            && strpos($identityBranch, 'sh_member_auth_audit_append(') !== false,
        'Executable fixture extracts the complete created-ID branch from the real controller tokens.'
    );

    $pendingResult = memberRegistrationAuditEvaluateBranch(
        $identityBranch,
        840001,
        ['id' => '840001', 'ucode' => '1900000084', 'status' => '0'],
        'row',
        1
    );
    $pendingQuery = $pendingResult['queries'][0] ?? [];
    $pendingEvent = $pendingResult['events'][0] ?? [];
    $check(
        count($pendingResult['events']) === 1
            && ($pendingEvent['source'] ?? null) === 'legacy_member_web'
            && ($pendingEvent['action'] ?? null) === 'member.registered'
            && ($pendingEvent['result'] ?? null) === 'success'
            && ($pendingEvent['member_id'] ?? null) === 840001
            && ($pendingEvent['ucode'] ?? null) === 1900000084
            && ($pendingEvent['detail'] ?? null) === ['approval_pending' => true],
        'Pending registration audits the fetched primary row, not extension-overridable local ucode/status or submitted PII.'
    );
    $check(
        ($pendingQuery['sql'] ?? null) === 'select id,ucode,status from ay_member where id=840001 limit 1'
            && ($pendingQuery['type'] ?? null) === 'master'
            && array_key_exists('dbname', $pendingQuery) && $pendingQuery['dbname'] === null
            && ($pendingQuery['throw'] ?? null) === true && $pendingResult['result_freed'],
        'Primary identity query is keyed by the returned insert ID and frees the result.'
    );

    $activeResult = memberRegistrationAuditEvaluateBranch(
        $identityBranch,
        840002,
        ['id' => '840002', 'ucode' => '1900000085', 'status' => '1'],
        'row',
        0
    );
    $activeEvent = $activeResult['events'][0] ?? [];
    $check(
        count($activeResult['events']) === 1
            && ($activeEvent['member_id'] ?? null) === 840002
            && ($activeEvent['ucode'] ?? null) === 1900000085
            && ($activeEvent['detail'] ?? null) === ['approval_pending' => false],
        'Active registration derives approval_pending=false from the persisted status.'
    );

    $noIdResult = memberRegistrationAuditEvaluateBranch($identityBranch, 0, null);
    $check(
        $noIdResult['events'] === [] && $noIdResult['queries'] === [],
        'A successful insert without an ID does not query a guessed row or emit a registration event.'
    );

    $mismatchResult = memberRegistrationAuditEvaluateBranch(
        $identityBranch,
        840003,
        ['id' => '840004', 'ucode' => '1900000086', 'status' => '0']
    );
    $check(
        $mismatchResult['events'] === [] && $mismatchResult['result_freed'],
        'A primary-row ID mismatch is rejected without appending an event.'
    );

    $zeroUcodeResult = memberRegistrationAuditEvaluateBranch(
        $identityBranch,
        840005,
        ['id' => '840005', 'ucode' => '0', 'status' => '0']
    );
    $check(
        $zeroUcodeResult['events'] === [] && $zeroUcodeResult['result_freed'],
        'A fetched row without a positive ucode is rejected without appending an event.'
    );

    $masterFailureResult = memberRegistrationAuditEvaluateBranch($identityBranch, 840006, null, 'false');
    $check(
        $masterFailureResult['events'] === [] && count($masterFailureResult['queries']) === 1,
        'A failed master query does not fabricate a registration event.'
    );

    $exceptionResult = memberRegistrationAuditEvaluateBranch($identityBranch, 840007, null, 'throw');
    $check(
        $exceptionResult['events'] === [] && count($exceptionResult['queries']) === 1,
        'A thrown primary-read exception is contained and does not fabricate a registration event.'
    );

    fwrite(STDOUT, "PASS: member registration audit DB-free checks\n");
}
