<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$content = $data['topic'];
$topicUrl = $data['topicUrl'];
$books = $content['books'] ?? [];
$draft = $data['draft'];
$csrf = $data['csrf'];
$affectedReply = $draft['replyEdit'] ?? (($draft['reportType'] ?? '') === 'reply' ? ($draft['reportId'] ?? null) : null);
?>
<div class="club-reading-width">
    <nav class="club-breadcrumb" aria-label="面包屑"><a href="/club/">书友圈</a><span aria-hidden="true">／</span><span>动态详情</span></nav>

    <?php if ($data['error'] !== null): ?>
        <p class="club-alert" id="club-form-error" role="alert"><?= sh_club_e($data['error']->getMessage()) ?>
            <?php if ($affectedReply !== null): ?><a href="<?= sh_club_e('#reply-' . $affectedReply) ?>">查看该回复</a>
            <?php elseif (isset($draft['newReply'])): ?><a href="#club-reply-box">返回回复框</a><?php endif; ?>
        </p>
    <?php elseif ($data['notice'] && $data['noticeReply'] === null): ?>
        <p class="club-notice" id="club-notice" role="status">已收到举报，感谢提醒。</p>
    <?php endif; ?>

    <article class="club-surface club-thread club-topic-card">
        <div class="club-feed-head">
            <?php require __DIR__ . '/byline.php'; ?>
        </div>
        <div class="club-feed-context">
            <span class="club-tag<?= $content['type'] === 'recommendation' ? ' club-tag--rec' : '' ?>"><?= sh_club_e(self::TYPES[$content['type']] ?? '讨论') ?></span>
            <?php if ((int) ($content['is_pinned'] ?? 0) === 1): ?><span class="club-pinned-label">置顶</span><?php endif; ?>
            <?php if ((int) ($content['is_featured'] ?? 0) === 1): ?><span class="club-featured-label">精华</span><?php endif; ?>
            <h1><?= sh_club_e($content['title']) ?></h1>
        </div>
        <div class="club-prose club-topic-body"><?= sh_club_e($content['body']) ?></div>
        <?php if (!empty($content['images'])): ?>
            <div class="club-topic-images" aria-label="帖子图片">
                <?php foreach ($content['images'] as $image):
                    $imageUrl = sh_club_image_url((string) ($image['path'] ?? ''));
                    if ($imageUrl === '') continue;
                ?>
                    <a href="<?= sh_club_e($imageUrl) ?>" target="_blank" rel="noopener noreferrer"><img src="<?= sh_club_e($imageUrl) ?>" alt="帖子图片 <?= sh_club_e($image['position'] ?? '') ?>" loading="lazy" decoding="async"></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($books !== []): ?>
            <div class="club-thread-books club-feed-books">
                <?php require __DIR__ . '/books.php'; ?>
            </div>
        <?php endif; ?>
        <?php
        $actionRepostUrl = (string) ($data['repostUrl'] ?? '');
        $actionReplyUrl = '#replies';
        $clubLikeType = 'topic';
        require __DIR__ . '/feed-actions.php';
        ?>
        <?php if ($canWrite):
            $targetType = 'topic';
            require __DIR__ . '/actions.php';
        endif; ?>
    </article>

    <?php require __DIR__ . '/repost-list.php'; ?>
    <?php $discussionKind = 'topic'; require __DIR__ . '/discussion.php'; ?>
</div>
