<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__));
define('M', 'admin'); // Absolute HTML theme directory, no site config or database.
require ROOT_PATH.'/core/view/Parser.php';
require ROOT_PATH.'/include/member/include/author-inbox.fun.php';

function error(string $message): never { throw new RuntimeException($message); }
function pbcode(string $group, string $page): string { return "?$group/$page/"; }
function author_csrf_token(): string { return 'local-fixture'; }
function aw_icon(string $name): string { return '<i></i>'; }
set_error_handler(static function (int $level, string $message): never {
    throw new ErrorException($message, 0, $level);
});

$compiled = core\view\Parser::compile(ROOT_PATH.'/template/tpl/html', ROOT_PATH.'/include/member/pc/tg.html');
token_get_all($compiled, TOKEN_PARSE); // Includes the real header and footer.
$start = strpos($compiled, '<?php' . "\nglobal \$authorInbox;");
$end = strpos($compiled, '</section>', $start ?: 0);
if ($start === false || $end === false) throw new RuntimeException('Missing inbox body');
$file = tempnam(sys_get_temp_dir(), 'shan-inbox-');
if ($file === false) throw new RuntimeException('Missing temporary file');
try {
    file_put_contents($file, substr($compiled, $start, $end + strlen('</section>') - $start));
    foreach (['all','editor','royalty','reader','news'] as $tab) {
        $authorInbox = ['tab'=>$tab,'unread'=>false,'before'=>0,'after'=>0,'counts'=>['all'=>1,'editor'=>1],
            'through'=>8,'items'=>[],'older'=>0,'newer'=>0];
        ob_start();
        include $file;
        $html = ob_get_clean();
        if (!str_contains($html, 'aria-current="page"') || !str_contains($html, '通知中心')
            || ($tab !== 'news' && !str_contains($html, sh_inbox_empty_description($tab)))
            || (($tab === 'all' || $tab === 'editor') !== str_contains($html, 'name="notice_action" value="read_all"'))) {
            throw new RuntimeException('Inbox rendering failed for '.$tab);
        }
    }
} finally {
    unlink($file);
}
echo "PASS author inbox production compiler and five categories\n";
