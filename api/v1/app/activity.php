<?php
declare(strict_types=1);

use Shan\AdminV2\ReaderPulse;

defined('IS_INDEX') || exit('Forbidden');

/** Optional native adapter. A content response can issue a proof, but never counts as a visit. */
final class ShanNativePulse
{
    private const SCREENS = ['ping','home','categories','category/store','books','search','rank','catalog',
        'club/feed','club/topic','shelf/list','book','chapter'];

    public static function enabled(): bool
    {
        return getenv('SH_PULSE_ENABLED') === '1' && getenv('SH_PULSE_APP_ENABLED') === '1'
            && strlen((string)getenv('SH_PULSE_KEY')) >= 32 && extension_loaded('sodium')
            && ($_SERVER['HTTP_X_SHAN_ACTIVITY'] ?? '') === '1'
            && !isset($_GET['token']) && !isset($_POST['token']) && empty($_SERVER['HTTP_ORIGIN'])
            && ($_SERVER['HTTP_DNT'] ?? '') !== '1' && ($_SERVER['HTTP_SEC_GPC'] ?? '') !== '1'
            && empty($_SERVER['HTTP_PURPOSE']) && empty($_SERVER['HTTP_SEC_PURPOSE']);
    }

    /** No sliding renewal, cookie session, account data or raw credentials in the analytics path. */
    private static function identity(): array
    {
        global $dsql;
        $token = app_api_token(true);
        if ($token === '') {
            if (isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
                || isset($_SERVER['HTTP_X_TOKEN'])) {
                throw new RuntimeException('Invalid app identity');
            }
            return [0, 'guest'];
        }
        $hash = app_api_token_hash($token);
        $result = $dsql->query("SELECT m.ucode,t.expire_time FROM ay_app_token t JOIN ay_member m ON m.id=t.uid AND m.ucode=t.ucode
            WHERE t.token_hash='$hash' AND m.status=1 LIMIT 1", 'master', null, true);
        try {
            $row = $result->fetch_assoc();
        } finally {
            $result->free();
        }
        if (!$row || (int)$row['ucode'] <= 0 || strtotime($row['expire_time']) < time()) {
            throw new RuntimeException('Inactive app identity');
        }
        return [(int)$row['ucode'], $hash];
    }

    private static function key(string $purpose): string
    {
        return hash_hkdf('sha256', (string)getenv('SH_PULSE_KEY'), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'shbook.native.v1.'.$purpose);
    }

    private static function seal(array $value, string $purpose): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox(json_encode($value, JSON_THROW_ON_ERROR), $nonce, self::key($purpose));
        return sodium_bin2base64($nonce.$box, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private static function open(string $proof, string $purpose): ?array
    {
        if (strlen($proof) < 55 || strlen($proof) > 512) return null;
        try {
            $bytes = sodium_base642bin($proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $value = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key($purpose));
            return $value === false ? null : json_decode($value, true, 4, JSON_THROW_ON_ERROR);
        } catch (SodiumException | JsonException) {
            return null;
        }
    }

    /** Called only after the normal reading/entitlement handler returned a successful result. */
    public static function issue(string $route, array $data, int $now): array
    {
        if (!self::enabled() || app_api_method() !== 'GET' || !empty($_SERVER['CONTENT_LENGTH'])
            || !empty($_SERVER['HTTP_TRANSFER_ENCODING']) || !in_array($route, self::SCREENS, true)) return [];
        $book = $chapter = 0;
        if ($route === 'chapter') {
            if (($data['locked'] ?? true) !== false || !empty($data['tip']) || trim(strip_tags((string)($data['content'] ?? ''))) === '') return [];
            $book = (int)($data['book_id'] ?? 0);
            $chapter = (int)($data['chapter_id'] ?? 0);
            if ($book < 1 || $chapter < 1) return [];
        } elseif ($route === 'book') {
            $book = (int)($data['id'] ?? 0);
            if ($book < 1) return [];
        }
        [$member, $identity] = self::identity();
        $guest = '';
        $headers = [];
        if (!$member) {
            $prior = self::open((string)($_SERVER['HTTP_X_SHAN_VISITOR'] ?? ''), 'visitor');
            if (!$prior || $prior['end'] <= $now) {
                $prior = ['id'=>bin2hex(random_bytes(16)), 'end'=>$now+30*86400];
                $headers['X-Shan-Visitor'] = self::seal($prior, 'visitor');
            }
            $guest = $prior['id'];
        }
        $headers['X-Shan-View'] = self::seal(['nonce'=>bin2hex(random_bytes(16)), 'issued'=>$now, 'book'=>$book,
            'chapter'=>$chapter, 'member'=>$member, 'guest'=>$guest], 'view.'.$identity);
        return $headers;
    }

    public static function receive(array $input, int $now, ?ReaderPulse $writer = null): bool
    {
        if (!self::enabled() || app_api_method() !== 'POST' || count($input) !== 3 || !is_string($input['view'] ?? null)
            || !is_int($input['seq'] ?? null) || !is_int($input['seconds'] ?? null)) return false;
        [$member, $identity] = self::identity();
        $page = self::open($input['view'], 'view.'.$identity);
        if (!$page || $page['member'] !== $member || $page['issued'] > $now || $now - $page['issued'] > 14400) return false;
        if (!$member) {
            $visitor = self::open((string)($_SERVER['HTTP_X_SHAN_VISITOR'] ?? ''), 'visitor');
            if (!$visitor || $visitor['end'] <= $now || !hash_equals($page['guest'], $visitor['id'])) return false;
        }
        if (!$page['chapter'] && $input['seconds'] !== 0) return false;
        require_once dirname(__DIR__, 3).'/admin-v2-api/src/ReaderPulse.php';
        return ($writer ?? ReaderPulse::connect())->record(['surface'=>'app']+$page, $page['nonce'], $input['seq'], $input['seconds'], $now);
    }
}

function app_api_activity(): void
{
    app_api_require_post();
    if (ShanNativePulse::enabled() && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) <= 768
        && explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0] === 'application/json') {
        try {
            $input = json_decode((string)file_get_contents('php://input', false, null, 0, 769), true, 4, JSON_THROW_ON_ERROR);
            if (is_array($input)) ShanNativePulse::receive($input, time());
        } catch (Throwable $ignored) {
            // The optional collector never returns data, identifiers or login status.
        }
    }
    app_api_ok();
}
