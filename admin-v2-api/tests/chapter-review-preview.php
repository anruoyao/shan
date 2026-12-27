<?php
declare(strict_types=1);

use Shan\AdminV2\Audit;
use Shan\AdminV2\LegacyReadModel;
use Shan\AdminV2\Rbac;

const REVIEW_PREVIEW_ENDPOINT = 'mysql:host=127.0.0.1;port=13306;dbname=';
const REVIEW_PREVIEW_DSN = REVIEW_PREVIEW_ENDPOINT . 'shan_admin_v2_test;charset=utf8mb4';
const REVIEW_PREVIEW_PERMISSIONS = ['books.read', 'chapters.read', 'chapters.review.read'];

// Use only the opted-in Compose fixture; no .env or inherited legacy connection is loaded.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}
if (getenv('ADMIN_V2_ALLOW_ISOLATED_TEST') !== 'shan_admin_v2_test'
    || getenv('ADMIN_V2_DSN') !== REVIEW_PREVIEW_DSN) {
    fwrite(STDERR, "FAIL isolation guard: exact localhost:13306 test DSN and explicit opt-in are required.\n");
    exit(2);
}
$appUser = (string) getenv('ADMIN_V2_DB_USER');
$appPassword = (string) getenv('ADMIN_V2_DB_PASSWORD');
$rootPassword = (string) getenv('MYSQL_ROOT_PASSWORD');
if (preg_match('/\Ashan_[a-z0-9_]{1,25}\z/D', $appUser) !== 1
    || in_array($appUser, ['shan_v2_archivist', 'shan_legacy_audit'], true)
    || $appPassword === '' || $rootPassword === '' || $appPassword === $rootPassword) {
    fwrite(STDERR, "FAIL isolated credential guard.\n");
    exit(2);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');

final class ReviewPreviewFixtureFailure extends RuntimeException
{
}

function reviewPreviewCheck(bool $ok, string $stage): void
{
    if (!$ok) {
        throw new ReviewPreviewFixtureFailure($stage);
    }
}

function reviewPreviewConnect(string $dsn, string $user, string $password): PDO
{
    return new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

function reviewPreviewRequest(
    array $environment,
    string $bookId,
    string $chapterId,
    int $expectedStatus,
    string $stage,
    string $token = '',
    string $method = 'GET'
): array {
    // Exercise the production entry point without opening a listening socket or exposing a token in argv.
    $bootstrap = <<<'PHP'
        $_SERVER = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
        $_GET = [];
        register_shutdown_function(static function (): void { echo "\n", http_response_code(); });
        require 'public/index.php';
        PHP;
    $request = json_encode([
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => "/api/v2/admin/books/$bookId/chapters/$chapterId/review-preview",
        'HTTP_AUTHORIZATION' => $token === '' ? '' : 'Bearer ' . $token,
        'HTTP_X_REQUEST_ID' => bin2hex(random_bytes(16)),
        'HTTP_USER_AGENT' => 'Isolated chapter review preview test',
        'REMOTE_ADDR' => '127.0.0.1',
    ], JSON_THROW_ON_ERROR);
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'date.timezone=UTC', '-r', $bootstrap],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        dirname(__DIR__),
        $environment // Explicit six-key allowlist below; no root, archive or legacy writer credentials.
    );
    reviewPreviewCheck(is_resource($process), $stage . ': start route process');
    $written = fwrite($pipes[0], $request);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    reviewPreviewCheck($written === strlen($request) && is_string($output) && $exitCode === 0, $stage . ': route process');
    $separator = strrpos($output, "\n");
    reviewPreviewCheck($separator !== false, $stage . ': HTTP status missing');
    $status = substr($output, $separator + 1);
    if ($status !== (string) $expectedStatus) {
        $safeStatus = preg_match('/\A[1-5][0-9]{2}\z/D', $status) === 1 ? $status : 'missing';
        throw new ReviewPreviewFixtureFailure($stage . ": expected HTTP $expectedStatus, got $safeStatus");
    }
    $response = json_decode(substr($output, 0, $separator), true, 32);
    reviewPreviewCheck(is_array($response) && ($response['code'] ?? null) === $expectedStatus
        && is_string($response['msg'] ?? null) && array_key_exists('data', $response)
        && ($expectedStatus === 200 ? is_array($response['data']) : $response['data'] === null), $stage . ': JSON envelope');
    return $response;
}

