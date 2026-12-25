<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use RuntimeException;

final class Database
{
    public static function connect(): PDO
    {
        $dsn = getenv('ADMIN_V2_DSN') ?: '';
        $username = getenv('ADMIN_V2_DB_USER') ?: '';
        $password = getenv('ADMIN_V2_DB_PASSWORD') ?: '';
        if ($dsn === '' || $username === '') {
            throw new RuntimeException('后台数据库未配置（ADMIN_V2_DSN / ADMIN_V2_DB_USER）。');
        }

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    public static function connectLegacy(): ?PDO
    {
        $dsn = getenv('ADMIN_V2_LEGACY_DSN') ?: '';
        if ($dsn === '') {
            return null;
        }
        $username = getenv('ADMIN_V2_LEGACY_DB_USER') ?: '';
        if ($username === '') {
            throw new RuntimeException('旧站只读连接未配置账号（ADMIN_V2_LEGACY_DB_USER）。');
        }
        return new PDO($dsn, $username, getenv('ADMIN_V2_LEGACY_DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    public static function legacyWriterConfigured(): bool
    {
        $dsn = (string) getenv('ADMIN_V2_LEGACY_WRITE_DSN');
        $user = (string) getenv('ADMIN_V2_LEGACY_WRITE_DB_USER');
        // Credentials differ, but both connections must address the same legacy database.
        return str_starts_with($dsn, 'mysql:') && $dsn === (string) getenv('ADMIN_V2_LEGACY_DSN')
            && $user !== '' && $user !== (string) getenv('ADMIN_V2_LEGACY_DB_USER')
            && $user !== (string) getenv('ADMIN_V2_DB_USER');
    }

    public static function connectLegacyWriter(): PDO
    {
        if (!self::legacyWriterConfigured()) {
            throw new HttpException(503, '作者状态写入连接未配置，或与旧站只读库地址不一致。');
        }
        try {
            return new PDO(
                (string) getenv('ADMIN_V2_LEGACY_WRITE_DSN'),
                (string) getenv('ADMIN_V2_LEGACY_WRITE_DB_USER'),
                getenv('ADMIN_V2_LEGACY_WRITE_DB_PASSWORD') ?: '',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                    PDO::ATTR_AUTOCOMMIT => true,
                    PDO::ATTR_TIMEOUT => 3,
                ]
            );
        } catch (\PDOException $error) {
            error_log('admin-v2 legacy author writer connection failed ' . (string) $error->getCode());
            throw new HttpException(503, '暂时无法连接作者状态写入库。');
        }
    }

    public static function bookDisplayWriterConfigured(): bool
    {
        $dsn = (string) getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DSN');
        $user = (string) getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DB_USER');
        return str_starts_with($dsn, 'mysql:') && $dsn === (string) getenv('ADMIN_V2_LEGACY_DSN')
            && $user !== '' && !in_array($user, [
                (string) getenv('ADMIN_V2_LEGACY_DB_USER'), (string) getenv('ADMIN_V2_DB_USER'),
                (string) getenv('ADMIN_V2_LEGACY_WRITE_DB_USER'),
            ], true);
    }

    public static function connectBookDisplayWriter(): PDO
    {
        if (!self::bookDisplayWriterConfigured()) {
            throw new HttpException(503, '作品展示写入连接未配置，或与旧站只读库地址不一致。');
        }
        try {
            return new PDO(
                (string) getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DSN'),
                (string) getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DB_USER'),
                getenv('ADMIN_V2_LEGACY_BOOK_WRITE_DB_PASSWORD') ?: '',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                    PDO::ATTR_AUTOCOMMIT => true,
                    PDO::ATTR_TIMEOUT => 3,
                ]
            );
        } catch (\PDOException $error) {
            error_log('admin-v2 book display writer connection failed ' . (string) $error->getCode());
            throw new HttpException(503, '暂时无法连接作品展示写入库。');
        }
    }

    /** Separate DB identity for the policy-controlled 90-day archive job. */
    public static function connectArchive(): PDO
    {
        $dsn = getenv('ADMIN_V2_ARCHIVE_DSN') ?: (getenv('ADMIN_V2_DSN') ?: '');
        $username = getenv('ADMIN_V2_ARCHIVE_DB_USER') ?: '';
        if ($dsn === '' || $username === '') {
            throw new RuntimeException('审计归档连接未配置（ADMIN_V2_ARCHIVE_DSN / ADMIN_V2_ARCHIVE_DB_USER）。');
        }
        return new PDO($dsn, $username, getenv('ADMIN_V2_ARCHIVE_DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }
}
