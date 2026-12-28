<?php
declare(strict_types=1);

/** Shared meaning of the published legacy role code and assignable notice grant. */
final class ShanEditorialAccess
{
    public const CHIEF_ROLE = 'R103';
    public const MESSAGE_LEVEL = '/admin/Member/authorMessage';
    public const SHARED_REVIEW_LEVEL = '/admin/Sort/sharedReview';
    public const COVER_CHOICE_LEVEL = '/admin/Sort/chooseCover';
    public const COMMENT_REVIEW_LEVEL = '/admin/MemberComment/scopedModeration';
    public const WORKBENCH_LEVELS = [
        self::SHARED_REVIEW_LEVEL => '审校本区未分配稿件',
        self::COVER_CHOICE_LEVEL => '选用已发布封面素材',
        self::COMMENT_REVIEW_LEVEL => '审核分管作品评论及段评举报',
    ];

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
