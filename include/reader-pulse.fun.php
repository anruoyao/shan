<?php
// No SQL here: rendering an existing page must never wait for the analytics database.
function sh_pulse_receipt(string $surface, int $book, int $chapter): ?string
{
    if (getenv('SH_PULSE_ENABLED') !== '1' || strlen((string) getenv('SH_PULSE_KEY')) < 32
        || ($_SERVER['HTTP_DNT'] ?? '') === '1' || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1'
        || preg_match('/bot|spider|crawler|slurp|preview|headless/i', $_SERVER['HTTP_USER_AGENT'] ?? '')
        || !empty($_SERVER['HTTP_SEC_PURPOSE']) || !empty($_SERVER['HTTP_PURPOSE'])
        || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || http_response_code() >= 400
        || !empty($_GET['auth_modal']) || session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    try {
        $nonce = bin2hex(random_bytes(16));
        $now = time();
        if (empty($_SESSION['sh_pulse_guest']) || $now - ($_SESSION['sh_pulse_start'] ?? 0) >= 30 * 86400) {
            $_SESSION['sh_pulse_guest'] = bin2hex(random_bytes(16));
            $_SESSION['sh_pulse_start'] = $now;
        }
        // This opaque, short-lived receipt attests the type of page actually rendered.
        // Never accept a member, book, paid/unlocked flag or channel from the client.
        $views = array_slice($_SESSION['sh_pulse_views'] ?? [], -23, null, true);
        $views[$nonce] = [
            'surface' => $surface, 'book' => $book, 'chapter' => $chapter, 'issued' => $now,
            'member' => (int) ($_SESSION['pboot_ucode'] ?? 0), 'id' => (int) ($_SESSION['pboot_uid'] ?? 0),
            'guest' => $_SESSION['sh_pulse_guest'],
        ];
        $_SESSION['sh_pulse_views'] = $views;
        return $nonce;
    } catch (Throwable $e) {
        // Metrics are optional and cannot affect rendering or entitlements.
        return null;
    }
}

function sh_pulse_render(string $surface, int $book = 0, int $chapter = 0): void
{
    static $done = false;
    if ($done || !($nonce = sh_pulse_receipt($surface, $book, $chapter))) return;
    $done = true;
    $base = htmlspecialchars(rtrim(defined('SITE_DIR') ? SITE_DIR : '', '/'), ENT_QUOTES, 'UTF-8');
    echo '<script defer src="' . $base . '/static/reader-pulse.js?v=2" data-pulse="' . $nonce
        . '" data-endpoint="' . $base . '/pulse.php" data-reading="' . ($chapter ? '1' : '0') . '"></script>';
}

/** Use only the successful, server-rendered result. Never look up or buy a chapter here.
 * A continuation must follow a view already issued to this session on the same book.
 * Creating a receipt for a lazy-loaded chapter is not itself a visit. */
function sh_pulse_continuation(string $surface, $book, $previous, $rendered, bool $unlocked = false): ?string
{
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin' || !is_string($rendered)
        || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$book) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$previous)) return null;
    $chapter = (int)$previous;
    if (!$unlocked) {
        $parts = explode('{697}', $rendered, 7);
        if (count($parts) !== 6 || !preg_match('/^([1-9][0-9]{0,9}),([1-9][0-9]{0,9})$/D', $parts[1], $ids)
            || $ids[1] !== (string)$book || (int)$ids[2] <= $chapter) return null;
        $matched = false;
        foreach ($_SESSION['sh_pulse_views'] ?? [] as $prior) {
            if ($prior['surface'] === $surface && $prior['book'] === (int)$book && $prior['chapter'] === $chapter
                && $prior['member'] === (int)($_SESSION['pboot_ucode'] ?? 0) && $prior['issued'] >= time() - 14400) {
                $matched = true;
                break;
            }
        }
        if (!$matched) return null;
        $chapter = (int)$ids[2];
        $heading = '<p style="font-weight:bold;color:red">' . $parts[5] . '</p>';
        $pos = strrpos($parts[0], $heading);
        if ($pos === false) return null;
        $rendered = substr($parts[0], $pos + strlen($heading));
    } elseif (empty($_SESSION['pboot_ucode']) || empty($_SESSION['pboot_uid'])) {
        return null;
    }
    if (trim(strip_tags($rendered)) === '' || preg_match('/url2disk|lastchapter|class=["\']tip_/i', $rendered)) return null;
    return sh_pulse_receipt($surface, (int)$book, $chapter);
}

function sh_pulse_ajax(string $surface, $book, $previous, $rendered, bool $unlocked = false): void
{
    try {
        if (headers_sent()) return;
        $receipt = sh_pulse_continuation($surface, $book, $previous, $rendered, $unlocked);
        if (!$receipt) return;
        header('Cache-Control: private, no-store');
        header('X-Shan-View: ' . $receipt);
    } catch (Throwable $ignored) {
        // The existing AJAX response must remain byte-for-byte unchanged.
    }
}
