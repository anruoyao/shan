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
