<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubNotificationTabs = ['likes' => '赞和收藏', 'comments' => '评论和@', 'follows' => '新增关注'];
$clubNotificationTab = (string) ($data['notificationTab'] ?? 'all');
$clubNotificationCategory = $clubNotificationTabs[$clubNotificationTab] ?? null;
$clubNotificationUrls = $data['notificationUrls'] ?? [];
$clubNotificationItems = $data['notifications'] ?? [];
$clubNotificationReadAction = (string) ($data['notificationReadAction'] ?? '');
$clubNotificationCsrf = (string) ($data['csrf'] ?? '');
$clubNotificationCanRead = (bool) ($data['notificationCanRead'] ?? false)
    && ($viewer ?? null) !== null && $clubNotificationReadAction !== '' && $clubNotificationCsrf !== '';
$clubNotificationUnread = max(0, (int) ($data['notificationUnreadCount'] ?? $data['notificationCounts']['all'] ?? 0));
$clubNotificationStart = (string) ($data['startUrl'] ?? '');
$clubNotificationNext = (string) ($data['nextUrl'] ?? '');
$clubNotificationEmpty = match ($clubNotificationTab) {
    'likes' => '有人给你的动态点赞后，消息会显示在这里。',
    'comments' => '有人回复或转发你的动态后，消息会显示在这里。',
    'follows' => '关注功能暂未开放。',
    default => '有新的互动时，你可以在这里看到消息。',
};
?>
<section class="club-notifications" data-club-notification-center aria-labelledby="club-notification-heading">
    <header class="club-notification-head">
        <a class="club-notification-icon-button" href="<?= sh_club_e($clubNotificationCategory === null ? '/club/' : ($clubNotificationUrls['all'] ?? '/club/notifications/')) ?>" aria-label="<?= $clubNotificationCategory === null ? '返回书友圈' : '返回消息中心' ?>">
            <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m14.5 5-7 7 7 7"/></svg>
        </a>
        <h1 id="club-notification-heading"><?= sh_club_e($clubNotificationCategory ?? '消息中心') ?></h1>
        <?php if ($clubNotificationCanRead): ?>
            <details class="club-notification-menu">
                <summary class="club-notification-icon-button" aria-label="更多消息操作">
                    <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h.01m6.99 0h.01m6.99 0h.01"/></svg>
                </summary>
                <form class="club-notification-menu-panel" method="post" action="<?= sh_club_e($clubNotificationReadAction) ?>">
                    <input type="hidden" name="csrf" value="<?= sh_club_e($clubNotificationCsrf) ?>">
                    <input type="hidden" name="tab" value="<?= sh_club_e($clubNotificationTab) ?>">
                    <?php if ($clubNotificationUnread > 0): ?><button type="submit" data-club-notification-mark-all>全部标为已读</button>
                    <?php else: ?><button type="button" disabled>暂无未读消息</button><?php endif; ?>
                </form>
            </details>
        <?php else: ?>
            <button class="club-notification-icon-button" type="button" disabled aria-label="更多消息操作，当前没有可执行的操作">
                <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h.01m6.99 0h.01m6.99 0h.01"/></svg>
            </button>
        <?php endif; ?>
    </header>

    <nav class="club-notification-tabs" aria-label="消息分类">
        <?php foreach ($clubNotificationTabs as $clubCategory => $clubLabel): ?>
            <a class="club-notification-tab" href="<?= sh_club_e($clubNotificationUrls[$clubCategory] ?? '/club/notifications/?tab=' . $clubCategory) ?>" data-club-notification-tab="<?= $clubCategory ?>"<?= $clubNotificationTab === $clubCategory ? ' aria-current="page"' : '' ?>>
                <span class="club-notification-tab-icon club-notification-tab-icon--<?= $clubCategory ?>">
                    <?php if ($clubCategory === 'likes'): ?>
                        <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7.5 10.5h-3v10h3m0-10 4.5-7a1.5 1.5 0 0 1 2.5 1.2l-.7 4.8h4.8a2 2 0 0 1 2 2.4l-1.2 6.9a2 2 0 0 1-2 1.7h-6.1a4 4 0 0 1-2-.5l-1.8-1m0-8.5V19"/></svg>
                    <?php elseif ($clubCategory === 'comments'): ?>
                        <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 4.5h12a3.5 3.5 0 0 1 3.5 3.5v6a3.5 3.5 0 0 1-3.5 3.5h-7L5 21v-3.6A3.5 3.5 0 0 1 2.5 14V8A3.5 3.5 0 0 1 6 4.5Z"/><path d="M7.5 9.5h9m-9 3.5h6"/></svg>
                    <?php else: ?>
                        <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="9.5" cy="7.5" r="3.5"/><path d="M3 20v-1.5a4 4 0 0 1 4-4h5a4 4 0 0 1 4 4V20m3-13v6m-3-3h6"/></svg>
                    <?php endif; ?>
                </span>
                <span><?= sh_club_e($clubLabel) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="club-notification-section-head">
        <h2><?= $clubNotificationCategory === null ? '最新互动' : '消息列表' ?></h2>
        <div class="club-notification-section-tools">
            <a class="club-notification-all-link" href="<?= sh_club_e($clubNotificationUrls['all'] ?? '/club/notifications/') ?>" data-club-notification-tab="all"<?= $clubNotificationTab === 'all' ? ' aria-current="page"' : '' ?>>全部消息</a>
            <span><?= $clubNotificationUnread > 0 ? '共 ' . $clubNotificationUnread . ' 条未读' : '暂无未读' ?></span>
        </div>
    </div>

    <?php if ($clubNotificationItems === []): ?>
        <div class="club-surface club-notification-empty" data-club-notification-empty>
            <span class="club-notification-empty-icon">
                <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m3 13 3.5-8h11l3.5 8v4.5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM3.5 13h5l1.5 2.5h4l1.5-2.5h5"/></svg>
            </span>
            <h3><?= $clubNotificationStart !== '' ? '这一页没有更多消息' : '暂无消息' ?></h3>
            <p><?= sh_club_e($clubNotificationEmpty) ?></p>
        </div>
    <?php else: ?>
        <ul class="club-surface club-notification-list">
            <?php foreach ($clubNotificationItems as $clubNotification):
                $clubNotificationId = (int) ($clubNotification['id'] ?? 0);
                $clubNotificationRead = (bool) ($clubNotification['is_read'] ?? false);
                $clubNotificationName = trim($this->legacyText((string) ($clubNotification['nickname'] ?? ''))) ?: '书友';
                $clubNotificationAvatar = sh_club_image_url((string) ($clubNotification['headpic'] ?? ''));
                $clubNotificationMemberCode = (int) ($clubNotification['ucode'] ?? 0);
                $clubNotificationProfile = $clubNotificationMemberCode > 0 ? sh_club_profile_url($clubNotificationMemberCode) : '';
                $clubNotificationTime = (string) ($clubNotification['created_at'] ?? '');
                $clubNotificationExcerpt = (string) ($clubNotification['excerpt'] ?? '');
                $clubNotificationTargetUrl = (string) ($clubNotification['url'] ?? '');
                $clubNotificationBadge = trim((string) ($clubNotification['badge'] ?? (!empty($clubNotification['is_author']) ? '作者' : '')));
            ?>
                <li class="club-notification-item" data-club-notification-item data-notification-id="<?= $clubNotificationId ?>" data-notification-read="<?= $clubNotificationRead ? 'true' : 'false' ?>">
                    <?php if ($clubNotificationProfile !== ''): ?><a class="club-avatar club-avatar-link" href="<?= sh_club_e($clubNotificationProfile) ?>" aria-label="查看<?= sh_club_e($clubNotificationName) ?>的主页">
                        <?php if ($clubNotificationAvatar !== ''): ?><img src="<?= sh_club_e($clubNotificationAvatar) ?>" alt="" loading="lazy" decoding="async">
                        <?php else: ?>书<?php endif; ?>
                    </a><?php else: ?><span class="club-avatar" aria-hidden="true">
                        <?php if ($clubNotificationAvatar !== ''): ?><img src="<?= sh_club_e($clubNotificationAvatar) ?>" alt="" loading="lazy" decoding="async">
                        <?php else: ?>书<?php endif; ?>
                    </span><?php endif; ?>
                    <div class="club-notification-copy">
                        <p class="club-notification-message">
                            <?php if ($clubNotificationProfile !== ''): ?><a href="<?= sh_club_e($clubNotificationProfile) ?>" class="club-notification-name"><?= sh_club_e($clubNotificationName) ?></a>
                            <?php else: ?><strong class="club-notification-name"><?= sh_club_e($clubNotificationName) ?></strong><?php endif; ?>
                            <?php if ($clubNotificationBadge !== ''): ?><span class="club-notification-badge"><?= sh_club_e($clubNotificationBadge) ?></span><?php endif; ?>
                            <span><?= sh_club_e($clubNotification['action_text'] ?? '与你有新的互动') ?></span>
                        </p>
                        <?php if ($clubNotificationTime !== ''): ?>
                            <time datetime="<?= sh_club_e(str_replace(' ', 'T', substr($clubNotificationTime, 0, 19))) ?>"><?= sh_club_e(substr($clubNotificationTime, 0, 16)) ?></time>
                        <?php endif; ?>
                        <?php if ($clubNotificationExcerpt !== ''): ?><p class="club-notification-excerpt"><?= sh_club_e($clubNotificationExcerpt) ?></p><?php endif; ?>
                    </div>
                    <div class="club-notification-actions">
                        <?php if (!$clubNotificationRead): ?><span class="club-notification-unread">未读</span><?php endif; ?>
                        <details class="club-notification-more">
                            <summary class="club-notification-icon-button" aria-label="<?= sh_club_e('更多操作：' . $clubNotificationName) ?>">
                                <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h.01m6.99 0h.01m6.99 0h.01"/></svg>
                            </summary>
                            <div class="club-notification-more-panel">
                                <?php if ($clubNotificationTargetUrl !== '' && $clubNotificationTargetUrl !== '/club/'): ?>
                                    <a class="club-notification-action" href="<?= sh_club_e($clubNotificationTargetUrl) ?>" data-club-notification-target aria-label="<?= sh_club_e('查看来自' . $clubNotificationName . '的互动') ?>">查看互动</a>
                                <?php endif; ?>
                                <?php if (!$clubNotificationRead && $clubNotificationCanRead && $clubNotificationId > 0): ?>
                                    <form method="post" action="<?= sh_club_e($clubNotificationReadAction) ?>">
                                        <input type="hidden" name="csrf" value="<?= sh_club_e($clubNotificationCsrf) ?>">
                                        <input type="hidden" name="tab" value="<?= sh_club_e($clubNotificationTab) ?>">
                                        <input type="hidden" name="ids[]" value="<?= $clubNotificationId ?>">
                                        <button class="club-notification-action" type="submit" data-club-notification-mark-read>标为已读</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($clubNotificationRead || !$clubNotificationCanRead): ?><span class="club-notification-action club-notification-action--muted"><?= $clubNotificationRead ? '已读' : '只读浏览' ?></span><?php endif; ?>
                            </div>
                        </details>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($clubNotificationStart !== '' || $clubNotificationNext !== ''): ?>
        <nav class="club-page-nav" aria-label="消息翻页">
            <?php if ($clubNotificationStart !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubNotificationStart) ?>">回到第一页</a><?php endif; ?>
            <?php if ($clubNotificationNext !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubNotificationNext) ?>" rel="next">下一页 <span aria-hidden="true">→</span></a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
