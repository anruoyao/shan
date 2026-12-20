<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubIsRepostDiscussion = $discussionKind === 'repost';
$clubDiscussionUrl = (string) ($clubIsRepostDiscussion ? ($data['repostUrl'] ?? '') : ($data['topicUrl'] ?? ''));
$clubReplies = $data['replies'] ?? [];
$clubReplyAction = (string) ($data['replyAction'] ?? (!$clubIsRepostDiscussion && $clubDiscussionUrl !== '' ? $clubDiscussionUrl . 'replies/' : ''));
$clubCanComment = $canWrite && $clubReplyAction !== '' && !empty($data['replyKey']);
$clubCommentLogin = (string) ($data['loginUrl'] ?? '');
$clubReplyNext = (string) ($data['nextUrl'] ?? '');
$clubReplyLater = (bool) ($data['isLaterPage'] ?? false);
$clubNoticeReply = (int) ($data['noticeReply'] ?? 0);
?>
<section class="club-discussion" id="replies" aria-labelledby="club-replies-heading" tabindex="-1">
    <div class="club-section-head">
        <h2 id="club-replies-heading">评论回复</h2>
        <?php if ($clubCanComment): ?>
            <a href="#club-reply-box">写回复 <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 4v15m-5-5 5 5 5-5"/></svg></a>
        <?php elseif ($clubCommentLogin !== ''): ?>
            <a href="<?= sh_club_e($clubCommentLogin) ?>" data-auth-focus="club-reply-box">登录后回复</a>
        <?php endif; ?>
    </div>
    <?php if ($clubReplies === []): ?>
        <div class="club-surface club-empty"><p><?= $clubReplyLater ? '这一页没有更多回复。' : '还没有回复，可以聊聊你的看法。' ?></p></div>
    <?php else: ?>
        <div class="club-reply-list">
        <?php foreach ($clubReplies as $content):
            $replyId = (int) $content['id'];
            $anchor = (string) ($content['anchor'] ?? 'reply-' . $replyId);
            $replyPermalink = (string) ($content['url'] ?? (!$clubIsRepostDiscussion ? $this->replyUrl((int) $data['topic']['id'], $replyId) : ''));
        ?>
            <article class="club-reply" id="<?= sh_club_e($anchor) ?>" aria-label="书友回复" tabindex="-1">
                <div class="club-reply-head">
                    <?php require __DIR__ . '/byline.php'; ?>
                    <?php if ($replyPermalink !== ''): ?>
                        <a class="club-reply-link" href="<?= sh_club_e($replyPermalink) ?>" aria-label="这条回复的链接"><svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10 13.5a3.5 3.5 0 0 0 5 .1l4-4a3.5 3.5 0 0 0-5-5l-2 2m2 3.9a3.5 3.5 0 0 0-5-.1l-4 4a3.5 3.5 0 0 0 5 5l2-2"/></svg></a>
                    <?php endif; ?>
                </div>
                <div class="club-prose"><?= sh_club_e($content['body'] ?? '') ?></div>
                <?php if ($clubNoticeReply === $replyId): ?>
                    <p class="club-notice club-reply-notice" role="status">已收到举报，感谢提醒。</p>
                <?php endif; ?>
                <div class="club-reply-reactions">
                    <?php $clubLikeType = $clubIsRepostDiscussion ? 'repost_reply' : 'reply'; require __DIR__ . '/like-control.php'; ?>
                </div>
                <?php if ($canWrite):
                    $targetType = $clubIsRepostDiscussion ? 'repost_reply' : 'reply';
                    require __DIR__ . ($clubIsRepostDiscussion ? '/repost-actions.php' : '/actions.php');
                endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if (($clubReplyLater && $clubDiscussionUrl !== '') || $clubReplyNext !== ''): ?>
        <nav class="club-page-nav" aria-label="回复翻页">
            <?php if ($clubReplyLater && $clubDiscussionUrl !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubDiscussionUrl . '#replies') ?>">回到最早回复</a><?php endif; ?>
            <?php if ($clubReplyNext !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubReplyNext) ?>" rel="next">下一页回复 <span aria-hidden="true">→</span></a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>

<?php if ($clubCanComment): ?>
    <section class="club-surface club-composer" id="club-reply-box" aria-labelledby="club-reply-heading" tabindex="-1">
        <h2 id="club-reply-heading">写回复</h2>
        <form action="<?= sh_club_e($clubReplyAction) ?>" method="post" class="club-form">
            <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
            <input type="hidden" name="request_key" value="<?= sh_club_e($data['replyKey']) ?>">
            <label class="club-field">回复内容 <span class="club-muted">1～1,000 字</span>
                <textarea name="body" rows="4" required>
<?= sh_club_e($draft['newReply'] ?? '') ?></textarea>
            </label>
            <div><button class="club-button" type="submit">发表回复</button></div>
        </form>
    </section>
<?php elseif (!$writeEnabled): ?>
    <p class="club-read-only">书友圈暂时停写，仍可浏览讨论。</p>
<?php endif; ?>
