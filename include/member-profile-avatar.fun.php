<?php
declare(strict_types=1);

/** Normalizes and stores a safe final JPEG, never the submitted bytes. */
final class ShMemberProfileAvatar
{
    private const int MAX_BYTES = 5242880;
    private const int MAX_EDGE = 8192;
    private const int MAX_PIXELS = 4000000;
    private const int ESTIMATED_DECODE_BYTES_PER_PIXEL = 12;
    private const int DECODE_FIXED_OVERHEAD_BYTES = 8388608;
    private const int MEMORY_BUDGET_PERCENT = 75;
    private const int OUTPUT_EDGE = 384;

    /** @return array{path:string,type:int,width:int,height:int} expected decoded image */
    public static function inspect(?array $file): ?array
    {
        if ($file === null) {
            return null;
        }
        $error = $file['error'] ?? null;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
            throw new ShMemberProfileException('头像上传失败，请重新选择 JPG、PNG 或 WebP 图片。', 422);
        }
        $path = $file['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($path)) {
            throw new ShMemberProfileException('头像上传无效，请重新选择图片。', 422);
        }
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new ShMemberProfileException('头像文件不能超过 5 MiB。', 422);
        }
        $info = self::ignoreExpectedWarning(static fn () => getimagesize($path));
        if (!is_array($info) || !in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new ShMemberProfileException('头像格式无效，请上传 JPG、PNG 或 WebP 图片。', 422);
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 64 || $height < 64 || $width > self::MAX_EDGE || $height > self::MAX_EDGE
            || $width * $height > self::MAX_PIXELS) {
            throw new ShMemberProfileException('头像尺寸需为每边 64–8192 像素，且总像素不超过 400 万。', 422);
        }
        if (!self::fitsDecodeMemoryBudget($width * $height)) {
            throw new ShMemberProfileException('头像超出当前服务器安全处理范围，请尝试更小尺寸图片。', 422);
        }
        return ['path' => $path, 'type' => (int) $info[2], 'width' => $width, 'height' => $height];
    }

    public static function store(string $root, array $image): string
    {
        $source = self::decode($image);
        try {
            $source = self::orient($source, (int) $image['type'] === IMAGETYPE_JPEG ? self::jpegOrientation($image['path']) : 1);
            $width = imagesx($source);
            $height = imagesy($source);
            $side = min($width, $height);
            $left = intdiv($width - $side, 2);
            $top = intdiv($height - $side, 2);
            $output = imagecreatetruecolor(self::OUTPUT_EDGE, self::OUTPUT_EDGE);
            if ($output === false) {
                throw new ShMemberProfileException('头像暂时无法处理，请稍后重试。', 503);
            }
            try {
                imagealphablending($output, true);
                $white = imagecolorallocate($output, 255, 255, 255);
                imagefill($output, 0, 0, $white);
                if (!imagecopyresampled($output, $source, 0, 0, $left, $top, self::OUTPUT_EDGE, self::OUTPUT_EDGE, $side, $side)) {
                    throw new ShMemberProfileException('头像暂时无法处理，请稍后重试。', 503);
                }
                return self::writeJpeg($root, $output);
            } finally {
                imagedestroy($output);
            }
        } finally {
            imagedestroy($source);
        }
    }

    public static function discard(string $root, string $relative): void
    {
        if (preg_match('~\Auploads/media/avatars/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9]{2}/[a-f0-9]{32}\.jpg\z~D', $relative) !== 1) {
            return;
        }
        $rootPath = realpath($root);
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($rootPath !== false && is_file($path) && !is_link($path)) {
            $real = realpath($path);
            if ($real !== false && str_starts_with($real, $rootPath . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'avatars' . DIRECTORY_SEPARATOR)) {
                self::ignoreExpectedWarning(static fn () => unlink($real));
            }
        }
    }

    private static function decode(array $image): GdImage
    {
        $decoder = match ((int) $image['type']) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            default => '',
        };
        if ($decoder === '' || !function_exists($decoder)) {
            throw new ShMemberProfileException('当前图片格式暂不支持。', 422);
        }
        $source = self::ignoreExpectedWarning(static fn () => $decoder($image['path']));
        if (!$source instanceof GdImage) {
            throw new ShMemberProfileException('头像图片无法解码，请换一张图片重试。', 422);
        }
        return $source;
    }

    private static function orient(GdImage $source, int $orientation): GdImage
    {
        if ($orientation === 1) {
            return $source;
        }
        if (in_array($orientation, [2, 5, 7], true) && !imageflip($source, IMG_FLIP_HORIZONTAL)) {
            throw new ShMemberProfileException('头像方向处理失败。', 422);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($orientation === 4 && !imageflip($source, IMG_FLIP_VERTICAL)) {
            throw new ShMemberProfileException('头像方向处理失败。', 422);
        }
        if ($angle === 0) {
            return $source;
        }
        $rotated = imagerotate($source, $angle, imagecolorallocatealpha($source, 255, 255, 255, 0));
        if (!$rotated instanceof GdImage) {
            throw new ShMemberProfileException('头像方向处理失败。', 422);
        }
        imagedestroy($source);
        return $rotated;
    }

    private static function writeJpeg(string $root, GdImage $image): string
    {
        $rootPath = realpath($root);
        if ($rootPath === false) {
            throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
        }
        $date = date('Y/m');
        try {
            $name = bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            throw new ShMemberProfileException('头像暂时无法保存，请稍后重试。', 503, $error);
        }
        $relative = 'uploads/media/avatars/' . $date . '/' . substr($name, 0, 2) . '/' . $name . '.jpg';
        $directory = $rootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, dirname($relative));
        self::ensureDirectory($root, $directory);
        $temporary = self::ignoreExpectedWarning(static fn () => tempnam($directory, '.pending-'));
        if ($temporary === false) {
            throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
        }
        $final = $rootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        try {
            if (dirname(realpath($temporary) ?: $temporary) !== (realpath($directory) ?: $directory)
                || !self::ignoreExpectedWarning(static fn () => imagejpeg($image, $temporary, 82))
                || !is_file($temporary) || filesize($temporary) < 100) {
                throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
            }
            if (!self::ignoreExpectedWarning(static fn () => link($temporary, $final))) {
                throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
            }
            if (!self::ignoreExpectedWarning(static fn () => chmod($final, 0644))) {
                self::ignoreExpectedWarning(static fn () => unlink($final));
                throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
            }
            return $relative;
        } finally {
            if (is_file($temporary)) {
                self::ignoreExpectedWarning(static fn () => unlink($temporary));
            }
        }
    }

    private static function ensureDirectory(string $root, string $directory): void
    {
        $rootPath = realpath($root);
        if ($rootPath === false) {
            throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
        }
        $relative = substr($directory, strlen($rootPath) + 1);
        $cursor = $rootPath;
        foreach (explode(DIRECTORY_SEPARATOR, $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new ShMemberProfileException('头像存储路径无效。', 503);
            }
            $cursor .= DIRECTORY_SEPARATOR . $part;
            if (is_link($cursor)) {
                throw new ShMemberProfileException('头像存储路径无效。', 503);
            }
            $created = is_dir($cursor) || self::ignoreExpectedWarning(static fn () => mkdir($cursor, 0755));
            if (!$created && !is_dir($cursor)) {
                throw new ShMemberProfileException('头像存储暂不可用，请稍后重试。', 503);
            }
            if (!self::insideRoot($rootPath, $cursor)) {
                throw new ShMemberProfileException('头像存储路径无效。', 503);
            }
        }
        if (!is_writable($cursor)) {
            throw new ShMemberProfileException('头像存储路径无效。', 503);
        }
    }

    private static function insideRoot(string $root, string $path): bool
    {
        $real = realpath($path);
        return $real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    private static function jpegOrientation(string $path): int
    {
        $bytes = self::ignoreExpectedWarning(static fn () => file_get_contents($path));
        if (!is_string($bytes) || strlen($bytes) < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return 1;
        }
        $length = strlen($bytes);
        for ($offset = 2; $offset + 4 <= $length;) {
            if (ord($bytes[$offset]) !== 0xFF) {
                break;
            }
            while ($offset < $length && ord($bytes[$offset]) === 0xFF) { $offset++; }
            if ($offset >= $length) { break; }
            $marker = ord($bytes[$offset++]);
            if ($marker === 0xDA || $marker === 0xD9) { break; }
            if (in_array($marker, [0x01, 0xD8, 0xD0, 0xD1, 0xD2, 0xD3, 0xD4, 0xD5, 0xD6, 0xD7], true)) { continue; }
            $segmentLength = unpack('n', substr($bytes, $offset, 2))[1] ?? 0;
            if ($segmentLength < 2 || $offset + $segmentLength > $length) { break; }
            $segment = substr($bytes, $offset + 2, $segmentLength - 2);
            if ($marker === 0xE1 && str_starts_with($segment, "Exif\0\0")) {
                return self::parseExifOrientation(substr($segment, 6));
            }
            $offset += $segmentLength;
        }
        return 1;
    }

    private static function parseExifOrientation(string $tiff): int
    {
        if (strlen($tiff) < 8) { return 1; }
        $little = substr($tiff, 0, 2) === 'II';
        if (!$little && substr($tiff, 0, 2) !== 'MM') { return 1; }
        $short = static fn (string $bytes): int => unpack($little ? 'v' : 'n', $bytes)[1] ?? 0;
        $long = static fn (string $bytes): int => unpack($little ? 'V' : 'N', $bytes)[1] ?? 0;
        if ($short(substr($tiff, 2, 2)) !== 42) { return 1; }
        $ifd = $long(substr($tiff, 4, 4));
        if ($ifd < 8 || $ifd + 2 > strlen($tiff)) { return 1; }
        $count = min($short(substr($tiff, $ifd, 2)), 128);
        for ($index = 0; $index < $count; $index++) {
            $entry = $ifd + 2 + 12 * $index;
            if ($entry + 12 > strlen($tiff)) { return 1; }
            if ($short(substr($tiff, $entry, 2)) === 0x0112 && $short(substr($tiff, $entry + 2, 2)) === 3
                && $long(substr($tiff, $entry + 4, 4)) === 1) {
                $orientation = $short(substr($tiff, $entry + 8, 2));
                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }
        return 1;
    }

    private static function fitsDecodeMemoryBudget(int $pixels): bool
    {
        $limit = self::configuredMemoryLimitBytes();
        if ($limit === null) {
            return true;
        }
        $budget = intdiv($limit, 100) * self::MEMORY_BUDGET_PERCENT;
        $estimate = $pixels * self::ESTIMATED_DECODE_BYTES_PER_PIXEL + self::DECODE_FIXED_OVERHEAD_BYTES;
        return $estimate <= $budget && memory_get_usage(true) <= $budget - $estimate;
    }

    private static function configuredMemoryLimitBytes(): ?int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '-1') {
            return null;
        }
        if (preg_match('~\A([0-9]+)\s*([KMG]?)\z~iD', $value, $match) !== 1) {
            return 0;
        }
        $suffix = strtoupper($match[2] ?? '');
        $multiplier = match ($suffix) {
            'K' => 1024,
            'M' => 1048576,
            'G' => 1073741824,
            default => 1,
        };
        $amount = (int) $match[1];
        if ($amount > intdiv(PHP_INT_MAX, $multiplier)) {
            return PHP_INT_MAX;
        }
        return $amount * $multiplier;
    }

    private static function ignoreExpectedWarning(callable $operation): mixed
    {
        set_error_handler(static fn (int $severity): bool => $severity === E_WARNING, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
