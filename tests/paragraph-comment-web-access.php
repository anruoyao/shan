<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 旧鉴权会读取三个编辑器签名。提供内存文本，不读取真实配置或文件数据。
$editorSignatures = "// config.fixture-config.\n// contents.fixture-content.\n// plugin.fixture-plugin.\n";
define('ROOT_PATH', 'data://text/plain,' . rawurlencode($editorSignatures));

function session(string $key): int
{
    return $GLOBALS['paragraphFixtureSession'][$key] ?? 0;
}

function is_https(): bool { return false; }
function homeurl(string $path): string { return '/' . $path; }
function substr_both(string $text, int $start, int $length): string { return substr($text, $start, $length); }
function get_datetime(): string { return $GLOBALS['paragraphFixtureNow']; }

function check_paragraph_access(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class ParagraphAccessFixture
{
    // 其他作品与未发布章节的 xid 都早于本书的两章试读；后续章节的 xid 不连续。
    private const CHAPTERS = [
        10 => ['id' => 2, 'status' => 1],
        20 => ['id' => 1, 'status' => 0],
        30 => ['id' => 1, 'status' => 1],
        55 => ['id' => 1, 'status' => 1],
        80 => ['id' => 1, 'status' => 1],
        90 => ['id' => 3, 'status' => 1],
    ];
    private const BOOKS = [
        1 => ['status' => 1, 'mcode' => 18, 'gid' => 4, 'gtype' => 4, 'jinbi' => 5, 'jifen' => 0],
        2 => ['status' => 1, 'mcode' => 18, 'gid' => 0, 'gtype' => 4, 'jinbi' => 0, 'jifen' => 0],
        3 => ['status' => 0, 'mcode' => 18, 'gid' => 4, 'gtype' => 4, 'jinbi' => 5, 'jifen' => 0],
    ];
    private const PURCHASES = [21 => 80, 22 => 0, 23 => 55];
    public array $writes = [];
    public ?LogicException $readerFailure = null;
    private string $expiry;
    private ?string $readerExpiry;

    public function __construct(string $expiry, ?string $readerExpiry = null)
    {
        $this->expiry = $expiry;
        $this->readerExpiry = $readerExpiry;
    }

    public function one(string $sql, int $type): array
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        if (preg_match('/^select a\.id,b\.mcode,b\.gid from ay_article a inner join ay_content b '
            . 'on b\.id=a\.id and b\.status=1 where a\.xid=(\d+) and a\.status=1 limit 1$/D', $sql, $m)) {
            $chapter = self::CHAPTERS[(int) $m[1]] ?? null;
            if (!$chapter || $chapter['status'] !== 1 || self::BOOKS[$chapter['id']]['status'] !== 1) {
                return [];
            }
            return ['id' => $chapter['id']] + self::BOOKS[$chapter['id']];
        }
        if (preg_match('/^select count\(\*\) as total from ay_article where id=(\d+) and status=1 and xid<(\d+)$/D', $sql, $m)) {
            $total = 0;
            foreach (self::CHAPTERS as $xid => $chapter) {
                if ($chapter['id'] === (int) $m[1] && $chapter['status'] === 1 && $xid < (int) $m[2]) {
                    $total++;
                }
            }
            return ['total' => $total];
        }
        $uid = session('pboot_ucode');
        if ($sql === "select validdate from ay_member where ucode=$uid limit 1") {
            return ['validdate' => $this->expiry];
        }
        if (preg_match('/^select gid,gtype,jinbi,jifen from ay_content where id=(\d+) limit 1$/D', $sql, $m)) {
            check_paragraph_access($GLOBALS['AUTO_STATIC'] === '0', '付费检查应临时关闭静态绕行');
            if ($this->readerFailure !== null) {
                throw $this->readerFailure;
            }
            return self::BOOKS[(int) $m[1]];
        }
        if ($sql === "select gcode from ay_member_group where status=1 and gcode='4' limit 1") {
            return ['gcode' => 4];
        }
        if ($sql === "select validdate,score,jinbi,mka_date,autologin from ay_member where ucode=$uid limit 1") {
            return ['validdate' => $this->readerExpiry ?? $this->expiry, 'score' => 9, 'jinbi' => 12,
                'mka_date' => '0,0', 'autologin' => 0];
        }
        if (preg_match('/^select idx from ay_member_buy where id=1 and \(xid=(\d+) or xid=0\) and uid=(\d+) limit 1$/D', $sql, $m)) {
            $purchasedXid = self::PURCHASES[(int) $m[2]] ?? null;
            return $purchasedXid === 0 || $purchasedXid === (int) $m[1] ? ['idx' => 1] : [];
        }
        if ($sql === "select max_xid from ay_member_buy where id=1 and xid=0 and uid=$uid order by idx desc limit 1") {
            return $uid === 22 ? ['max_xid' => 0] : [];
        }
        throw new RuntimeException('出现未预期的 SQL：' . $sql);
    }

    public function amd(string $sql): int
    {
        $this->writes[] = $sql;
        throw new RuntimeException('段评鉴权不得改写余额或订单：' . $sql);
    }
}

