<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubAtNotifications = $view === 'notifications';
$clubAtPackets = $view === 'redpacket';
$clubNotificationEntryUrl = (string) ($data['notificationCenterUrl'] ?? '');
$clubHeaderUnread = max(0, (int) ($data['notificationUnreadCount'] ?? 0));
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= sh_club_e($pageTitle) ?><?= $view !== 'list' && $clubVisible ? ' · 书友圈' : '' ?> · 山海书盟</title>
    <link rel="icon" href="/favicon.ico">
    <link rel="stylesheet" href="/wap/style/css/reader-nav.css?v=20261129c">
    <link rel="stylesheet" href="/static/club.css?v=20261222-media-flags">
    <script src="/static/club.js?v=20261220-notifications" defer></script>
    <?php if ($clubAtPackets): ?>
        <link rel="stylesheet" href="/static/redpacket-list.css?v=20261226">
        <script src="/static/redpacket-list.js?v=20261226" defer></script>
    <?php endif; ?>
</head>
<body class="club-body<?= $clubAtNotifications ? ' club-body--notifications' : '' ?>">
    <a class="club-skip" href="#club-main">跳到正文</a>
    <header class="club-header">
        <div class="club-wrap club-header-inner">
            <a class="club-brand" href="/" aria-label="山海书盟首页">
                <strong>山海书盟</strong>
            </a>
            <nav class="club-channel-tabs" aria-label="书友圈频道">
                <button class="club-channel-tab club-channel-tab--disabled" type="button" data-club-coming-soon="关注功能暂未开放" aria-label="关注功能暂未开放">关注</button>
                <?php if ($clubVisible): ?>
                    <a class="club-channel-tab" href="/club/"<?= !$clubAtNotifications && !$clubAtPackets ? ' aria-current="page"' : '' ?>>广场</a>
                    <?php if ($clubAtPackets || sh_red_packet_available()): ?>
                        <a class="club-channel-tab" href="/club/?tab=redpacket"<?= $clubAtPackets ? ' aria-current="page"' : '' ?>>红包</a>
                    <?php endif; ?>
                <?php endif; ?>
            </nav>
            <div class="club-header-actions">
                <a class="club-search-link" href="<?= sh_club_e(pbcode('so')) ?>" aria-label="搜索书名或作者">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
                </a>
                <?php if ($clubVisible && $clubNotificationEntryUrl !== ''): ?>
                    <a class="club-notification-entry" href="<?= sh_club_e($clubNotificationEntryUrl) ?>" data-club-notification-entry<?= $clubAtNotifications ? ' aria-current="page"' : '' ?> aria-label="<?= sh_club_e('消息中心' . ($clubHeaderUnread > 0 ? '，' . $clubHeaderUnread . ' 条未读' : '')) ?>">
                        <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 8.5a6 6 0 0 0-12 0c0 6-2.5 6.2-2.5 8h17c0-1.8-2.5-2-2.5-8ZM10 20a2.1 2.1 0 0 0 4 0"/></svg>
                        <?php if ($clubHeaderUnread > 0): ?><span class="club-notification-entry-dot" aria-hidden="true"></span><?php endif; ?>
                    </a>
                <?php endif; ?>
                <a class="club-site-link" href="/">返回主站</a>
            </div>
        </div>
    </header>
    <main class="club-wrap club-main" id="club-main" tabindex="-1">
        <?php require __DIR__ . '/' . $view . '.php'; ?>
    </main>
    <footer class="club-footer">
        <div class="club-wrap club-footer-inner">
            <span>山海书盟<?= $clubVisible ? ' · 书友圈' : '' ?></span>
            <a href="/">返回主站</a>
        </div>
    </footer>
    <?php if ($clubVisible): ?>
        <?php
        require_once ROOT_PATH . '/wap/include/reader-ui.fun.php';
        $sh_reader_nav_active = 'discover';
        ?>
        <div class="ru-bottom-nav-space" aria-hidden="true"></div>
        <?php require ROOT_PATH . '/wap/template/reader-nav.html'; ?>
    <?php endif; ?>
    <?php require ROOT_PATH . '/include/member/auth-modal.html'; ?>
    <?php if (getenv('SH_PULSE_ENABLED') === '1') { require_once ROOT_PATH . '/include/reader-pulse.fun.php'; sh_pulse_render('pc'); } ?>
    <div class="club-toast" id="club-toast" role="status" aria-live="polite" hidden></div>
</body>
</html>
