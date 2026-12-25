<?php
declare(strict_types=1);

// CLI-only isolated MySQL fixture. Example:
// php tests/member-profile-storage.php /tmp/shbook-member-profile-mysql.X/run/mysqld.sock
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$socket = realpath($argv[1] ?? '') ?: '';
if (!preg_match('~\A/tmp/shbook-member-profile-mysql\.[A-Za-z0-9]+/run/mysqld\.sock\z~D', $socket)
    || filetype($socket) !== 'socket') {
    throw new RuntimeException('需要一次性 MySQL 容器的临时 Unix socket');
}

$repo = dirname(__DIR__);
$root = sys_get_temp_dir() . '/shbook-member-profile-test-' . bin2hex(random_bytes(16));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('无法创建隔离的资料文件目录');
}
define('ROOT_PATH', $root);
mkdir($root . '/uploads', 0755);
mkdir($root . '/uploads/empty', 0755);
file_put_contents($root . '/uploads/empty/1.gif', 'legacy avatar fixture');
file_put_contents($root . '/uploads/empty/2.gif', 'second legacy avatar fixture');

function profile_storage_check(bool $condition, string $message): void
{
    static $count = 0;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'ok ' . ++$count . ' - ' . $message . PHP_EOL;
}

function profile_storage_reject(int $status, callable $operation, string $message): void
{
    try {
        $operation();
    } catch (ShMemberProfileException $error) {
        profile_storage_check($error->getCode() === $status, $message);
        return;
    }
    profile_storage_check(false, $message . ' (没有拒绝请求)');
}

function profile_storage_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new DirectoryIterator($path) as $entry) {
        if (!$entry->isDot()) {
            profile_storage_remove_tree($entry->getPathname());
        }
    }
    rmdir($path);
}

