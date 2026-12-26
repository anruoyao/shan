<?php
// 返回简介纯文本，先处理旧编辑器的排版，再解码实体；输出到 HTML 时仍须转义。
function sh_book_description_text($value, $preserveLines = false)
{
    $text = preg_replace('~<br\s*/?\s*>|</(?:p|div)>~i', "\n", (string) $value);
    $text = strip_tags($text);
    // 兼容旧数据中的 &amp;ldquo;，不递归解码 App 用 &AMP; 保存的字面文本。
    $text = html_entity_decode(str_replace('&amp;', '&', $text), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    $text = str_replace("\xc2\xa0", ' ', $text);
    return trim($preserveLines ? $text : preg_replace('/\s+/u', ' ', $text));
}
