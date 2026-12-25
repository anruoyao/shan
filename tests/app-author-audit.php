<?php
// Isolated author-audit regression checks; no database or production config required.
if (PHP_SAPI !== 'cli') exit;
define('IS_INDEX', true);
define('ROOT_PATH', dirname(__DIR__));

function author_object_id($value)
{
    if ((!is_string($value) && !is_int($value)) || !ctype_digit((string) $value)) return 0;
    $id = (int) $value;
    return $id > 0 && (string) $id === ltrim((string) $value, '0') ? $id : 0;
}
function sh_author_audit_append($event, $trustedActorId = null, $trustedActorLabel = null)
{
    $GLOBALS['appAuthorAuditTestCalls'][] = array($event, $trustedActorId, $trustedActorLabel);
    return true;
}
function author_chapter_length($value)
{
    return function_exists('mb_strlen') ? mb_strlen(strip_tags((string) $value), 'UTF-8') : strlen(strip_tags((string) $value));
}
require ROOT_PATH . '/api/v1/app/author.php';

function assert_app_author_audit($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

$GLOBALS['appAuthorAuditTestCalls'] = array();
$_SESSION = array('pboot_ucode' => 999, 'pboot_username' => 'unrelated-browser-session');
$sessionBefore = $_SESSION;

$body = 'private chapter prose that must not be logged';
$summary = app_api_author_audit_body_summary($body);
assert_app_author_audit($summary === array('bytes' => strlen($body), 'sha256' => hash('sha256', $body)),
    'Body snapshots must contain only byte length and digest');
assert_app_author_audit(strpos(json_encode($summary), $body) === false, 'Body summary must not retain plaintext');

$chapter = app_api_author_audit_chapter_snapshot(array(
    'id' => 42, 'xid' => 91, 'xtitle' => '章节标签', 'status' => 2,
    'content' => $body, 'author_say' => 'private author note',
));
assert_app_author_audit($chapter['book_id'] === 42 && $chapter['id'] === 91 && $chapter['title'] === '章节标签',
    'Chapter snapshot retains stable IDs and labels');
assert_app_author_audit(strpos(json_encode($chapter), $body) === false
    && strpos(json_encode($chapter), 'private author note') === false,
    'Chapter snapshot must not retain chapter or author-note plaintext');

$book = app_api_author_audit_book_snapshot(array(
    'id' => 42, 'title' => '作品标签', 'description' => 'private book description',
    'status' => 1, 'scode' => 8, 'subtitle' => 1,
));
assert_app_author_audit($book['title'] === '作品标签' && $book['id'] === 42, 'Work snapshot retains stable ID and label');
assert_app_author_audit(strpos(json_encode($book), 'private book description') === false,
    'Work snapshot must not retain description plaintext');

$cards = app_api_author_audit_character_cards(array(array(
    'name' => '角色标签', 'role' => '主角', 'description' => 'private character description', 'avatar' => '/private/path.png',
)));
assert_app_author_audit($cards[0]['name'] === '角色标签' && $cards[0]['avatar_present'] === true,
    'Character snapshot retains labels and avatar state only');
assert_app_author_audit(strpos(json_encode($cards), 'private character description') === false
    && strpos(json_encode($cards), '/private/path.png') === false,
    'Character snapshot must not retain description plaintext or file paths');

app_api_author_audit_queue(array('action' => 'author.work.create', 'book_id' => '42', 'book_label' => '作品标签'));
app_api_author_audit_flush(123, array('ucode' => '123', 'nickname' => 'server-authenticated-author'));
assert_app_author_audit(count($GLOBALS['appAuthorAuditTestCalls']) === 1, 'Queued audit should be dispatched once');
$call = $GLOBALS['appAuthorAuditTestCalls'][0];
assert_app_author_audit($call[1] === 123 && $call[2] === 'server-authenticated-author',
    'Actor identity and label must come from authenticated server member data');
assert_app_author_audit($_SESSION === $sessionBefore, 'Audit dispatch must not bind or overwrite browser session state');
assert_app_author_audit($GLOBALS['app_api_author_audit_events'] === array(), 'Audit queue must be emptied after dispatch');

$authorSource = file_get_contents(ROOT_PATH . '/api/v1/app/author.php');
$helperSource = file_get_contents(ROOT_PATH . '/include/member/include/author-audit.fun.php');
assert_app_author_audit(is_string($authorSource) && is_string($helperSource), 'Audit source files are readable');
assert_app_author_audit(strpos($helperSource, '$isTrustedApiActor=$trustedActorId!==null;') !== false
    && strpos($helperSource, "'legacy_app'") !== false && strpos($helperSource, "'legacy_author'") !== false,
    'The shared helper distinguishes trusted App actors from browser-session authors');
foreach (array(
    'author.work.create', 'author.work.update', 'author.work.delete',
    'author.chapter.create', 'author.chapter.update', 'author.chapter.delete',
    'author.character_cards.create', 'author.character_cards.update',
) as $action) {
    assert_app_author_audit(strpos($authorSource, "'$action'") !== false,
        'Missing write audit action: ' . $action);
}
$runStart = strpos($authorSource, 'function app_api_author_run(');
$runEnd = strpos($authorSource, 'function app_api_author_query(', $runStart);
$runBody = substr($authorSource, $runStart, $runEnd - $runStart);
$commitAt = strpos($runBody, "app_api_author_query('COMMIT')");
$flushAt = strpos($runBody, 'app_api_author_audit_flush($uid, $user)');
assert_app_author_audit($commitAt !== false && $flushAt > $commitAt,
    'Audit must be dispatched after the author write transaction commits');
assert_app_author_audit(strpos($authorSource, 'sh_author_audit_append($event, $actorId, $actorLabel)') !== false,
    'Audit actor must use trusted server-side identity arguments, not request fields');

echo "PASS: App author audit identity, post-commit dispatch, IDs/labels, and prose-free snapshots\n";