function reviewPreviewPayload(
    array $data,
    string $stage,
    string $bookId,
    string $chapterId,
    ?int $status,
    ?int $expectedStatus,
    bool $hasAppointment,
    ?string $latest,
    string $evaluatedAt
): void {
    $expected = [
        'bookId' => $bookId, 'chapterId' => $chapterId, 'status' => $status, 'expectedStatus' => $expectedStatus,
        'hasAppointment' => $hasAppointment, 'latestAppointmentAt' => $latest === null ? null : str_replace(' ', 'T', $latest) . '+08:00',
        'evaluatedAt' => $evaluatedAt,
    ];
    ksort($data);
    ksort($expected);
    reviewPreviewCheck($data === $expected, $stage . ': exact preview projection/values');
}

function reviewPreviewSnapshot(PDO $fixture): array
{
    return [
        $fixture->query('SELECT * FROM ay_content ORDER BY id')->fetchAll(),
        $fixture->query('SELECT * FROM ay_article ORDER BY xid')->fetchAll(),
        $fixture->query('SELECT * FROM ay_member_add_update ORDER BY queue_id')->fetchAll(),
    ];
}

function reviewPreviewCleanup(PDO $root, array $userIds, array $roleIds): void
{
    // Only the inserted fixture identities; access.denied audit events remain append-only.
    $root->beginTransaction();
    try {
        foreach ([
            [$userIds, ['ay_v2_tokens' => 'user_id', 'ay_v2_user_roles' => 'user_id', 'ay_v2_users' => 'id']],
            [$roleIds, ['ay_v2_role_permissions' => 'role_id', 'ay_v2_role_scopes' => 'role_id', 'ay_v2_roles' => 'id']],
        ] as [$ids, $tableKeys]) {
            if ($ids !== []) {
                $holders = implode(',', array_fill(0, count($ids), '?'));
                foreach ($tableKeys as $table => $column) {
                    $root->prepare("DELETE FROM $table WHERE $column IN ($holders)")->execute(array_values($ids));
                }
            }
        }
        $root->commit();
    } finally {
        if ($root->inTransaction()) {
            $root->rollBack();
        }
    }
}

