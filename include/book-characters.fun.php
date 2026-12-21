<?php

const SH_BOOK_CHARACTER_LIMIT = 12;
const SH_BOOK_CHARACTER_AVATAR_BYTES = 2 * 1024 * 1024;

function sh_book_characters_ready($db, $connection = 'master')
{
    $result = $db->query("select 1 from information_schema.TABLES
        where TABLE_SCHEMA=database() and TABLE_NAME='ay_book_characters'", $connection);
    $ready = (bool) $result->fetch_assoc();
    $result->free();
    return $ready;
}

function sh_book_character_avatar_path($value, int $bookId): string
{
    $pattern = '~\A/uploads/thumb/characters/' . $bookId . '/[a-f0-9]{32}\.png\z~';
    return is_string($value) && preg_match($pattern, $value) ? $value : '';
}

function sh_book_character_avatar_url(string $path): string
{
    return $path === '' ? '' : ico($path, 1);
}

function sh_book_character_e(string $text): string
{
    // 作者端还会解析模板标签，花括号需与 HTML 一起转义。
    return strtr(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), array('{' => '&#123;', '}' => '&#125;'));
}

function sh_book_characters_decode($json, int $bookId): array
{
    $rows = json_decode((string) $json, true);
    if (!is_array($rows)) return array();
    $cards = array();
    foreach (array_slice($rows, 0, SH_BOOK_CHARACTER_LIMIT) as $row) {
        if (!is_string($row['name'] ?? null) || trim($row['name']) === '') continue;
        $cards[] = array(
            'name' => $row['name'],
            'role' => is_string($row['role'] ?? null) ? $row['role'] : '',
            'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
            'avatar' => sh_book_character_avatar_path($row['avatar'] ?? null, $bookId),
        );
    }
    return $cards;
}

function sh_book_characters_public($db, int $bookId): array
{
    if ($bookId <= 0 || !sh_book_characters_ready($db, 'slave')) return array();
    $row = $db->one("select r.cards from ay_book_characters r inner join ay_content c on c.id=r.book_id
        where c.id=$bookId and c.status=1 and c.mcode=18 limit 1", 1);
    $cards = sh_book_characters_decode($row['cards'] ?? '', $bookId);
    foreach ($cards as &$card) {
        $card['avatar'] = sh_book_character_avatar_url($card['avatar']);
    }
    return $cards;
}

function sh_book_characters_editor($db, int $bookId): array
{
    $result = $db->query("select revision,cards from ay_book_characters where book_id=$bookId limit 1");
    $row = $result->fetch_assoc();
    $result->free();
    return array(
        'revision' => (int) ($row['revision'] ?? 0),
        'cards' => sh_book_characters_decode($row['cards'] ?? '', $bookId),
    );
}

class ShBookCharacterEditException extends RuntimeException
{
}

function sh_book_character_field($value, int $limit, string $label): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new ShBookCharacterEditException($label . '格式有误。');
    }
    $value = str_replace(array("\r\n", "\r"), "\n", $value);
    $value = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
    if (mb_strlen($value, 'UTF-8') > $limit) {
        throw new ShBookCharacterEditException($label . '最多填写 ' . $limit . ' 字。');
    }
    return $value;
}

// 用表单行号索引当前版本的头像，不接收客户端提供的头像路径。
function sh_book_characters_form(array $post, array $current): array
{
    $revision = filter_var($post['characters_revision'] ?? null, FILTER_VALIDATE_INT);
    if (($post['characters_complete'] ?? '') !== '1' || $revision === false) {
        throw new ShBookCharacterEditException('未收到完整的角色卡表单，请检查头像大小后重试。');
    }
    if ($revision !== $current['revision']) {
        throw new ShBookCharacterEditException('角色卡已被修改，请刷新作品信息后重试。');
    }
    $rows = $post['characters'] ?? array();
    if (!is_array($rows) || count($rows) > SH_BOOK_CHARACTER_LIMIT) {
        throw new ShBookCharacterEditException('每部作品最多保存 ' . SH_BOOK_CHARACTER_LIMIT . ' 张角色卡。');
    }
    $cards = array();
    foreach ($rows as $index => $row) {
        if (!is_int($index) || $index < 0 || !is_array($row)) {
            throw new ShBookCharacterEditException('角色卡数据有误。');
        }
        $name = sh_book_character_field($row['name'] ?? '', 40, '角色名称');
        if ($name === '') throw new ShBookCharacterEditException('请填写每张角色卡的名称。');
        $avatarIndex = $row['avatar_source_index'] ?? ($current['cards'] ? $index : -1);
        if (is_string($avatarIndex) && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/D', $avatarIndex)) {
            $avatarIndex = (int) $avatarIndex;
        }
        if (!is_int($avatarIndex) || $avatarIndex < -1
            || ($avatarIndex >= 0 && (!$current['cards'] || $avatarIndex >= count($current['cards'])))) {
            throw new ShBookCharacterEditException('角色卡头像来源有误。');
        }
        $cards[$index] = array(
            'name' => $name,
            'role' => sh_book_character_field($row['role'] ?? '', 30, '角色身份'),
            'description' => sh_book_character_field($row['description'] ?? '', 500, '角色介绍'),
            'avatar' => ($row['remove_avatar'] ?? '') === '1' || $avatarIndex < 0
                ? '' : ($current['cards'][$avatarIndex]['avatar'] ?? ''),
        );
    }
    return $cards;
}