require $repo . '/core/basic/Config.php';
$server = new PDO('mysql:unix_socket=' . $socket, 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$schema = 'member_profile_storage_test';
$exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');
$exists->execute([$schema]);
if ((int) $exists->fetchColumn() !== 0) {
    throw new RuntimeException('测试库已存在；请使用全新的临时 MySQL 实例');
}
$server->exec('CREATE DATABASE ' . $schema . ' CHARACTER SET utf8mb4');
$db = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $schema . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("CREATE TABLE ay_member (
    id INT UNSIGNED PRIMARY KEY, ucode INT UNSIGNED NOT NULL, username VARCHAR(64) NOT NULL,
    useremail VARCHAR(100) NOT NULL DEFAULT '', usermobile VARCHAR(32) NOT NULL DEFAULT '',
    nickname VARCHAR(100) NOT NULL, headpic VARCHAR(200) NOT NULL DEFAULT '',
    status TINYINT NOT NULL, autologin VARCHAR(100) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");
$db->exec("CREATE TABLE ay_content (
    id INT UNSIGNED PRIMARY KEY, uid MEDIUMINT UNSIGNED NOT NULL, gtype TINYINT UNSIGNED NOT NULL,
    author VARCHAR(30) NOT NULL
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");
$db->exec("INSERT INTO ay_member (id,ucode,username,useremail,usermobile,nickname,headpic,status,autologin) VALUES
    (10,99010,'reader_login','reader@example.test','13800138000','纸舟作者','/uploads/empty/1.gif',1,''),
    (11,99011,'legacy_login','','','legacy_login','/uploads/empty/2.gif',1,'0'),
    (20,99020,'disabled','','','停用账号','',0,''),
    (30,99030,'guest','','','游客账号','',1,'fixture-guest')");
$db->exec("INSERT INTO ay_content (id,uid,gtype,author) VALUES
    (100,99010,4,'纸舟作者'),(101,99010,3,'不应改变'),(102,99011,4,'其他作者'),(103,99010,4,'另一笔名')");
$readWorks = static fn (): array => $db->query('SELECT id, uid, gtype, author FROM ay_content ORDER BY id')->fetchAll();
$originalWorks = $readWorks();
$migration = file_get_contents($repo . '/upgrade/sql/20261223_member_profile.sql');
if (!is_string($migration)) {
    throw new RuntimeException('读取资料迁移失败');
}
$db->exec($migration);
$db->exec($migration);

$configDirectory = $root . '/config';
mkdir($configDirectory, 0700);
$configPath = $configDirectory . '/database.php';
file_put_contents($configPath, "<?php return ['database'=>['prefix'=>'ay_','type'=>'pdo_mysql','unix_socket'=>"
    . var_export($socket, true) . ",'dbname'=>'member_profile_storage_test','user'=>'root','passwd'=>'']];");
if (!\core\basic\Config::assign($configPath)) {
    throw new RuntimeException('无法加载隔离数据库配置');
}
require $repo . '/include/member-profile.fun.php';

try {
    profile_storage_check($db->query("SHOW TABLE STATUS LIKE 'ay_member_profile_rate'")->fetch() !== false,
        '可重跑迁移创建独立限频表');
    $member = sh_member_profile_get(10, 99010);
    profile_storage_check($member === ['ucode' => 99010, 'nickname' => '纸舟作者', 'headpic' => '/uploads/empty/1.gif'],
        '仅返回当前活跃会员的公开资料字段');
    profile_storage_check(sh_member_profile_get(11, 99011)['nickname'] === '',
        '旧昵称匹配登录账号时以空值交给用户编辑');
    profile_storage_check(sh_member_profile_update(11, 99011, null, null)['headpic'] === '/uploads/empty/2.gif',
        '不改昵称时保留旧头像及空昵称编辑状态');
    profile_storage_reject(403, fn () => sh_member_profile_get(10, 99011), '主键与 ucode 必须同时匹配');
    profile_storage_reject(403, fn () => sh_member_profile_get(20, 99020), '停用账号不可编辑');
    profile_storage_reject(403, fn () => sh_member_profile_get(30, 99030), '自动登录游客不可编辑');
    profile_storage_reject(401, fn () => sh_member_profile_get(0, 0), '无效登录标识返回未登录');

    foreach ([
        'reader_login' => '本人登录名被拒绝',
        'reader@example.test' => '邮箱被拒绝',
        '138-0013-8000' => '格式化手机号被拒绝',
        '１３８－００１３－８０００' => '全角电话分隔符归一化后被拒绝',
        'foo＠example．com' => '全角邮箱符号归一化后被拒绝',
        '伪装&lt;标签&gt;' => '实体标签输入被拒绝',
        '含\\反斜线' => '可能影响旧 URL 路由的反斜线被拒绝',
        "含换行\n名称" => '控制字符被拒绝',
        str_repeat('字', 26) => '超过 25 个 Unicode 字符被拒绝',
        '😀书友' => 'utf8mb3 不支持的扩展字符明确被拒绝',
        '' => '显式空昵称被拒绝',
    ] as $invalid => $description) {
        profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, $invalid, null), $description);
    }

    $same = sh_member_profile_update(10, 99010, '纸舟作者', null);
    profile_storage_check($same['nickname'] === '纸舟作者', '相同昵称按无变化处理');
    $updated = sh_member_profile_update(10, 99010, '春山书友', null);
    profile_storage_check($updated['nickname'] === '春山书友'
        && $db->query('SELECT nickname FROM ay_member WHERE id=10')->fetchColumn() === '春山书友',
        '公开昵称仍能保存');
    profile_storage_check($readWorks() === $originalWorks,
        '更改昵称不改写任何存量作品，包括与旧昵称相同的署名和独立笔名');
    profile_storage_reject(429, fn () => sh_member_profile_update(10, 99010, '短时再改', null),
        '昵称限频共享且拒绝短时间连续更改');

    $small = tempnam($root, 'small-');
    $tiny = imagecreatetruecolor(32, 32);
    imagepng($tiny, $small);
    imagedestroy($tiny);
    profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, null,
        ['error' => UPLOAD_ERR_OK, 'tmp_name' => $small]), '头像最短边小于 64 像素被拒绝');
    unlink($small);

    $largeHeader = tempnam($root, 'large-header-');
    $pngHeader = static fn (int $width, int $height): string => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR'
        . pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0) . pack('N', 0);
    file_put_contents($largeHeader, $pngHeader(9000, 64));
    profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, null,
        ['error' => UPLOAD_ERR_OK, 'tmp_name' => $largeHeader]), '头像最长边超过 8192 像素被拒绝');
    file_put_contents($largeHeader, $pngHeader(2000, 2000));
    $previousMemoryLimit = (string) ini_get('memory_limit');
    try {
        ini_set('memory_limit', '128M');
        $atLimit = ShMemberProfileAvatar::inspect(['error' => UPLOAD_ERR_OK, 'tmp_name' => $largeHeader]);
        profile_storage_check($atLimit !== null && $atLimit['width'] === 2000 && $atLimit['height'] === 2000,
            '4 百万像素上限在 128 MiB worker 预算内可接受');
        ini_set('memory_limit', '64M');
        profile_storage_reject(422, fn () => ShMemberProfileAvatar::inspect(
            ['error' => UPLOAD_ERR_OK, 'tmp_name' => $largeHeader]), '低 memory_limit 下 GD 预估预算拒绝图片');
    } finally {
        ini_set('memory_limit', $previousMemoryLimit);
    }
    file_put_contents($largeHeader, $pngHeader(2200, 2000));
    profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, null,
        ['error' => UPLOAD_ERR_OK, 'tmp_name' => $largeHeader]), '头像总像素超过 400 万被拒绝');
    file_put_contents($largeHeader, $pngHeader(4000, 4000));
    profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, null,
        ['error' => UPLOAD_ERR_OK, 'tmp_name' => $largeHeader]), '超大头像像素总数被拒绝');
    unlink($largeHeader);

    $oversize = tempnam($root, 'oversize-');
    file_put_contents($oversize, str_repeat('x', 5 * 1024 * 1024 + 1));
    profile_storage_reject(422, fn () => sh_member_profile_update(10, 99010, null,
        ['error' => UPLOAD_ERR_OK, 'tmp_name' => $oversize]), '超过 5 MiB 的上传被拒绝');
    unlink($oversize);

    $png = tempnam($root, 'source-');
    $source = imagecreatetruecolor(200, 100);
    $blue = imagecolorallocate($source, 20, 90, 220);
    imagefill($source, 0, 0, $blue);
    imagepng($source, $png);
    imagedestroy($source);
    $upload = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'name' => '../../client-name.php'];
    $beforeHeadpic = $updated['headpic'];
    $saved = sh_member_profile_update(10, 99010, null, $upload);
    profile_storage_check((bool) preg_match('~\Auploads/media/avatars/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9]{2}/[a-f0-9]{32}\.jpg\z~D', $saved['headpic']),
        '头像路径为规范日期分层的随机 JPEG');
    $stored = $root . '/' . $saved['headpic'];
    $info = getimagesize($stored);
    profile_storage_check($saved['nickname'] === '春山书友' && $saved['headpic'] !== $beforeHeadpic
        && is_array($info) && $info[0] === 384 && $info[1] === 384 && $info[2] === IMAGETYPE_JPEG,
        '只提交头像时保留昵称并输出中心裁切的 384×384 JPEG');
    profile_storage_check($readWorks() === $originalWorks, '只换头像不改写作品');
    profile_storage_check((fileperms($stored) & 0777) === 0644, '最终 JPEG 以 0644 权限发布');
    profile_storage_check(is_file($root . '/' . $beforeHeadpic), '新头像提交后仍保留旧头像');
    profile_storage_check(glob(dirname($stored) . '/.pending-*') === [], '头像提交后临时文件已清理');
    profile_storage_reject(429, fn () => sh_member_profile_update(10, 99010, null, $upload),
        '头像写入共享 60 秒限频');

    $db->exec('UPDATE ay_member_profile_rate SET avatar_after=0,nickname_after=0 WHERE member_id=10');
    $jpeg = tempnam($root, 'oriented-');
    $orientedSource = imagecreatetruecolor(160, 80);
    imagefill($orientedSource, 0, 0, imagecolorallocate($orientedSource, 240, 20, 20));
    imagefilledrectangle($orientedSource, 80, 0, 159, 79, imagecolorallocate($orientedSource, 20, 40, 240));
    imagejpeg($orientedSource, $jpeg, 100);
    imagedestroy($orientedSource);
    $jpegBytes = file_get_contents($jpeg);
    $tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1)
        . pack('vvV', 0x0112, 3, 1) . pack('v', 6) . "\0\0" . pack('V', 0);
    $exif = "Exif\0\0" . $tiff;
    $app1 = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
    file_put_contents($jpeg, substr($jpegBytes, 0, 2) . $app1 . substr($jpegBytes, 2));
    $orientedUpload = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $jpeg, 'name' => 'portrait.jpeg'];
    $combined = sh_member_profile_update(10, 99010, '松风读者', $orientedUpload);
    $orientedOutput = imagecreatefromjpeg($root . '/' . $combined['headpic']);
    $topPixel = imagecolorat($orientedOutput, 192, 48);
    $bottomPixel = imagecolorat($orientedOutput, 192, 336);
    $topIsRed = (($topPixel >> 16) & 0xFF) > (($topPixel >> 8) & 0xFF) * 2;
    $bottomIsBlue = ($bottomPixel & 0xFF) > (($bottomPixel >> 16) & 0xFF) * 2;
    imagedestroy($orientedOutput);
    profile_storage_check($combined['nickname'] === '松风读者'
        && $combined['headpic'] !== $saved['headpic'] && $topIsRed && $bottomIsBlue,
        '双字段更新昵称和头像，并尊重 JPEG EXIF 手机方向');
    profile_storage_check($readWorks() === $originalWorks, '同时更改昵称和头像也保留原始作品署名和归属');
    $db->exec('UPDATE ay_member_profile_rate SET nickname_after=0 WHERE member_id=10');
    $displayNickname = '松风＋读者';
    $displayResult = sh_member_profile_update(10, 99010, $displayNickname, null);
    profile_storage_check($displayResult['nickname'] === $displayNickname
        && $db->query('SELECT nickname FROM ay_member WHERE id=10')->fetchColumn() === $displayNickname,
        '身份比较归一化不改写合法昵称的显示原文');
    unlink($png);
    unlink($jpeg);
} finally {
    profile_storage_remove_tree($root);
}