$stage = 'isolated DB connections';
$failures = [];
$root = null;
$createdSchema = null;
$createdAccount = null;
$userIds = $roleIds = [];
try {
    require dirname(__DIR__) . '/src/HttpException.php';
    require dirname(__DIR__) . '/src/Audit.php';
    require dirname(__DIR__) . '/src/Rbac.php';
    require dirname(__DIR__) . '/src/LegacyReadModel.php';
    $db = reviewPreviewConnect(REVIEW_PREVIEW_DSN, $appUser, $appPassword);
    $root = reviewPreviewConnect(REVIEW_PREVIEW_DSN, 'root', $rootPassword);
    $permissionQuery = $db->prepare('SELECT COUNT(*) FROM ay_v2_permissions WHERE code IN (?, ?, ?)');
    $permissionQuery->execute(REVIEW_PREVIEW_PERMISSIONS);
    reviewPreviewCheck((int) $permissionQuery->fetchColumn() === 3, 'apply the isolated chapter read and review permission migrations');

    $stage = 'create synthetic legacy schema and reader';
    $suffix = bin2hex(random_bytes(10));
    $schema = 'shan_admin_v2_test_preview_' . $suffix;
    $reader = 'sr_preview_' . $suffix;
    $readerPassword = bin2hex(random_bytes(24));
    $host = $root->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    reviewPreviewCheck($host === 'localhost' || (is_string($host) && filter_var($host, FILTER_VALIDATE_IP) !== false),
        'isolated MySQL peer host');
    // Schema/account names have fixed prefixes plus hex; the host is an observed IP or localhost, never '%'.
    $account = "'$reader'@'$host'";
    $legacyDsn = REVIEW_PREVIEW_ENDPOINT . $schema . ';charset=utf8mb4';
    $root->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
    $createdSchema = $schema;
    $fixture = reviewPreviewConnect($legacyDsn, 'root', $rootPassword);
    $fixture->exec('CREATE TABLE ay_content (id BIGINT UNSIGNED PRIMARY KEY, uid BIGINT UNSIGNED NOT NULL,
        mcode TINYINT UNSIGNED NOT NULL DEFAULT 18, author VARCHAR(80)) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE ay_article (xid BIGINT UNSIGNED PRIMARY KEY, id BIGINT UNSIGNED NOT NULL,
        status TINYINT NULL, body TEXT, INDEX (id, xid)) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE ay_member_add_update (queue_id INT AUTO_INCREMENT PRIMARY KEY, xid BIGINT UNSIGNED NOT NULL,
        update_time DATETIME NOT NULL, INDEX ix_preview_queue_xid (xid, update_time)) ENGINE=InnoDB');
    $root->exec("CREATE USER $account IDENTIFIED BY '$readerPassword'");
    $createdAccount = $account;
    $root->exec("GRANT SELECT (id, uid, mcode) ON `$schema`.ay_content TO $account");
    $root->exec("GRANT SELECT (id, xid, status) ON `$schema`.ay_article TO $account");
    $root->exec("GRANT SELECT (xid, update_time) ON `$schema`.ay_member_add_update TO $account");
    $read = reviewPreviewConnect($legacyDsn, $reader, $readerPassword);

    $stage = 'seed synthetic legacy books, chapters and appointments';
    $ownBook = '31001';
    $assignedBook = '9007199254740992';
    $noReviewScopeBook = '9007199254740993'; // Differs from the assigned ID by one above the JS safe-integer range.
    $noChapterScopeBook = '31004';
    $noBookScopeBook = '31005';
    $orphanBook = '31006';
    $ownerCode = '810001';
    $assignedChapter = '9007199254741000';
    $hiddenChapter = '9007199254741001';
    $insertBook = $fixture->prepare('INSERT INTO ay_content (id, uid, author) VALUES (?, ?, ?)');
    foreach ([$ownBook, $assignedBook, $noReviewScopeBook, $noChapterScopeBook, $noBookScopeBook] as $bookId) {
        $insertBook->execute([$bookId, $bookId === $ownBook ? $ownerCode : '810002', 'private owner fixture']);
    }
    $fixture->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION'");
    $insertChapter = $fixture->prepare('INSERT INTO ay_article (xid, id, status, body) VALUES (?, ?, ?, ?)');
    $insertQueue = $fixture->prepare('INSERT INTO ay_member_add_update (xid, update_time) VALUES (?, ?)');
    $frozen = new DateTimeImmutable('2032-03-01T01:30:45Z');
    $past = '2032-03-01 09:30:44';
    $equal = '2032-03-01 09:30:45';
    $future = '2032-03-01 09:30:46';
    $latest = '2032-03-02 19:00:00';
    // Label => [xid, current status, queued DATETIMEs, expected status, exposed MAX]
    $cases = [
        'no appointment' => ['3100101', 0, [], 1, null],
        'past appointment' => ['3100102', 2, [$past], 1, $past],
        'appointment exactly now' => ['3100103', 2, [$equal], 1, $equal],
        'future appointment' => ['3100104', 2, [$future], 3, $future],
        'multiple appointments on approved chapter' => ['3100105', 3, [$latest, $past, $future], 3, $latest],
        'approved chapter without queue row' => ['3100106', 3, [], null, null],
        'invalid calendar appointment mixed with valid future' => ['3100107', 2, ['2032-02-30 10:00:00', $future], null, null],
        'zero appointment' => ['3100108', 0, ['0000-00-00 00:00:00'], null, null],
        'already public with stale queue row' => ['3100109', 1, [$past], null, null],
        'unfinished reservation' => ['3100110', 4, [$future], null, null],
        'unknown status' => ['3100111', 9, [], null, null],
    ];
    foreach ($cases as [$chapterId, $status, $appointments]) {
        $insertChapter->execute([$chapterId, $ownBook, $status, 'private chapter body fixture']);
        foreach ($appointments as $appointment) {
            $insertQueue->execute([$chapterId, $appointment]);
        }
    }
    foreach ([
        [$assignedChapter, $assignedBook], [$hiddenChapter, $noReviewScopeBook], ['3100401', $noChapterScopeBook],
        ['3100501', $noBookScopeBook], ['3100601', $orphanBook],
    ] as [$chapterId, $bookId]) {
        $insertChapter->execute([$chapterId, $bookId, 2, 'private chapter body fixture']);
    }
    $httpFuture = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->modify('+1 day')->format('Y-m-d H:i:s');
    $insertQueue->execute([$assignedChapter, $httpFuture]);
    $insertQueue->execute(['3100199', $future]); // Orphan queue row with an existing parent book but no article.
    $before = reviewPreviewSnapshot($fixture);

    $stage = 'seed V2 permissions, scopes and actors';
    $permissionsByRole = [
        'self' => [REVIEW_PREVIEW_PERMISSIONS, []],
        'books.read' => [['books.read'], [$assignedBook, $noReviewScopeBook, $noChapterScopeBook, $orphanBook]],
        'chapters.read' => [['chapters.read'], [$assignedBook, $noReviewScopeBook, $noBookScopeBook, $orphanBook]],
        'chapters.review.read' => [['chapters.review.read'], [$assignedBook, $noChapterScopeBook, $noBookScopeBook, $orphanBook]],
    ];
    $db->beginTransaction();
    try {
        $insertRole = $db->prepare('INSERT INTO ay_v2_roles (code, name, data_scope, created_at, updated_at)
            VALUES (?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
        $insertPermission = $db->prepare('INSERT INTO ay_v2_role_permissions (role_id, permission_code, created_at)
            VALUES (?, ?, UTC_TIMESTAMP(6))');
        $insertScope = $db->prepare("INSERT INTO ay_v2_role_scopes (role_id, resource_type, resource_value, created_at)
            VALUES (?, 'books', ?, UTC_TIMESTAMP(6))");
        foreach ($permissionsByRole as $key => [$permissions, $books]) {
            $roleCode = 'preview_' . str_replace('.', '_', $key) . '_' . $suffix;
            $insertRole->execute([$roleCode, 'Synthetic preview fixture role', $books ? 'assigned' : 'self']);
            $roleIds[$key] = (int) $db->lastInsertId();
            foreach ($permissions as $permission) {
                $insertPermission->execute([$roleIds[$key], $permission]);
            }
            foreach ($books as $book) {
                $insertScope->execute([$roleIds[$key], $book]);
            }
        }
        $actorRoles = ['reviewer' => $roleIds];
        foreach (REVIEW_PREVIEW_PERMISSIONS as $permission) {
            $actorRoles[$permission] = array_diff_key($roleIds, ['self' => true, $permission => true]);
        }
        $insertUser = $db->prepare('INSERT INTO ay_v2_users (username, display_name, password_hash, legacy_member_ucode,
            created_at, updated_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))');
        $assign = $db->prepare('INSERT INTO ay_v2_user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))');
        $insertToken = $db->prepare('INSERT INTO ay_v2_tokens (user_id, token_hash, created_at, expires_at)
            VALUES (?, ?, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR))');
        $passwordHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        foreach ($actorRoles as $actor => $roles) {
            $username = 'preview_' . str_replace('.', '_', $actor) . '_' . $suffix;
            $insertUser->execute([$username, 'Synthetic preview fixture actor', $passwordHash, $ownerCode]);
            $userIds[$actor] = (int) $db->lastInsertId();
            foreach ($roles as $roleId) {
                $assign->execute([$userIds[$actor], $roleId]);
            }
            $tokens[$actor] = bin2hex(random_bytes(32));
            $insertToken->execute([$userIds[$actor], hash('sha256', $tokens[$actor])]);
        }
        $db->commit();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }

    $stage = 'frozen legacy approval matrix';
    $model = new LegacyReadModel($read, new Rbac($db, new Audit($db)));
    $actor = ['id' => $userIds['reviewer'], 'legacy_member_ucode' => $ownerCode];
    $listedBookIds = array_column($model->books($actor, 1, 20, '')['records'], 'id');
    reviewPreviewCheck(in_array($assignedBook, $listedBookIds, true) && in_array($noReviewScopeBook, $listedBookIds, true),
        'book directory must retain distinct string IDs above the JavaScript safe integer range');
    foreach ($cases as $label => [$chapterId, $status, $appointments, $expected, $latest]) {
        $data = $model->chapterReviewPreview($actor, $ownBook, $chapterId, $frozen);
        reviewPreviewPayload($data, $label, $ownBook, $chapterId, $status === 9 ? null : $status, $expected,
            $appointments !== [], $latest, '2032-03-01T09:30:45+08:00');
    }

    $stage = 'route requests';
    $environment = [
        'ADMIN_V2_DSN' => REVIEW_PREVIEW_DSN, 'ADMIN_V2_DB_USER' => $appUser, 'ADMIN_V2_DB_PASSWORD' => $appPassword,
        'ADMIN_V2_LEGACY_DSN' => $legacyDsn, 'ADMIN_V2_LEGACY_DB_USER' => $reader, 'ADMIN_V2_LEGACY_DB_PASSWORD' => $readerPassword,
    ];
    $token = $tokens['reviewer'];
    reviewPreviewRequest($environment, $ownBook, '3100101', 401, 'missing bearer token');
    foreach (REVIEW_PREVIEW_PERMISSIONS as $permission) {
        reviewPreviewRequest($environment, $assignedBook, $assignedChapter, 403, 'missing ' . $permission, $tokens[$permission]);
    }
    foreach ([
        ['self-scoped GET', $ownBook, '3100101', 0, 1, null],
        ['assigned-only GET', $assignedBook, $assignedChapter, 2, 3, $httpFuture],
    ] as [$label, $bookId, $chapterId, $status, $expected, $appointment]) {
        $started = time();
        $data = reviewPreviewRequest($environment, $bookId, $chapterId, 200, $label, $token)['data'];
        $finished = time();
        $evaluated = $data['evaluatedAt'] ?? null;
        $parsed = is_string($evaluated) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $evaluated) : false;
        reviewPreviewCheck($parsed !== false && $parsed->format(DATE_ATOM) === $evaluated && str_ends_with($evaluated, '+08:00')
            && $parsed->getTimestamp() >= $started && $parsed->getTimestamp() <= $finished, $label . ': current Shanghai evaluation time');
        reviewPreviewPayload($data, $label, $bookId, $chapterId, $status, $expected, $appointment !== null, $appointment, $evaluated);
    }
    $missing = reviewPreviewRequest($environment, $ownBook, '3100199', 404, 'orphan queue / missing chapter', $token);
    foreach ([
        ['chapter under wrong book', $assignedBook, $hiddenChapter],
        ['parent out of review scope', $noReviewScopeBook, $hiddenChapter],
        ['parent out of chapter scope', $noChapterScopeBook, '3100401'],
        ['parent out of book scope', $noBookScopeBook, '3100501'],
        ['assigned but nonexistent parent', $orphanBook, '3100601'],
        ['chapter id outside the SQL integer range', $ownBook, '18446744073709551616'],
    ] as [$label, $bookId, $chapterId]) {
        $hidden = reviewPreviewRequest($environment, $bookId, $chapterId, 404, $label, $token);
        reviewPreviewCheck($hidden === $missing, $label . ': indistinguishable 404 envelope');
    }
    reviewPreviewRequest($environment, $ownBook, '9223372036854775808', 422, 'chapter ID outside legacy PHP range', $token);
    reviewPreviewRequest($environment, $ownBook, '3100101', 404, 'POST is not a write route', $token, 'POST');
    reviewPreviewCheck(reviewPreviewSnapshot($fixture) === $before, 'legacy books, chapter bodies/statuses and queue unchanged');

    $stage = 'incompatible schema checks';
    $fixture->exec('ALTER TABLE ay_member_add_update ALTER INDEX ix_preview_queue_xid INVISIBLE');
    reviewPreviewRequest($environment, $ownBook, '3100101', 503, 'invisible appointment lookup index', $token);
    $fixture->exec('ALTER TABLE ay_member_add_update DROP INDEX ix_preview_queue_xid');
    reviewPreviewRequest($environment, $ownBook, '3100101', 503, 'missing appointment lookup index', $token);
    $fixture->exec('RENAME TABLE ay_member_add_update TO unavailable_preview_queue');
    reviewPreviewRequest($environment, $ownBook, '3100101', 503, 'missing legacy queue table', $token);
} catch (ReviewPreviewFixtureFailure $error) {
    $failures[] = $error->getMessage();
} catch (Throwable) {
    $failures[] = $stage; // Never print DB exceptions, child logs, raw HTTP bodies, or credentials.
} finally {
    if ($root instanceof PDO) {
        if ($userIds !== [] || $roleIds !== []) {
            try {
                reviewPreviewCleanup($root, $userIds, $roleIds);
            } catch (Throwable) {
                $failures[] = 'V2 synthetic identity cleanup';
            }
        }
        if ($createdAccount !== null) {
            try {
                $root->exec("DROP USER $createdAccount");
            } catch (Throwable) {
                $failures[] = 'legacy reader account cleanup';
            }
        }
        if ($createdSchema !== null) {
            try {
                $root->exec("DROP DATABASE `$createdSchema`");
            } catch (Throwable) {
                $failures[] = 'synthetic legacy schema cleanup';
            }
        }
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . "\n");
    }
    exit(1);
}
echo "PASS isolated chapter review preview: legacy decisions, Shanghai times, authorization, scope, projection and no writes.\n";
