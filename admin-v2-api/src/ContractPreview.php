<?php
declare(strict_types=1);

namespace Shan\AdminV2;

/** Fixed-layout page images. The renderer receives bytes, never a server path or a URL. */
final class ContractPreview
{
    private const INPUT_LIMIT = 2097152;
    private const OUTPUT_LIMIT = 8388608;
    private const UNAVAILABLE = '合同排版服务暂不可用，请稍后重试。已有原件可下载后用 WPS 打开。';

    public static function read(string $path): string
    {
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new HttpException(409, '合同文件无法读取，请核对存档。');
        }
        $bytes = file_get_contents($path, false, null, 0, self::INPUT_LIMIT + 1);
        if (!is_string($bytes) || !str_starts_with($bytes, "PK\x03\x04") || strlen($bytes) > self::INPUT_LIMIT) {
            throw new HttpException(409, '合同文件格式或大小不适合在线预览。');
        }
        return $bytes;
    }

    /** Same substitution function as signing, without writing a draft to the archive. */
    public static function draftXml(array $snapshot): string
    {
        foreach (['contract_date','contract_no','author_name','pen_name','mobile','qq','username','book_title','book_id'] as $key) {
            if (!is_scalar($snapshot[$key] ?? null)) {
                throw new HttpException(409, '签约快照字段不完整，无法预览。');
            }
        }
        $zip = new \ZipArchive();
        if ($zip->open(book_contract_template_path(), \ZipArchive::RDONLY) !== true) {
            throw new HttpException(409, '合同模板无法读取。');
        }
        try {
            $body = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }
        $xml = is_string($body) ? book_contract_replace_red_fields($body, $snapshot) : false;
        if (!$xml || strlen($xml) > self::INPUT_LIMIT) {
            throw new HttpException(409, '无法生成预览稿，请核对合同模板。');
        }
        return $xml;
    }

    /** Network-order lengths. Wait for capacity before disclosing any document bytes. */
    public static function render(string $docx, string $xml): array
    {
        $path = getenv('ADMIN_V2_CONTRACT_PREVIEW_SOCKET') ?: dirname(__DIR__) . '/var/contract-preview.sock';
        $socket = @stream_socket_client('unix://' . $path, $errno, $error, 1);
        if (!$socket) {
            throw new HttpException(503, self::UNAVAILABLE);
        }
        try {
            stream_set_timeout($socket, 3);
            $ready = self::receive($socket, 1);
            if ($ready === 'B') {
                throw new HttpException(503, '另一份合同正在排版，请稍后重试。');
            }
            if ($ready !== 'R') {
                throw new HttpException(503, self::UNAVAILABLE);
            }
            $packet = pack('NN', strlen($docx), strlen($xml)) . $docx . $xml;
            for ($offset = 0; $offset < strlen($packet); $offset += $sent) {
                $sent = @fwrite($socket, substr($packet, $offset, 65536));
                if (!$sent) {
                    throw new HttpException(503, self::UNAVAILABLE);
                }
            }
            stream_set_timeout($socket, 20);
            $count = ord(self::receive($socket, 1));
            if ($count === 0 || $count > 12) {
                throw new HttpException(503, self::UNAVAILABLE);
            }
            stream_set_timeout($socket, 3);
            $remaining = self::OUTPUT_LIMIT;
            $pages = [];
            for ($i = 0; $i < $count; ++$i) {
                $length = unpack('N', self::receive($socket, 4))[1];
                if ($length < 32 || $length > $remaining) {
                    throw new HttpException(503, self::UNAVAILABLE);
                }
                $remaining -= $length;
                $image = self::receive($socket, $length);
                if (!str_starts_with($image, "\x89PNG\r\n\x1a\n")) {
                    throw new HttpException(503, self::UNAVAILABLE);
                }
                $pages[] = base64_encode($image);
            }
            return $pages;
        } finally {
            fclose($socket);
        }
    }

    private static function receive($socket, int $length): string
    {
        $bytes = stream_get_contents($socket, $length);
        if (!is_string($bytes) || strlen($bytes) !== $length) {
            throw new HttpException(503, self::UNAVAILABLE);
        }
        return $bytes;
    }
}
