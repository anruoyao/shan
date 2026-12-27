<?php
declare(strict_types=1);

use Shan\AdminV2\ReaderPulse;

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
http_response_code(204);
$host = $_SERVER['HTTP_HOST'] ?? '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$local = preg_match('/\A(?:127\.0\.0\.1|localhost)(?::[0-9]+)?\z/D', $host);
if (getenv('SH_PULSE_ENABLED') !== '1' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || $host === '' || ($origin !== 'https://' . $host && !($local && $origin === 'http://' . $host))
    || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin'
    || ($_SERVER['HTTP_DNT'] ?? '') === '1' || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1'
    || empty($_COOKIE['PbootSystem']) || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 256
    || explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0] !== 'application/json') {
    exit;
}
try {
    $input = json_decode((string) file_get_contents('php://input', false, null, 0, 257), true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || count($input) !== 3 || !is_string($input['view'] ?? null)
        || !preg_match('/\A[a-f0-9]{32}\z/D', $input['view']) || !is_int($input['seq'] ?? null)
        || !is_int($input['seconds'] ?? null)) {
        exit;
    }
    define('IS_INDEX', true);
    define('URL_BIND', 'home');
    define('PB_FILE', __FILE__);
    require __DIR__ . '/core/init.php';
    session_start(['read_and_close' => true]);
    $context = $_SESSION['sh_pulse_views'][$input['view']] ?? null;
    if (!is_array($context) || $context['member'] !== (int) ($_SESSION['pboot_ucode'] ?? 0)
        || $context['id'] !== (int) ($_SESSION['pboot_uid'] ?? 0) || (bool) $context['member'] !== (bool) $context['id']
        || $context['guest'] !== ($_SESSION['sh_pulse_guest'] ?? null) || time() - $context['issued'] > 14400) {
        exit;
    }
    require_once __DIR__ . '/admin-v2-api/src/ReaderPulse.php';
    ReaderPulse::connect()->record($context, $input['view'], $input['seq'], $input['seconds'], time());
} catch (Throwable $e) {
    // Do not echo or log a payload, page proof, visitor ID, connection string or URL.
    if (!($e instanceof JsonException) && random_int(1, 100) === 1) {
        error_log('reader-pulse: ingestion unavailable');
    }
}
http_response_code(204);
