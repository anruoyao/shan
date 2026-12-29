<?php
declare(strict_types=1);

function sh_channel_distribution_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
}

function sh_channel_distribution_json(array $response): void
{
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/** Normalize legacy zero-padded IDs and reject non-integers and overflow before SQL. */
function sh_channel_distribution_positive_int(string $value): int
{
    if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
        return 0;
    }
    return filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
}

/** Legacy SQL dates use the local timezone configured by bootstrap. */
function sh_channel_distribution_millis(?string ...$dates): int
{
    foreach ($dates as $value) {
        $value = trim($value ?? '');
        if (preg_match('/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2})(?: ([0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?)?\z/', $value, $parts) !== 1) {
            continue;
        }
        $datetime = $parts[1] . ' ' . ($parts[2] ?? '00:00:00');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $datetime);
        if ($date !== false && $date->format('Y-m-d H:i:s') === $datetime) {
            $millis = (int) str_pad(substr($parts[3] ?? '', 0, 3), 3, '0');
            return $date->getTimestamp() * 1000 + $millis;
        }
    }
    return 0;
}

/** Convert rendered legacy chapter HTML to paragraphs of plain text for 黑岩. */
function sh_channel_distribution_plain_text(string $html): string
{
    $text = preg_replace('~<(?:br|hr)\b[^>]*>|</?(?:p|div|li|h[1-6]|blockquote|section|article|tr)\b[^>]*>~i', "\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
    return trim(preg_replace('/(?:[ \t]*\n)+[ \t]*/', "\n", $text) ?? $text);
}
