<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubLikeId = (int) ($content['id'] ?? 0);
$clubLikeCount = max(0, (int) ($content['like_count'] ?? 0));
$clubLikePressed = (bool) ($content['liked'] ?? false);
$clubLikeAction = (string) ($content['likeUrl'] ?? '');
$clubLikeLoginUrl = (string) ($content['likeLoginUrl'] ?? '');
$clubLikeCsrf = (string) ($content['likeCsrf'] ?? $data['csrf'] ?? '');
$clubLikeRequestKey = (string) ($content['likeRequestKey'] ?? '');
$clubLikeCanPost = ($canWrite ?? false) && $clubLikeId > 0 && $clubLikeAction !== '' && $clubLikeCsrf !== '' && $clubLikeRequestKey !== '';
$clubLikeCanLogin = ($viewer ?? null) === null && ($writeEnabled ?? false) && $clubLikeLoginUrl !== '';
$clubLikeUnavailable = ($writeEnabled ?? false) ? '点赞功能暂未开放' : '书友圈暂时停写，仍可浏览';
$clubLikeLabel = $clubLikePressed
    ? '已点赞，' . $clubLikeCount . ' 个赞，点击取消'
    : ($clubLikeCanLogin ? '登录后点赞' : '点赞') . '，' . $clubLikeCount . ' 个赞';
?>
<div class="club-like-control" data-club-like-control data-target-type="<?= sh_club_e($clubLikeType) ?>" data-target-id="<?= $clubLikeId ?>">
    <?php if ($clubLikeCanPost): ?>
        <form method="post" action="<?= sh_club_e($clubLikeAction) ?>" data-club-like-form>
            <input type="hidden" name="csrf" value="<?= sh_club_e($clubLikeCsrf) ?>">
            <input type="hidden" name="target_type" value="<?= sh_club_e($clubLikeType) ?>">
            <input type="hidden" name="target_id" value="<?= $clubLikeId ?>">
            <input type="hidden" name="request_key" value="<?= sh_club_e($clubLikeRequestKey) ?>">
            <button class="club-feed-action club-like-button" type="submit" data-club-like-toggle disabled aria-pressed="<?= $clubLikePressed ? 'true' : 'false' ?>" aria-label="<?= sh_club_e($clubLikeLabel) ?>">
    <?php elseif ($clubLikeCanLogin): ?>
        <a class="club-feed-action club-like-button" href="<?= sh_club_e($clubLikeLoginUrl) ?>" data-club-like-login aria-label="<?= sh_club_e($clubLikeLabel) ?>">
    <?php else: ?>
        <button class="club-feed-action club-like-button club-feed-action--unavailable" type="button" disabled title="<?= sh_club_e($clubLikeUnavailable) ?>" aria-label="<?= sh_club_e($clubLikeLabel . '，' . $clubLikeUnavailable) ?>">
    <?php endif; ?>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.8 5.6a5 5 0 0 0-7.1 0L12 7.3l-1.7-1.7a5 5 0 1 0-7.1 7.1L12 21l8.8-8.3a5 5 0 0 0 0-7.1Z"/></svg>
            <span data-club-like-label><?= $clubLikePressed ? '已点赞' : '点赞' ?></span><span class="club-like-count" data-club-like-count<?= $clubLikeCount === 0 ? ' hidden' : '' ?>><?= $clubLikeCount ?></span>
            <?php if (!$clubLikeCanPost && !$clubLikeCanLogin && $clubLikeCount === 0): ?>
                <small class="club-feed-action-badge" aria-hidden="true"><?= ($writeEnabled ?? false) ? '未开放' : '只读' ?></small>
            <?php endif; ?>
    <?php if ($clubLikeCanPost): ?>
            </button>
        </form>
    <?php elseif ($clubLikeCanLogin): ?>
        </a>
    <?php else: ?>
        </button>
    <?php endif; ?>
</div>