$root = dirname(__DIR__);
$pbcode = $root . '/include/pbcode.fun.php';
// 仅容许旧 URL/空订单代码中已知的未初始化变量或数组键；其他告警仍使测试失败。
set_error_handler(static function (int $level, string $message, string $file, int $line) use ($pbcode): bool {
    if ($file === $pbcode && in_array($message, [
        'Undefined variable $x', 'Undefined variable $xxx',
        'Undefined array key "idx"', 'Undefined array key "max_xid"',
        'Undefined variable: x', 'Undefined variable: xxx',
        'Undefined index: idx', 'Undefined index: max_xid',
    ], true)) {
        return true;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

$_SERVER['HTTP_HOST'] = 'fixture.invalid';
$_SERVER['SERVER_PORT'] = 80;
$PC_URL = 'http://fixture.invalid/';
$WAP_URL = 'http://fixture.invalid/wap/';
$pay_ready = md5('1') . '__697code.com';
$paydx = md5('fixture-configfixture-contentfixture-plugin');
$chapter_jb = 0;
require $pbcode;
require $root . '/include/paragraph-comment-web.fun.php';

function expect_paragraph_access(
    string $label, bool $wap, int $xid, int $uid, ParagraphAccessFixture $db,
    int $code = 0, string $message = '', int $free = 2, string $vipAll = ''
): void {
    global $AUTO_STATIC, $dsql, $paragraphFixtureSession, $free_chapter, $vip_all;
    $label = ($wap ? 'WAP ' : 'PC ') . $label;
    $AUTO_STATIC = '1'; // 数字 mcode 在此模式会走旧正文静态绕行分支。
    $dsql = $db;
    $free_chapter = $free;
    $vip_all = $vipAll;
    $paragraphFixtureSession = ['pboot_ucode' => $uid, 'pboot_gcode' => 4];
    $result = [0, ''];
    try {
        sh_paragraph_web_check_chapter($db, $xid, $wap);
        check_paragraph_access($db->readerFailure === null, "{$label}：必须进入共用付费检查");
    } catch (ShParagraphCommentException $e) {
        $result = [$e->getCode(), $e->getMessage()];
    } catch (LogicException $e) {
        check_paragraph_access($e === $db->readerFailure, "{$label}：遇到意外异常");
    } finally {
        check_paragraph_access($AUTO_STATIC === '1', "{$label}：必须恢复原 AUTO_STATIC");
        check_paragraph_access($db->writes === [], "{$label}：鉴权不得写余额或订单");
    }
    check_paragraph_access($result === [$code, $message], "{$label}：意外结果 " . json_encode($result, JSON_UNESCAPED_UNICODE));
}

$now = time();
$paragraphFixtureNow = date('Y-m-d H:i:s', $now);
$past = date('Y-m-d H:i:s', $now - 86400);
$future = date('Y-m-d H:i:s', $now + 86400);
$locked = '请先解锁本章后查看段评';
$expired = '会员已到期，请重新订阅后查看段评';
$missing = '章节不存在';
foreach ([false, true] as $wap) {
    $_SERVER['REQUEST_URI'] = ($wap ? '/wap' : '') . '/ajax.php';
    expect_paragraph_access('公开章节不受会员到期影响', $wap, 10, 21, new ParagraphAccessFixture($past));
    expect_paragraph_access('游客可读首章试读', $wap, 30, 0, new ParagraphAccessFixture($future));
    expect_paragraph_access('到期会员可访问最后一章试读', $wap, 55, 21, new ParagraphAccessFixture($past));
    expect_paragraph_access('游客不能越过试读边界', $wap, 80, 0, new ParagraphAccessFixture($future), 403, $locked);
    expect_paragraph_access('关闭试读后首章也须付费', $wap, 30, 0, new ParagraphAccessFixture($future), 403, $locked, 0);
    expect_paragraph_access('全站 VIP 覆盖作品免费设置', $wap, 10, 0, new ParagraphAccessFixture($future), 403, $locked, 0, '4-5-0');
    expect_paragraph_access('未发布章节', $wap, 20, 21, new ParagraphAccessFixture($past), 404, $missing);
    expect_paragraph_access('作品已下架', $wap, 90, 21, new ParagraphAccessFixture($past), 404, $missing);
    expect_paragraph_access('到期会员即使已购仍不开放付费章节', $wap, 80, 21, new ParagraphAccessFixture($past), 403, $expired);
    // 第一次查会员仍有效、共用鉴权复查时已到期，仍不能清空余额或删除订单。
    expect_paragraph_access('两次读取之间到期', $wap, 80, 21, new ParagraphAccessFixture($future, $past), 403, $locked);
    expect_paragraph_access('有效单章订单', $wap, 80, 21, new ParagraphAccessFixture($future));
    expect_paragraph_access('有效整本订单', $wap, 80, 22, new ParagraphAccessFixture($future));
    expect_paragraph_access('购买其他章节并不解锁本章', $wap, 80, 23, new ParagraphAccessFixture($future), 403, $locked);
    $failure = new ParagraphAccessFixture($future);
    $failure->readerFailure = new LogicException('测试共用鉴权抛异常');
    expect_paragraph_access('鉴权异常也恢复静态设置', $wap, 80, 21, $failure);
}

restore_error_handler();
fwrite(STDOUT, "PASS: PC/WAP 段评可见性、试读边界、订阅兼容、到期竞态与无写入鉴权\n");
