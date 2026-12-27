<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$content = $data['repost'];
$sourceTopic = $data['topic'] ?? null;
$sourceUrl = (string) ($data['topicUrl'] ?? '');
$draft = $data['draft'] ?? [];
$csrf = (string) ($data['csrf'] ?? '');
$affectedReply = $draft['replyEdit'] ?? (($draft['reportType'] ?? '') === 'repost_reply' ? ($draft['reportId'] ?? null) : null);
?>
<div class="club-reading-width">
    <nav class="club-breadcrumb" aria-label="面包屑">
        <a href="/club/">书友圈</a><span aria-hidden="true">／</span>
        <?php if ($sourceUrl !== ''): ?><a href="<?= sh_club_e($sourceUrl) ?>">原动态</a><span aria-hidden="true">／</span><?php endif; ?>
        <span aria-current="page">转发详情</span>
    </nav>

    <?php if (!empty($data['reported'])): ?>
        <p class="club-notice" id="club-notice" role="status">已收到举报，感谢提醒。</p>
    <?php endif; ?>
    <?php if (($data['error'] ?? null) !== null): ?>
        <p class="club-alert" id="club-form-error" role="alert"><?= sh_club_e($data['error']->getMessage()) ?>
            <?php if ($affectedReply !== null): ?><a href="<?= sh_club_e('#reply-' . $affectedReply) ?>">查看该回复</a>
            <?php elseif (isset($draft['newReply'])): ?><a href="#club-reply-box">返回回复框</a><?php endif; ?>
        </p>
    <?php endif; ?>

    <article class="club-surface club-thread club-topic-card club-repost-detail" aria-labelledby="club-repost-heading">
        <div class="club-repost-heading">
            <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m16.5 3.5 4 4-4 4M20.5 7.5H7a4 4 0 0 0-4 4v.5m4.5 8.5-4-4 4-4M3.5 16.5H17a4 4 0 0 0 4-4V12"/></svg>
            <h1 id="club-repost-heading">转发回复</h1>
        </div>
        <div class="club-feed-head"><?php require __DIR__ . '/byline.php'; ?></div>
        <?php if (trim((string) ($content['body'] ?? '')) !== ''): ?>
            <div class="club-prose club-topic-body"><?= sh_club_e($content['body']) ?></div>
        <?php endif; ?>
        <?php require __DIR__ . '/repost-source.php'; ?>
        <?php
        $actionRepostUrl = (string) ($data['newRepostUrl'] ?? '');
        $actionReplyUrl = '#replies';
        $clubLikeType = 'repost';
        require __DIR__ . '/feed-actions.php';
        if ($canWrite) {
            $targetType = 'repost';
            require __DIR__ . '/repost-actions.php';
        }
        ?>
    </article>

    <?php $discussionKind = 'repost'; require __DIR__ . '/discussion.php'; ?>
</div>
