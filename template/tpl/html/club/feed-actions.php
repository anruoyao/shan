<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubActionRepostUrl = (string) ($actionRepostUrl ?? '');
$clubActionReplyUrl = (string) ($actionReplyUrl ?? '');
$clubRepostUnavailable = ($writeEnabled ?? false) ? '转发入口暂不可用' : '书友圈暂时停写，仍可浏览';
?>
<div class="club-feed-actions" role="group" aria-label="动态操作">
    <?php if ($clubActionRepostUrl !== ''): ?>
        <a class="club-feed-action" href="<?= sh_club_e($clubActionRepostUrl) ?>" aria-label="转发回复">
    <?php else: ?>
        <button class="club-feed-action club-feed-action--unavailable" type="button" data-club-coming-soon="<?= sh_club_e($clubRepostUnavailable) ?>" aria-label="转发回复，<?= sh_club_e($clubRepostUnavailable) ?>">
    <?php endif; ?>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m16.5 3.5 4 4-4 4M20.5 7.5H7a4 4 0 0 0-4 4v.5m4.5 8.5-4-4 4-4M3.5 16.5H17a4 4 0 0 0 4-4V12"/></svg>
        <span>转发回复</span>
    <?php if ($clubActionRepostUrl !== ''): ?></a><?php else: ?></button><?php endif; ?>
    <?php if ($clubActionReplyUrl !== ''): ?>
        <a class="club-feed-action" href="<?= sh_club_e($clubActionReplyUrl) ?>" aria-label="查看评论回复">
    <?php else: ?>
        <span class="club-feed-action club-feed-action--unavailable" aria-disabled="true">
    <?php endif; ?>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 4.5h12A3.5 3.5 0 0 1 21.5 8v6a3.5 3.5 0 0 1-3.5 3.5h-7L5 21v-3.6A3.5 3.5 0 0 1 2.5 14V8A3.5 3.5 0 0 1 6 4.5Z"/><path d="M7.5 9h9m-9 4H13"/></svg>
        <span>评论回复</span>
    <?php if ($clubActionReplyUrl !== ''): ?></a><?php else: ?></span><?php endif; ?>
    <?php require __DIR__ . '/like-control.php'; ?>
</div>
