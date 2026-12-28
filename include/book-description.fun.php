<?php
// 仅用于作品简介，不应用于章节正文。HTML 输出仍须在模板处转义。
function sh_book_description_text($value, $preserveLines = false)
{
    $text = preg_replace('~<br\s*/?\s*>|</(?:p|div)>~i', "\n", (string) $value);
    $text = strip_tags($text);
    // 兼容旧数据中的 &amp;ldquo;，不递归解码 App 用 &AMP; 保存的字面文本。
    $text = html_entity_decode(str_replace('&amp;', '&', $text), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
    return trim($preserveLines ? $text : (preg_replace('/\s+/u', ' ', $text) ?? $text));
}

/** Save plain prose safely for legacy HTML readers, without entity-encoding ordinary punctuation. */
function sh_book_description_store(string $text): string
{
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    // Keep literal text such as "&lt;" distinct from HTML, including through old decode_string() callers.
    $stored = strtr($text, ['&' => '&AMP;', '<' => '&LT;', '>' => '&GT;', '"' => '&QUOT;', "'" => '&apos;', '\\' => '&bsol;']);
    // The legacy column is utf8mb3. Preserve supplementary characters without truncating or changing its schema.
    return preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u',
        static fn (array $match): string => '&#' . mb_ord($match[0], 'UTF-8') . ';', $stored) ?? $stored;
}

/** Both legacy distributors expect compact, single-line plain text. */
function sh_book_description_distribution($value): string
{
    return str_replace(["\t", ' ', '　', "\n", "\r"], '', sh_book_description_text($value, true));
}