function sh_book_character_upload(int $bookId, $tmp): string
{
    if (!is_string($tmp) || !is_uploaded_file($tmp) || filesize($tmp) > SH_BOOK_CHARACTER_AVATAR_BYTES) {
        throw new ShBookCharacterEditException('请上传 2 MB 以内的角色头像。');
    }
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP), true)
        || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 4096) {
        throw new ShBookCharacterEditException('角色头像须为 JPG、PNG 或 WebP，边长不能超过 4096 像素。');
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new ShBookCharacterEditException('站点暂时无法处理头像，请联系管理员。');
    }
    $image = @imagecreatefromstring(file_get_contents($tmp));
    if (!$image) throw new ShBookCharacterEditException('无法读取该头像，请重新选择图片。');

    $size = 256;
    $avatar = imagecreatetruecolor($size, $size);
    imagealphablending($avatar, false);
    imagesavealpha($avatar, true);
    $side = min($info[0], $info[1]);
    imagecopyresampled($avatar, $image, 0, 0, intdiv($info[0] - $side, 2), intdiv($info[1] - $side, 2),
        $size, $size, $side, $side);
    imagedestroy($image);

    // 仅公开重新编码的方形头像，避免保存原文件名和图片元数据。
    $dir = '/uploads/thumb/characters/' . $bookId;
    $path = $dir . '/' . bin2hex(random_bytes(16)) . '.png';
    if (!is_dir(ROOT_PATH . $dir) && !@mkdir(ROOT_PATH . $dir, 0755, true) && !is_dir(ROOT_PATH . $dir)) {
        throw new ShBookCharacterEditException('无法保存角色头像，请联系管理员。');
    }
    $saved = @imagepng($avatar, ROOT_PATH . $path);
    imagedestroy($avatar);
    if (!$saved || !@filesize(ROOT_PATH . $path)) {
        @unlink(ROOT_PATH . $path);
        throw new ShBookCharacterEditException('角色头像保存失败，请重试。');
    }
    return $path;
}

function sh_book_characters_save_new($db, int $bookId, int $ownerId, array $post, array $files): void
{
    $post['characters_revision'] = '0';
    if (!isset($post['character_editor']) || $post['character_editor'] !== '1') {
        throw new ShBookCharacterEditException('角色卡表单标记无效，请刷新后重试。');
    }
    $current = array('revision' => 0, 'cards' => array());
    $cards = sh_book_characters_form($post, $current);
    if (!$cards) return;
    $created = array();
    try {
        foreach ($cards as $index => &$card) {
            $uploadError = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError === UPLOAD_ERR_NO_FILE) continue;
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new ShBookCharacterEditException('角色头像上传失败，请检查文件大小后重试。');
            }
            $card['avatar'] = sh_book_character_upload($bookId, $files['tmp_name'][$index] ?? null);
            $created[] = $card['avatar'];
        }
        unset($card);
        $sqlCards = author_sql_text(json_encode(array_values($cards), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $changed = $db->amd("insert into ay_book_characters (book_id,cards)
            select id,$sqlCards from ay_content where id=$bookId and uid=$ownerId and mcode=18
            on duplicate key update revision=ay_book_characters.revision", null, true);
        if ($changed !== 1) throw new ShBookCharacterEditException('角色卡保存失败，请重试。');
    } catch (Throwable $error) {
        foreach ($created as $path) @unlink(ROOT_PATH . $path);
        throw $error;
    }
}

function sh_book_characters_save($db, int $bookId, int $ownerId, array $post, array $files, bool $manageTransaction = true): array
{
    $current = sh_book_characters_editor($db, $bookId);
    $cards = sh_book_characters_form($post, $current);
    $created = array();
    try {
        foreach ($cards as $index => &$card) {
            $uploadError = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError === UPLOAD_ERR_NO_FILE) continue;
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new ShBookCharacterEditException('角色头像上传失败，请检查文件大小后重试。');
            }
            $card['avatar'] = sh_book_character_upload($bookId, $files['tmp_name'][$index] ?? null);
            $created[] = $card['avatar'];
        }
        unset($card);

        $revision = $current['revision'];
        $sqlCards = author_sql_text(json_encode(array_values($cards), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($revision === 0) {
            $changed = $db->amd("insert into ay_book_characters (book_id,cards)
                select id,$sqlCards from ay_content where id=$bookId and uid=$ownerId and mcode=18
                on duplicate key update revision=ay_book_characters.revision");
        } else {
            $changed = $db->amd("update ay_book_characters r inner join ay_content c on c.id=r.book_id
                set r.cards=$sqlCards,r.revision=r.revision+1
                where c.id=$bookId and c.uid=$ownerId and c.mcode=18 and r.revision=$revision");
        }
        if ($changed !== 1) {
            throw new ShBookCharacterEditException('角色卡已被修改，请刷新作品信息后重试。');
        }
    } catch (Throwable $error) {
        foreach ($created as $path) @unlink(ROOT_PATH . $path);
        throw $error;
    }
    $removed = array_diff(array_column($current['cards'], 'avatar'), array_column($cards, 'avatar'));
    if ($manageTransaction) {
        $db->query('COMMIT');
        foreach ($removed as $path) {
            if ($path !== '') @unlink(ROOT_PATH . $path);
        }
    }
    return array_values(array_filter($removed, 'strlen'));
}
