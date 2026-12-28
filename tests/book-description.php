<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__));
define('M', 'admin');
$_SERVER['HTTP_USER_AGENT'] = 'Android';
function session(string $name, mixed $value = null): mixed { return $name === 'pboot_ucode' ? 1 : null; }
function pbcode(string $group, string $route): string { return "?$group/$route"; }
function catoption(...$args): string { return '<option value="1">测试</option>'; }
function overoption($value): string { return '<option value="0">连载</option>'; }
function ico(...$args): string { return ''; }

require ROOT_PATH . '/core/view/Parser.php';
require ROOT_PATH . '/core/function/handle.php';
require ROOT_PATH . '/include/member/include/member.fun.php';

function requireSynopsis(bool $valid, string $case): void
{
    if (!$valid) throw new RuntimeException($case);
}

$saved = '<div>&ldquo;第一段&#8221;<br />&amp;ldquo;第二段&rdquo;&nbsp;A &amp; B</div><p>&lt;原文&gt; &bsol;</p>';
$visible = "“第一段”\n“第二段” A & B\n<原文> \\";
requireSynopsis(sh_book_description_text($saved, true) === $visible, 'Legacy tags, quotes, numeric entities, spacing and paragraphs');
requireSynopsis(sh_book_description_distribution($saved) === '“第一段”“第二段”A&B<原文>\\', 'Existing channel layout');
$plain = "“字面量 &ldquo; &amp; &LT;”\n<em>原文</em> 📚 A & B \\";
$encoded = sh_book_description_store($plain);
requireSynopsis(decode_string($encoded) === $encoded, 'Historical HTML renderers receive escaped literal characters');
requireSynopsis(sh_book_description_text($encoded, true) === $plain, 'Plain synopsis is reversible without recursive unescaping');
requireSynopsis(str_contains($encoded, '“字面量 &AMP;ldquo;') && str_contains($encoded, '&#128218;') && !str_contains($encoded, '<'), 'New punctuation remains text and utf8mb3 stores supplementary text');
requireSynopsis(sh_book_description_text('<p>&nbsp;</p>', true) === '', 'Blank legacy synopsis stays blank');

$_POST = [];
requireSynopsis(author_novel_description($saved, $saved) === $saved, 'Old writing client can save without rewriting original synopsis');
requireSynopsis(sh_book_description_text(author_novel_description($saved), true) === $visible, 'Old author HTML is normalized before new storage');
$_POST = ['ycdescription_format' => 'text'];
requireSynopsis(author_novel_description($plain) === $encoded, 'New author form stores literal plaintext, not HTML');
requireSynopsis(author_novel_description($visible, $saved) === $saved, 'Unchanged normalized form preserves original storage');

foreach (['include/member/pc/yc_edit.html', 'include/member/pc/yc_add.html', 'include/member/wap/yc_edit.html', 'include/member/wap/yc_add.html'] as $template) {
    token_get_all(core\view\Parser::compile(ROOT_PATH . '/template/tpl/html', ROOT_PATH . '/' . $template), TOKEN_PARSE);
}
$adminTheme = ROOT_PATH . '/apps/admin/view/default';
token_get_all(core\view\Parser::compile($adminTheme, $adminTheme . '/system/sortedit.html'), TOKEN_PARSE);

$dsql = new class {
    public function one($sql, $kind): array { return ['table'=>'ay_article']; }
};
$id = 31;
$xid = 0;
$title = '合成小说';
$scode = 1;
$ico = $tags = '';
$subtitle = 0;
$editingNovelDescription = true;
$content = $encoded;
ob_start();
include ROOT_PATH . '/include/member/pc/yc_edit.html';
$html = ob_get_clean();
requireSynopsis(str_contains($html, 'name="ycdescription_format" value="text"') && !str_contains($html, 'CKEDITOR.replace'), 'Author novel synopsis uses its plaintext form');
requireSynopsis(preg_match('~<textarea\b[^>]*\bid="yccontent"[^>]*>(.*?)</textarea>~s', $html, $field) === 1
    && html_entity_decode($field[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') === $plain
    && !str_contains($field[1], '<em>'), 'Author textarea displays exact text with inert markup');
echo "PASS synopsis legacy normalization, literal roundtrip and compiled author templates\n";
