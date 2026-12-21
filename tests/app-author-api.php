<?php
// Isolated regressions for author authentication, ownership and text storage.
if (PHP_SAPI !== 'cli') exit;
define('IS_INDEX', true);
define('ROOT_PATH', dirname(__DIR__));
$_SERVER['HTTP_USER_AGENT'] = 'Android';
function ico($value, $mode) { return $value; }
require ROOT_PATH . '/core/function/handle.php';
require ROOT_PATH . '/include/member/include/member.fun.php';
require ROOT_PATH . '/wap/include/reader-ui.fun.php';
require ROOT_PATH . '/api/v1/app/bootstrap.php';
require ROOT_PATH . '/api/v1/app/author.php';
require ROOT_PATH . '/api/v1/app/content.php';
function assert_author_api($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}
function expect_author_error($code, $handler)
{
    try { $handler(); } catch (AppApiAuthorException $error) {
        assert_author_api($error->getCode() === $code, 'Unexpected failure code');
        return;
    }
    throw new RuntimeException('Expected author API validation error');
}
foreach (array(-1, '9 or 1=1', '9223372036854775808', 1.2, true, array(1), null) as $id) {
    expect_author_error(400, function () use ($id) { app_api_author_id($id, '作品ID'); });
}
assert_author_api(app_api_author_id('15', '作品ID') === 15, 'Valid ID');
assert_author_api(app_api_author_id(0, '作品ID', true) === 0, 'Create sentinel');
expect_author_error(400, function () { app_api_author_string(array('abc'), '标题', 100); });
expect_author_error(400, function () { app_api_author_string(str_repeat('甲', 101), '标题', 100); });
expect_author_error(400, function () { app_api_author_string("a\x00b", '正文', 100); });
assert_author_api(app_api_author_string("甲\r\n乙", '正文', 100, true, true) === "甲\n乙", 'Normalize line endings');
foreach (array('https://example.com/abc', 'HtTPs://example.com/abc', '//example.com/abc', '{697}1,2', '2026/12/21/' . str_repeat('a', 32), str_repeat('a', 35), str_repeat('a', 46), str_repeat('a', 48), "A < B & C <br> 697img\n<em>literal</em>") as $text) {
    $stored = app_api_author_store_chapter_body($text);
    assert_author_api(strpos($stored, 'http') === false && strpos($stored, '{697}') === false && strpos($stored, '<script>') === false && strpos($stored, '697img') === false, 'Legacy renderer receives literal safe text');
    assert_author_api(!in_array(strlen($stored), array(35,46,48), true), 'Avoid legacy reference byte lengths');
    assert_author_api(app_api_author_chapter_body($stored) === $text, 'Literal text round-trips');
    assert_author_api(app_api_author_chapter_words($stored) > 0, 'New text is countable by the App');
    assert_author_api(author_stored_chapter_length($stored) > 0, 'New text is still countable by WAP');
}
// The App must not even resolve a reference against the configured cache root.
$CHAPTER_HTMLTXT = new stdClass();
foreach (array('https://example.com/remote', '//example.com/remote', '{697}1,2', '2026/12/21/' . str_repeat('a', 32), str_repeat('a', 46), "\xff") as $reference) {
    expect_author_error(409, function () use ($reference) { app_api_author_chapter_body($reference); });
    assert_author_api(app_api_author_chapter_words($reference) === null, 'Unsupported content must not be loaded for word counts');
}
assert_author_api(app_api_author_chapter_body('<p>甲<br>乙</p>') === "甲\n乙", 'Inline legacy HTML is still editable as text');

$metadata = 'Https & https://example.test/{697} 697img "quoted" \'single\' <br> &LT; \\';
$stored = app_api_author_store_metadata($metadata);
assert_author_api(strpos($stored, 'https://example.test/{697} 697img') !== false, 'Body reference escapes must not alter metadata URLs');
assert_author_api(app_api_author_display_text($stored) === $metadata, 'Metadata round-trips in the author editor');
assert_author_api(decode_string($stored) === $stored, 'Entities stay escaped for legacy templates that print decoded values as HTML');
assert_author_api(app_api_book_metadata_text($stored, 10) === mb_substr(app_api_text($metadata), 0, 10, 'UTF-8'), 'Public character limits apply after decoding');
$public = app_api_book_card(array('id' => 21, 'title' => $stored, 'description' => $stored, 'tags' => app_api_author_store_metadata('A&B,https://example.test')), array());
assert_author_api($public['title'] === app_api_text($metadata) && $public['description'] === app_api_text($metadata) && $public['tags'] === array('A&B', 'https://example.test'), 'Public book metadata remains plain text');
assert_author_api(app_api_book_metadata_text('<i>Legacy</i> &amp; Existing') === 'Legacy & Existing', 'Existing public metadata formatting still works');

