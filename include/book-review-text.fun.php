<?php
declare(strict_types=1);

/** Encode plain text for the legacy Web and App review columns. */
function sh_book_review_storage(mixed $value, int $limit): string
{
    if (!is_string($value) || strlen($value) > 8192 || !mb_check_encoding($value, 'UTF-8')
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException('书评或回复内容格式有误');
    }
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value);
    if ($value === '' || mb_strlen($value, 'UTF-8') > $limit) {
        throw new InvalidArgumentException("请输入 1 至 {$limit} 字");
    }
    // Some legacy HTML consumers run htmlspecialchars_decode(). These HTML5
    // entities stay inert there and are decoded exactly once by new readers.
    $value = strtr($value, [
        '&' => '&AMP;', '<' => '&LT;', '>' => '&GT;', '"' => '&QUOT;',
        "'" => '&apos;', '\\' => '&bsol;', '{' => '&#123;', '}' => '&#125;',
    ]);
    // The shared legacy columns may still use utf8mb3.
    $value = preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', static function (array $match): string {
        return '&#' . mb_ord($match[0], 'UTF-8') . ';';
    }, $value);
    if (mb_strlen($value, 'UTF-8') > 1000) {
        throw new InvalidArgumentException('特殊符号过多，请缩短内容');
    }
    return $value;
}
