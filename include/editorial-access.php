<?php
declare(strict_types=1);

/** Shared meaning of the published legacy role code and assignable notice grant. */
final class ShanEditorialAccess
{
    public const CHIEF_ROLE = 'R103';
    public const MESSAGE_LEVEL = '/admin/Member/authorMessage';

    public static function isFounder(string $id, string $ucode): bool
    {
        return $id === '1' && $ucode === '10001';
    }

    /** Pass only live memberships joined to existing role definitions. */
    public static function isChief(array $roles): bool
    {
        return in_array(self::CHIEF_ROLE, $roles, true);
    }
}