class AuthorApiResult {
    private $rows;
    public function __construct($rows) { $this->rows = $rows; }
    public function fetch_assoc() { return array_shift($this->rows); }
    public function free() {}
}
$dsql = new class {
    public $queries = array();
    public $responses = array();
    public function query($sql, $connection, $unused, $throw) {
        assert_author_api($connection === 'master' && $throw, 'Author operations must fail closed on master');
        $this->queries[] = $sql;
        return new AuthorApiResult(array_shift($this->responses) ?? array());
    }
};

$_SESSION = array('pboot_ucode' => 999);
$_GET['token'] = 'query-token';
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_TOKEN']);
assert_author_api(app_api_token() === 'query-token', 'Generic App token parameter handling is unchanged');
$_SERVER['HTTP_AUTHORIZATION'] = 'NotBearer ignored';
$_SERVER['HTTP_X_TOKEN'] = '   ';
expect_author_error(401, 'app_api_author_current_user');
assert_author_api(!$dsql->queries, 'No DB lookup using a query parameter, invalid header or legacy session');

$_SERVER['HTTP_X_TOKEN'] = 'alternate';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer header-token';
$member = array('token_id' => 7, 'status' => 1, 'ucode' => '123', 'sign' => 2,
    'expire_time' => date('Y-m-d H:i:s', time() + 3600), 'last_time' => date('Y-m-d H:i:s', time() - 1));
$dsql->responses[] = array($member);
assert_author_api(app_api_author_current_user() === $member, 'Bearer authenticates against current master state');
$query = $dsql->queries[0];
assert_author_api(strpos($query, app_api_token_hash('header-token')) !== false && strpos($query, 'm.id=t.uid and m.ucode=t.ucode') !== false, 'Bearer wins and binds both member identifiers');
assert_author_api($_SESSION === array('pboot_ucode' => 999), 'Author credential does not bind or overwrite a browser session');

$_SERVER['HTTP_AUTHORIZATION'] = 'Malformed Bearer ignored';
assert_author_api(app_api_author_header_token() === 'alternate', 'Explicit X-Token accepted independently of malformed bearer syntax');
unset($_SERVER['HTTP_AUTHORIZATION']);
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer forwarded-token';
assert_author_api(app_api_author_header_token() === 'forwarded-token', 'Forwarded Authorization header accepted');
expect_author_error(401, 'app_api_author_current_user');
$dsql->responses[] = array(array_replace($member, array('status' => 0)));
expect_author_error(401, 'app_api_author_current_user');
$dsql->responses[] = array(array_replace($member, array('expire_time' => date('Y-m-d H:i:s', time() - 60))));
expect_author_error(401, 'app_api_author_current_user');
$dsql->responses[] = array(array_replace($member, array('last_time' => date('Y-m-d H:i:s', time() - 600))));
app_api_author_current_user();
assert_author_api(strpos(end($dsql->queries), 'update ay_app_token set last_time=') === 0, 'Author sliding expiry uses master and remains available');

expect_author_error(404, function () { app_api_author_owned_book(123, 456, true); });
$query = end($dsql->queries);
assert_author_api(strpos($query, 'c.id=456 and c.uid=123') !== false && strpos($query, 'for update') !== false, 'Owned book lookup scoped and locked');

$queryCount = count($dsql->queries);
assert_author_api(app_api_author_book_category(array(), array('scode' => '12')) === 12, 'Omitted category preserves the current value');
assert_author_api(app_api_author_book_category(array('scode' => 12), array('scode' => '12')) === 12, 'Unchanged legacy parent category is preserved');
assert_author_api(count($dsql->queries) === $queryCount, 'Existing category needs no revalidation');
expect_author_error(400, function () { app_api_author_book_category(array('scode' => 12), array()); });
$dsql->responses[] = array(array('scode' => '13'));
assert_author_api(app_api_author_book_category(array('scode' => 13), array('scode' => '12')) === 13, 'A new valid leaf category is accepted');
assert_author_api(strpos(end($dsql->queries), 'child.pcode=s.scode and child.status=1 and child.mcode=18') !== false, 'Category validation checks active children');

$dsql->responses[] = array(array('content' => '甲'), array('content' => '{697}1,2'));
assert_author_api(app_api_author_book_words(123, 456, 777) === 777, 'Use the known delta fallback for books with external text');
$dsql->responses[] = array(array('content' => '甲'), array('content' => '<p>乙丙</p>'));
assert_author_api(app_api_author_book_words(123, 456, 777) === 3, 'Recount a fully inline book');
echo "PASS: App author master auth, ownership, categories, literal prose and public metadata\n";
